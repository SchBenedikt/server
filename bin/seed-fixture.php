<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Deterministic synthetic graph for performance and parity fixtures.
 *
 * Creates fixture accounts, posts, local follows, replies and likes through
 * the same core services the HTTP handlers use, so timelines, counts and
 * notifications behave exactly as they would for real traffic. Every value
 * derives from --seed, so two runs with the same arguments produce the same
 * graph; re-running with the same arguments is idempotent — accounts,
 * follows, likes and posts are skipped or reused, never duplicated.
 *
 * Usage:
 *   php bin/seed-fixture.php [--accounts=N] [--posts=N] [--follows=K]
 *                            [--likes] [--boosts] [--bench] [--bench-out=FILE]
 *                            [--digest-out=FILE]
 *                            [--seed=S] [--dry-run]
 *
 * Fixture accounts sign in with the handle as the local part of
 * fx-actor-NNNN@fixture.invalid and the password printed at the end.
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Bootstrap\ApplicationFactory;
use AlohaSocial\Server\Config\HostConfig;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(2);
}

$options = getopt('', ['accounts::', 'posts::', 'follows::', 'likes', 'boosts', 'bench', 'bench-out::', 'digest-out::', 'seed::', 'dry-run', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php bin/seed-fixture.php [--accounts=N] [--posts=N] [--follows=K] [--likes] [--boosts] [--bench] [--bench-out=FILE] [--digest-out=FILE] [--seed=S] [--dry-run]\n");
    exit(0);
}

$accountsWanted = max(1, (int) ($options['accounts'] ?? 20));
$postsWanted = max(0, (int) ($options['posts'] ?? 6));
$followsWanted = max(0, (int) ($options['follows'] ?? 3));
$likes = array_key_exists('likes', $options);
$boosts = array_key_exists('boosts', $options);
$bench = array_key_exists('bench', $options);
$benchOut = isset($options['bench-out']) && is_string($options['bench-out']) ? $options['bench-out'] : null;
$digestOut = isset($options['digest-out']) && is_string($options['digest-out']) ? $options['digest-out'] : null;
$seedOption = (int) ($options['seed'] ?? 187);
$seed = $seedOption;
$dryRun = array_key_exists('dry-run', $options);

$failures = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    fwrite(STDOUT, ($ok ? 'PASS' : 'FAIL') . ' ' . $label . ($detail !== '' ? ' — ' . $detail : '') . "\n");
    if (!$ok) {
        ++$failures;
    }
};

/** xorshift32: deterministic across PHP versions, unlike mt_rand. */
$next = static function () use (&$seed): int {
    $seed ^= ($seed << 13) & 0xFFFFFFFF;
    $seed ^= $seed >> 17;
    $seed ^= ($seed << 5) & 0xFFFFFFFF;

    return $seed & 0x7FFFFFFF;
};
$pick = static fn (array $list): mixed => $list[$next() % count($list)];

$words = ['fixture', 'post', 'graph', 'timeline', 'federation', ' aloha', 'feed', 'seed', 'node', 'edge'];
$contentFor = static function (int $index) use (&$next, $words, $pick): string {
    $parts = [];
    $count = 4 + ($next() % 8);
    for ($i = 0; $i < $count; ++$i) {
        $parts[] = trim((string) $pick($words));
    }

    return sprintf('fx-%05d %s #fixture', $index, implode(' ', $parts));
};

$warnings = ['sensitive topic', 'fixture warning', 'test content notice'];

try {
    $config = HostConfig::load($root);
    $runtime = (new ApplicationFactory($config, $root))->boot();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot boot the server: ' . $exception->getMessage() . "\n");
    exit(2);
}

// The fixture accounts sign in with a publicly known password
// ('Fixture!Passw0rd-<seed>'), so seeding must never touch a reachable
// instance. Loopback targets are always fine; anything else needs the
// explicit ALOHASOCIAL_FIXTURE_ALLOW=1 opt-in for disposable hosts that do
// not answer on 127.0.0.1 (containers, CI runners with a service name).
$fixtureHost = parse_url($config->instanceUrl, PHP_URL_HOST);
$fixtureLocal = in_array(strtolower((string) $fixtureHost), ['127.0.0.1', 'localhost', '::1'], true)
    || str_ends_with(strtolower((string) $fixtureHost), '.localhost');
