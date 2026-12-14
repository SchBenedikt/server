<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use function array_filter;
use function array_is_list;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function mb_strlen;
use function mb_substr;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function strrpos;
use function substr;
use function trim;
use const FILTER_VALIDATE_URL;

/**
 * Small shared value helpers for the remote-directory clients: scalar
 * coercion of decoded JSON values, link extraction and dedupe.
 *
 * @internal collaborator of RemoteDirectory; not a public API.
 */
final class RemoteValues
{
    public const MAX_POSTS = 40;

    public function __construct(
    ) {
    }
    public function string(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
    public function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        return null;
    }
    public function link(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        foreach (['href', 'url', 'id'] as $key) {
            if (isset($value[$key])) {
                $link = $this->link($value[$key]);
                if ($link !== null) {
                    return $link;
                }
            }
        }

        return null;
    }
    public function firstLink(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        if (!array_is_list($value)) {
            return $this->link($value);
        }

        foreach ($value as $entry) {
            $link = $this->link($entry);
            if ($link !== null) {
                return $link;
            }
        }

        return null;
    }
    public function imageUrl(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        return $this->link($value['url'] ?? $value['href'] ?? null);
    }

    /**
     * The audience an ActivityPub object declares, or null when it does not
     * prove one. Only an explicit Public or followers collection counts:
     * ActivityPub has no unlisted visibility, so an object addressed to
     * specific actors — or to nobody — must not be mistaken for link-public
     * content by the import cache.
     *
     * @param array<string, mixed> $note
     */
    public function visibility(array $note): ?string
    {
        $audience = [];
        foreach (['to', 'cc', 'audience'] as $field) {
            $value = $note[$field] ?? [];
            foreach (is_array($value) ? $value : [$value] as $entry) {
                if (is_string($entry)) {
                    $audience[] = $entry;
                }
            }
        }

        if (in_array('https://www.w3.org/ns/activitystreams#Public', $audience, true)) {
            return 'public';
        }

        foreach ($audience as $entry) {
            if (str_ends_with($entry, '/followers')) {
                return 'followers';
            }
        }

        return null;
    }
    public function sameOrigin(string $left, string $right): bool
    {
        $leftParts = parse_url($left);
        $rightParts = parse_url($right);
        if (!is_array($leftParts) || !is_array($rightParts)) {
            return false;
        }

        return strtolower((string) ($leftParts['host'] ?? '')) === strtolower((string) ($rightParts['host'] ?? ''))
            && (int) ($leftParts['port'] ?? 0) === (int) ($rightParts['port'] ?? 0);
    }

    /**
     * @param array{likes?: ?int, replies?: ?int, boosts?: ?int} $counts
     *
     * @return array{likes?: int, boosts?: int, replies?: int}|null
     */
    public function countPayload(array $counts): ?array
    {
        $known = [];
        foreach (['likes', 'replies', 'boosts'] as $key) {
            $value = $counts[$key] ?? null;
            if (is_int($value)) {
                $known[$key] = $value >= 0 ? $value : 0;
            }
        }

        return $known === [] ? null : $known;
    }

    /**
     * @param list<array<string, mixed>> $profiles
     *
     * @return list<array<string, mixed>>
     */
    public function uniqueProfiles(array $profiles): array
    {
        $seen = [];
        $unique = [];
        foreach ($profiles as $profile) {
            $id = $this->string($profile['id'] ?? null) ?? '';
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $unique[] = $profile;
        }

        return $unique;
    }

    /**
     * @param list<array<string, mixed>> $posts
     *
     * @return list<array<string, mixed>>
     */
    public function uniquePosts(array $posts): array
    {
        $seen = [];
        $unique = [];
        foreach ($posts as $post) {
            $id = $this->string($post['id'] ?? null) ?? '';
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $unique[] = $post;
        }

        return array_slice($unique, 0, 50);
    }
}