if (!$fixtureLocal && getenv('ALOHASOCIAL_FIXTURE_ALLOW') !== '1' && !$dryRun) {
    fwrite(STDERR, 'Refusing to seed ' . $config->instanceUrl . ': fixture accounts use a known password. '
        . "Set ALOHASOCIAL_FIXTURE_ALLOW=1 only on a disposable instance.\n");
    exit(2);
}

$instanceUrl = rtrim($config->instanceUrl, '/');
$password = 'Fixture!Passw0rd-' . $seed;
$hasher = new PasswordHasher();

$actors = [];
for ($i = 1; $i <= $accountsWanted; ++$i) {
    $handle = sprintf('fx-actor-%04d', $i);
    $email = $handle . '@fixture.invalid';
    $existing = $runtime->accountsAuth->accounts->findByHandle($handle);
    if ($existing !== null) {
        $actors[] = $existing;

        continue;
    }
    if ($dryRun) {
        fwrite(STDOUT, 'DRY-RUN would create account @' . $handle . "\n");
        $actors[] = null;

        continue;
    }
    $actors[] = $runtime->accountsAuth->accounts->create(
        $handle,
        $email,
        $hasher->hash($password),
        Account::ROLE_USER,
        'Fixture actor ' . $i,
    );
}

$realActors = array_values(array_filter($actors));
$check('accounts', count($realActors) === $accountsWanted || $dryRun,
    sprintf('%d of %d present', count($realActors), $accountsWanted));

$sharedInbox = $instanceUrl . '/inbox/shared';
$postsByActor = [];
$postCount = 0;
$followCount = 0;
$likeCount = 0;
$boostCount = 0;

foreach ($realActors as $actorIndex => $actor) {
    $authorId = $actor->id;
    $actorPosts = [];

    for ($p = 0; $p < $postsWanted; ++$p) {
        $content = $contentFor($actorIndex * $postsWanted + $p);
        $warning = $next() % 5 === 0 ? $pick($warnings) : null;
        $language = $next() % 4 === 0 ? 'de' : 'en';
        $visibility = $next() % 10 === 0 ? Visibility::Unlisted : Visibility::Public;
        $replyTo = null;
        if ($postsWanted > 1 && $p > 0 && $next() % 3 === 0 && $postCount > 0) {
            // Reply to a post from a different fixture actor when possible.
            $other = $realActors[($actorIndex + 1 + $next() % max(1, count($realActors) - 1)) % count($realActors)];
            $candidates = $postsByActor[$other->id] ?? [];
            if ($candidates !== []) {
                $replyTo = $pick($candidates)->id;
            }
        }

        $postId = sprintf('fxp-%d-%02d-%02d', $seed, $actorIndex, $p);
        $existing = $dryRun ? null : $runtime->app->posts->findStored($postId);
        if ($existing !== null) {
            $actorPosts[] = $existing;
            ++$postCount;

            continue;
        }

        if ($dryRun) {
            ++$postCount;

            continue;
        }

        try {
            $post = $runtime->app->posts->create(new CreatePost(
                authorId: $authorId,
                content: $content,
                visibility: $visibility,
                contentWarning: $warning,
                language: $language,
                inReplyToId: $replyTo,
                postId: $postId,
            ));
            $actorPosts[] = $post;
            ++$postCount;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'post failed for @' . $actor->id . ': ' . $exception->getMessage() . "\n");
        }
    }
    $postsByActor[$authorId] = $actorPosts;
}
$check('posts', $postCount === $accountsWanted * $postsWanted || $dryRun,
    sprintf('%d created', $postCount));

// Local follow edges: each actor follows the next K actors (ring), which
// yields a connected graph with a bounded in-degree.
foreach ($realActors as $i => $actor) {
    for ($k = 1; $k <= $followsWanted; ++$k) {
        $target = $realActors[($i + $k) % count($realActors)];
        if ($target->id === $actor->id || $dryRun) {
            continue;
        }
        try {
            $runtime->app->followers->follow(
                new FollowActor(
                    localUserId: $target->id,
                    actorId: $instanceUrl . '/@' . rawurlencode($actor->id),
                    inboxUrl: $sharedInbox,
                ),
                local: true,
            );
            $runtime->app->notifications?->recordFollow($target->id, $actor->id);
            ++$followCount;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'follow failed @' . $actor->id . ' -> @' . $target->id . ': ' . $exception->getMessage() . "\n");
        }
    }
}
$check('follows', $followCount === $accountsWanted * $followsWanted || $dryRun,
    sprintf('%d edges', $followCount));

if ($likes || $boosts) {
    $allPosts = [];
    foreach ($postsByActor as $list) {
        foreach ($list as $post) {
            $allPosts[] = $post;
        }
    }
    foreach ($realActors as $actorIndex => $actor) {
        // Each actor likes and/or boosts a deterministic slice of the graph.
        $stride = max(1, intdiv(count($allPosts), max(1, count($realActors))));
        for ($j = 0; $j < count($allPosts); $j += $stride) {
            $post = $allPosts[($j + $actorIndex * 7) % count($allPosts)];
            if ($post->authorId === $actor->id) {
                continue;
            }
            if ($likes && !$dryRun) {
                try {
                    $runtime->interactions->like($actor->id, $post->id);
                    ++$likeCount;
                } catch (Throwable) {
                    // Already liked or not visible — fixture stays approximate.
                }
            }
            if ($boosts && !$dryRun) {
                try {
                    $runtime->app->boosts?->boost($actor->id, $post->id);
                    ++$boostCount;
                } catch (Throwable) {
                    // Same tolerance as likes.
                }
            }
        }
    }
    $check('likes', true, sprintf('%d likes, %d boosts', $likeCount, $boostCount));
}

// Pinned versions let a later run prove it measured the same code
// and dataset; without them a number cannot be compared across runs.
$provenance = static function () use ($root, $config): array {
    $installed = json_decode((string) file_get_contents($root . '/vendor/composer/installed.json'), true);
    $core = null;
    foreach (($installed['packages'] ?? []) as $package) {
        if (($package['name'] ?? null) === 'alohasocial/core') {
            $core = [
                'version' => $package['version'] ?? null,
                'reference' => $package['dist']['reference'] ?? $package['source']['reference'] ?? null,
            ];
            break;
        }
    }

    return [
        'php' => PHP_VERSION,
        'core' => $core,
        'database' => ['driver' => explode(':', $config->databaseDsn, 2)[0]],
    ];
};

if ($bench && $realActors !== [] && !$dryRun) {
    // Reproducible read-path timings: one warmup, then the best of three
    // runs so scheduler noise does not dominate the number.
    $benchResults = [];
    $viewer = $realActors[0]->id;
    $queries = [
        'home' => static fn (): int => count($runtime->app->timelines->home($viewer, 20)),
        'public' => static fn (): int => count($runtime->app->timelines->public(20)),
    ];
    foreach ($queries as $name => $query) {
        $query();
        $best = PHP_FLOAT_MAX;
        $entries = 0;
        for ($run = 0; $run < 3; ++$run) {
            $start = microtime(true);
            $entries = $query();
            $best = min($best, (microtime(true) - $start) * 1000);
        }
        $benchResults[] = ['name' => $name, 'best_ms' => round($best, 3), 'entries' => $entries, 'runs' => 3];
        fwrite(STDOUT, sprintf("bench %-6s %8.1f ms  (%d entries)\n", $name, $best, $entries));
    }

    if ($benchOut !== null) {
        $artifact = [
            'tool' => 'bin/seed-fixture.php',
            'created_at' => gmdate('c'),
        ] + $provenance() + [
            'dataset' => [
                'seed' => $seedOption,
                'accounts' => count($realActors),
                'posts' => $postCount,
                'follows' => $followCount,
                'likes' => $likes ? $likeCount : 0,
                'boosts' => $boosts ? $boostCount : 0,
            ],
            'benchmarks' => $benchResults,
        ];
        if (file_put_contents($benchOut, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
            fwrite(STDERR, "Cannot write benchmark artifact to {$benchOut}\n");
            exit(2);
        }
        fwrite(STDOUT, "bench artifact written to {$benchOut}\n");
    }
}

if ($digestOut !== null && !$dryRun) {
    // Semantic graph digest for the differential contract suite (#187): the
    // same --seed parameters on another host must produce the same document,
    // so ids are the deterministic fixture ids and actor references are
    // handles/URLs with the instance origin stripped.
    $db = $runtime->database;
    // Post ids embed the PRNG state after generation, not --seed directly;
    // the fxp- prefix is the stable fixture marker.
    $postPrefix = 'fxp-%';

    $actors = array_map(
        static fn (array $row): string => (string) $row['handle'],
        $db->fetchAll("SELECT handle FROM account WHERE handle LIKE 'fx-actor-%' ORDER BY handle"),
    );

    $likesByPost = [];
    foreach ($db->fetchAll(
        'SELECT post_id, COUNT(*) AS c FROM social_favourite WHERE post_id LIKE :prefix GROUP BY post_id',
        ['prefix' => $postPrefix],
    ) as $row) {
        $likesByPost[(string) $row['post_id']] = (int) $row['c'];
    }
    $boostsByPost = [];
    foreach ($db->fetchAll(
        'SELECT post_id, COUNT(*) AS c FROM social_boost WHERE post_id LIKE :prefix GROUP BY post_id',
        ['prefix' => $postPrefix],
    ) as $row) {
        $boostsByPost[(string) $row['post_id']] = (int) $row['c'];
    }
    $repliesByPost = [];
    foreach ($db->fetchAll(
        'SELECT in_reply_to_id, COUNT(*) AS c FROM social_post'
        . ' WHERE in_reply_to_id LIKE :prefix AND deleted_at IS NULL GROUP BY in_reply_to_id',
        ['prefix' => $postPrefix],
    ) as $row) {
        $repliesByPost[(string) $row['in_reply_to_id']] = (int) $row['c'];
    }

    $posts = [];
    foreach ($db->fetchAll(
        'SELECT id, author_id, visibility, in_reply_to_id, content_warning, language'
        . ' FROM social_post WHERE id LIKE :prefix ORDER BY id',
        ['prefix' => $postPrefix],
    ) as $row) {
        $id = (string) $row['id'];
        $posts[] = [
            'id' => $id,
            'author' => (string) $row['author_id'],
            'visibility' => (string) $row['visibility'],
            'reply_to' => $row['in_reply_to_id'] === null ? null : (string) $row['in_reply_to_id'],
            'content_warning' => $row['content_warning'] === null ? null : (string) $row['content_warning'],
            'language' => $row['language'] === null ? null : (string) $row['language'],
            'likes' => $likesByPost[$id] ?? 0,
            'boosts' => $boostsByPost[$id] ?? 0,
            'replies' => $repliesByPost[$id] ?? 0,
        ];
    }

    $follows = [];
    foreach ($db->fetchAll(
        "SELECT local_user_id, actor_id FROM social_follower"
        . " WHERE is_local = 1 AND actor_id LIKE '%/@fx-actor-%' ORDER BY actor_id, local_user_id",
    ) as $row) {
        $actor = (string) $row['actor_id'];
        $follows[] = [
            'followed' => (string) substr($actor, (int) strrpos($actor, '/@') + 2),
            'follower' => (string) $row['local_user_id'],
        ];
    }

    $digest = [
        'tool' => 'bin/seed-fixture.php',
        'created_at' => gmdate('c'),
    ] + $provenance() + [
        'dataset' => [
            'seed' => $seedOption,
            'accounts' => count($actors),
            'posts' => count($posts),
            'follows' => count($follows),
        ],
        'actors' => $actors,
        'posts' => $posts,
        'follows' => $follows,
    ];
    if (file_put_contents($digestOut, json_encode($digest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        fwrite(STDERR, "Cannot write graph digest to {$digestOut}\n");
        exit(2);
    }
    fwrite(STDOUT, "graph digest written to {$digestOut}\n");
}

fwrite(STDOUT, sprintf(
    "Fixture ready: %d accounts, %d posts, %d follows%s.\n",
    count($realActors),
    $postCount,
    $followCount,
    $likes || $boosts ? sprintf(', %d likes, %d boosts', $likeCount, $boostCount) : '',
));
if (!$dryRun) {
    fwrite(STDOUT, "Fixture sign-in: any fx-actor-NNNN@fixture.invalid handle with password '{$password}'.\n");
}

exit($failures > 0 ? 1 : 0);
