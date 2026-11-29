<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Filter\FilterRule;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\FollowedHashtagService;
use AlohaSocial\Server\Community\FeaturedTags;
use AlohaSocial\Server\Community\Imports;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The import preview is a dry run over an `aloha-account-export` document:
 * it validates the envelope, classifies every section and never writes.
 */
final class ImportsTest extends TestCase
{
    private TestServer $server;

    /** @var array<string, string> */
    private array $cookies;

    private string $csrf;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $login = $this->server->signIn('alice');
        $this->cookies = $login['cookies'];
        $this->csrf = $login['csrf'];
    }

    public function testPreviewRequiresAuthentication(): void
    {
        $response = $this->server->send('POST', '/api/v1/host/import/preview', [], '{"format":"aloha-account-export"}');
        self::assertSame(401, $response->status);
    }

    public function testPreviewRejectsForeignAndUnsupportedDocuments(): void
    {
        $foreign = $this->server->json('POST', '/api/v1/host/import/preview', [
            'format' => 'something-else',
            'version' => 1,
        ], $this->cookies, $this->csrf);
        self::assertSame(422, $foreign->status);

        $future = $this->server->json('POST', '/api/v1/host/import/preview', [
            'format' => 'aloha-account-export',
            'version' => 99,
        ], $this->cookies, $this->csrf);
        self::assertSame(422, $future->status);
    }

    public function testPreviewClassifiesSectionsOfARealExport(): void
    {
        $export = $this->server->send('GET', '/api/v1/host/export', ['cookies' => $this->cookies]);
        self::assertSame(200, $export->status);
        /** @var array<string, mixed> $document */
        $document = json_decode($export->body, true, 512, JSON_THROW_ON_ERROR);

        $response = $this->server->json('POST', '/api/v1/host/import/preview', $document, $this->cookies, $this->csrf);
        self::assertSame(200, $response->status, $response->body);
        $preview = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['preview'];

        self::assertSame('aloha-account-export', $preview['format']);
        self::assertSame('alice', $preview['source']['handle']);
        self::assertTrue($preview['apply']['available']);

        $byName = [];
        foreach ($preview['sections'] as $section) {
            $byName[$section['name']] = $section;
        }

        self::assertSame('local', $byName['preferences']['disposition']);
        self::assertSame('local', $byName['filters']['disposition']);
        self::assertSame('local', $byName['featured_tags']['disposition']);
        self::assertSame('local', $byName['followed_hashtags']['disposition']);
        self::assertSame('local', $byName['mutes']['disposition']);
        self::assertSame('local', $byName['blocks']['disposition']);
        self::assertSame('local', $byName['following']['disposition']);

        self::assertSame('deferred', $byName['posts']['disposition']);
        self::assertSame('mapped', $byName['followers']['disposition']);
        self::assertSame('mapped', $byName['favourites']['disposition']);
        self::assertSame('mapped', $byName['bookmarks']['disposition']);
        self::assertSame('mapped', $byName['pinned_posts']['disposition']);
        self::assertSame('mapped', $byName['archived_posts']['disposition']);
        self::assertSame('mapped', $byName['drafts']['disposition']);
        self::assertSame('mapped', $byName['scheduled_posts']['disposition']);
        self::assertSame('mapped', $byName['follow_requests']['disposition']);
        self::assertArrayNotHasKey('linked_bluesky_account', $byName);
        self::assertNotSame('', (string) $byName['posts']['reason']);

        $notTransferred = array_column($preview['not_transferred'], 'name');
        self::assertContains('linked_bluesky_account', $notTransferred);
        self::assertContains('core_archive', $notTransferred);

        self::assertGreaterThan(0, $preview['totals']['rows']);
        self::assertSame(
            $preview['totals']['local_rows'] + $preview['totals']['mapped_rows']
                + $preview['totals']['deferred_rows'] + $preview['totals']['unknown_rows'],
            $preview['totals']['rows'],
        );
    }

    public function testPreviewReportsUnknownSections(): void
    {
        $response = $this->server->json('POST', '/api/v1/host/import/preview', [
            'format' => 'aloha-account-export',
            'version' => 1,
            'future_section' => [['id' => 'x']],
        ], $this->cookies, $this->csrf);
        self::assertSame(200, $response->status, $response->body);
        $preview = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['preview'];

        self::assertSame('unknown', $preview['sections'][0]['disposition']);
        self::assertSame(1, $preview['totals']['unknown_rows']);
    }

    /**
     * @return array<string, mixed>
     */
    private function importDocument(): array
    {
        return [
            'format' => 'aloha-account-export',
            'version' => 1,
            'exported_at' => '2026-11-20T10:00:00+00:00',
            'instance' => ['url' => 'https://old.example', 'name' => 'Old instance'],
            'profile' => ['handle' => 'alice@old.example'],
            'preferences' => [
                'default_visibility' => 'unlisted',
                'notify_follows' => false,
                'mirror_likes_to_atproto' => true,
            ],
            'followed_hashtags' => [
                ['hashtag' => 'php', 'created_at' => '2026-11-20T10:00:00+00:00'],
                ['hashtag' => 'fediverse', 'created_at' => '2026-11-20T10:00:00+00:00'],
            ],
            'filters' => [
                [
                    'name' => 'crypto spam',
                    'action' => 'hide',
                    'contexts' => ['home', 'public'],
                    'keywords' => [['text' => 'crypto', 'whole_word' => true]],
                    'expires_at' => null,
                ],
            ],
            'featured_tags' => [
                ['tag' => 'travel', 'position' => 0],
                ['tag' => 'php', 'position' => 1],
            ],
            'mutes' => [
                [
                    'actor_id' => 'https://mastodon.example/users/spammer',
                    'notifications' => true,
                    'created_at' => '2026-11-20T10:00:00+00:00',
                    'expires_at' => null,
                ],
                [
                    'actor_id' => 'https://mastodon.example/users/expired',
                    'notifications' => false,
                    'created_at' => '2026-11-20T10:00:00+00:00',
                    'expires_at' => '2020-01-01T00:00:00+00:00',
                ],
            ],
            'blocks' => [
                ['actor_id' => 'https://mastodon.example/users/abuser', 'blocked_at' => '2026-11-20T10:00:00+00:00'],
                ['actor_id' => 'not-a-url', 'blocked_at' => '2026-11-20T10:00:00+00:00'],
            ],
            'following' => [
                [
                    'actor_id' => 'https://mastodon.example/users/friend',
                    'inbox_url' => 'https://mastodon.example/users/friend/inbox',
                    'followed_at' => '2026-11-20T10:00:00+00:00',
                    'state' => 'accepted',
                ],
                ['actor_id' => 'https://mastodon.example/users/nobox', 'inbox_url' => '', 'state' => 'pending'],
            ],
            'posts' => [['id' => 'post-1', 'content' => 'hello']],
        ];
    }

    public function testApplyImportsLocalSectionsAndSkipsDeferred(): void
    {
        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $this->importDocument(),
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $import = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['import'];

        $results = [];
        foreach ($import['results'] as $result) {
            $results[$result['name']] = $result;
        }

        self::assertSame('applied', $results['preferences']['status']);
        self::assertSame('applied', $results['followed_hashtags']['status']);
        self::assertSame('applied', $results['filters']['status']);
        self::assertSame('applied', $results['featured_tags']['status']);
        self::assertSame('applied', $results['mutes']['status']);
        self::assertSame('applied', $results['blocks']['status']);
        self::assertSame('applied', $results['following']['status']);
        self::assertSame('skipped', $results['posts']['status']);
        self::assertStringContainsString('Move', (string) $results['posts']['reason']);

        // Preferences: whitelisted keys copied, instance-bound mirror state not.
        $preferences = $this->server->runtime->preferences->forAccount('alice');
        self::assertSame('unlisted', $preferences['default_visibility']);
        self::assertFalse($preferences['notify_follows']);
        self::assertFalse($preferences['mirror_likes_to_atproto']);

        // Hashtags dedupe through the core service.
        $hashtagRows = $this->server->runtime->database->fetchAll(
            'SELECT hashtag FROM social_followed_hashtag WHERE user_id = :id ORDER BY hashtag',
            ['id' => 'alice'],
        );
        self::assertSame(['fediverse', 'php'], array_column($hashtagRows, 'hashtag'));

        // Filters go through the core FilterService with its own validation.
        $filterRows = $this->server->runtime->database->fetchAll(
            'SELECT name, action FROM social_filter WHERE user_id = :id',
            ['id' => 'alice'],
        );
        self::assertCount(1, $filterRows);
        self::assertSame('crypto spam', $filterRows[0]['name']);
        self::assertSame('hide', $filterRows[0]['action']);

        $tags = array_column($this->server->runtime->featuredTags->forAccount('alice'), 'tag');
        self::assertSame(['travel', 'php'], $tags);

        // Graph sections: canonical actor ids, expired mutes and malformed
        // rows skipped, follows re-requested through the core service.
        $db = $this->server->runtime->database;
        $mutes = $db->fetchAll('SELECT actor_id, notifications FROM social_mute WHERE user_id = :id', ['id' => 'alice']);
        self::assertCount(1, $mutes);
        self::assertSame('https://mastodon.example/users/spammer', $mutes[0]['actor_id']);

        $blocks = $db->fetchAll('SELECT actor_id FROM social_block WHERE local_user_id = :id', ['id' => 'alice']);
        self::assertSame(['https://mastodon.example/users/abuser'], array_column($blocks, 'actor_id'));

        $follows = $db->fetchAll('SELECT actor_id, state FROM social_following WHERE local_user_id = :id', ['id' => 'alice']);
        self::assertCount(1, $follows);
        self::assertSame('https://mastodon.example/users/friend', $follows[0]['actor_id']);
        self::assertSame('pending', $follows[0]['state']);
    }

    public function testApplyIsIdempotentAndSectionScoped(): void
    {
        $this->server->json('POST', '/api/v1/host/import/apply', $this->importDocument(), $this->cookies, $this->csrf);

        // Second run: no duplicate filters, hashtags or tags.
        $second = $this->server->json('POST', '/api/v1/host/import/apply', $this->importDocument(), $this->cookies, $this->csrf);
        self::assertSame(200, $second->status, $second->body);
        $results = json_decode($second->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'];
        $byName = [];
        foreach ($results as $result) {
            $byName[$result['name']] = $result;
        }
        self::assertSame(0, $byName['filters']['rows']);
        self::assertSame(0, $byName['followed_hashtags']['rows']);
        self::assertSame(0, $byName['featured_tags']['rows']);

        // Section scoping: only filters requested.
        $scoped = $this->server->json('POST', '/api/v1/host/import/apply', [
            'export' => $this->importDocument(),
            'sections' => ['filters'],
        ], $this->cookies, $this->csrf);
        self::assertSame(200, $scoped->status, $scoped->body);
        $scopedResults = json_decode($scoped->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'];
        foreach ($scopedResults as $result) {
            if ($result['name'] !== 'filters') {
                self::assertSame('skipped', $result['status']);
            }
        }

        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_filter WHERE user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(2, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_followed_hashtag WHERE user_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testApplyRequiresAuthentication(): void
    {
        $response = $this->server->send('POST', '/api/v1/host/import/apply', [], '{}');
        self::assertSame(401, $response->status);
    }

    public function testApplyRejectsDocumentsBeyondTheSynchronousLimit(): void
    {
        $document = $this->importDocument();
        $document['preferences']['padding'] = str_repeat('x', Imports::MAX_DOCUMENT_BYTES);

        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $document,
            $this->cookies,
            $this->csrf,
        );

        self::assertSame(413, $response->status, $response->body);
        self::assertStringContainsString('import_too_large', $response->body);

        // Nothing was written: the size check runs before any section applies.
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_filter WHERE user_id = :id',
            ['id' => 'alice'],
        ));
    }

    /**
     * The import writes through the same services as the interactive paths,
     * so the record caps those services enforce hold here too: extra rows are
     * skipped and reported, never stored.
     */
    public function testApplyEnforcesTheRecordLimitsOfTheWritePaths(): void
    {
        $document = [
            'format' => 'aloha-account-export',
            'version' => 1,
            'followed_hashtags' => [],
            'filters' => [],
            'featured_tags' => [],
        ];
        for ($i = 0; $i < FollowedHashtagService::MAX_FOLLOWED + 20; ++$i) {
            $document['followed_hashtags'][] = ['hashtag' => 'importtag' . $i];
        }
        for ($i = 0; $i < FilterRule::MAX_RULES_PER_USER + 5; ++$i) {
            $document['filters'][] = [
                'name' => 'filter' . $i,
                'action' => 'hide',
                'contexts' => ['home'],
                'keywords' => [['text' => 'kw' . $i]],
                'expires_at' => null,
            ];
        }
        for ($i = 0; $i < FeaturedTags::MAX_TAGS + 5; ++$i) {
            $document['featured_tags'][] = ['tag' => 'featured' . $i];
        }

        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $document,
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $results = [];
        foreach (json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'] as $result) {
            $results[$result['name']] = $result;
        }

        self::assertSame(FollowedHashtagService::MAX_FOLLOWED, $results['followed_hashtags']['rows']);
        self::assertSame(20, $results['followed_hashtags']['skipped_rows']);
        self::assertSame(FilterRule::MAX_RULES_PER_USER, $results['filters']['rows']);
        self::assertSame(5, $results['filters']['skipped_rows']);
        self::assertSame(FeaturedTags::MAX_TAGS, $results['featured_tags']['rows']);
        self::assertSame(5, $results['featured_tags']['skipped_rows']);

        $db = $this->server->runtime->database;
        self::assertSame(FollowedHashtagService::MAX_FOLLOWED, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_followed_hashtag WHERE user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(FilterRule::MAX_RULES_PER_USER, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_filter WHERE user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(FeaturedTags::MAX_TAGS, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM featured_tag WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    /**
     * Attachment metadata only ever appears inside the deferred post, draft
     * and schedule sections; applying an export never writes attachment or
     * media rows, and no remote media is re-fetched.
     */
    public function testApplyNeverWritesAttachmentOrMediaRows(): void
    {
        $document = $this->importDocument();
        $document['posts'] = [[
            'id' => 'post-1',
            'content' => 'hello',
            'attachments' => [
                ['id' => 'att-1', 'mime_type' => 'image/png', 'alt_text' => 'pic', 'width' => 10, 'height' => 10, 'byte_size' => 100],
            ],
        ]];
        $document['drafts'] = [
            ['id' => 'draft-1', 'attachment_ids' => ['att-1']],
        ];

        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $document,
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);

        $db = $this->server->runtime->database;
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM social_attachment'));
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM social_post_attachment'));
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM social_post'));
    }

    /**
     * The checked-in reference document exercises every section class the
     * importer knows: local, mapped, deferred, not-transferred and unknown.
     *
     * @return array<string, mixed>
     */
    private function fixtureDocument(): array
    {
        $path = dirname(__DIR__) . '/tests/fixtures/aloha-account-export-v1.json';
        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    public function testReferenceFixtureClassifiesEverySectionClass(): void
    {
        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/preview',
            $this->fixtureDocument(),
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $preview = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['preview'];

        $byName = [];
        foreach ($preview['sections'] as $section) {
            $byName[$section['name']] = $section;
        }

        foreach (['preferences', 'followed_hashtags', 'filters', 'featured_tags', 'mutes', 'blocks', 'following'] as $local) {
            self::assertSame('local', $byName[$local]['disposition'], $local);
        }
        foreach (['favourites', 'bookmarks', 'pinned_posts', 'archived_posts', 'drafts', 'scheduled_posts', 'followers', 'follow_requests'] as $mapped) {
            self::assertSame('mapped', $byName[$mapped]['disposition'], $mapped);
        }
        self::assertSame('deferred', $byName['posts']['disposition']);
        self::assertSame('deferred', $byName['lists']['disposition']);
        self::assertSame('unknown', $byName['future_section']['disposition']);

        $notTransferred = array_column($preview['not_transferred'], 'name');
        self::assertContains('core_archive', $notTransferred);
        self::assertContains('linked_bluesky_account', $notTransferred);
    }

    public function testReferenceFixtureAppliesWithoutWritingUnresolvedRows(): void
    {
        $this->server->createAccount('bob', 'bob@example.test', TestServer::PASSWORD, false);
        $this->server->createAccount('dave', 'dave@example.test', TestServer::PASSWORD, false);

        $document = $this->fixtureDocument();
        // Keep the scheduled row inside the service's one-year lead window no
        // matter when the suite runs.
        $document['scheduled_posts'][0]['scheduled_at'] = (new \DateTimeImmutable('+2 days'))->format(\DateTimeInterface::ATOM);

        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $document,
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $results = [];
        foreach (json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'] as $result) {
            $results[$result['name']] = $result;
        }

        // Post references point at the source instance, which this target
        // does not host: every post-bound row is reported, never fabricated.
        self::assertSame('applied', $results['favourites']['status']);
        self::assertSame(0, $results['favourites']['rows']);
        self::assertSame(2, $results['favourites']['skipped_rows']);
        self::assertSame(0, $results['bookmarks']['rows']);
        self::assertSame(1, $results['bookmarks']['skipped_rows']);
        self::assertSame(0, $results['pinned_posts']['rows']);
        self::assertSame(0, $results['archived_posts']['rows']);

        // Drafts and the pending schedule carry no post references, so they
        // apply; the already-published schedule row is skipped as history.
        self::assertSame(1, $results['drafts']['rows']);
        self::assertSame(1, $results['scheduled_posts']['rows']);
        self::assertSame(1, $results['scheduled_posts']['skipped_rows']);

        // Source-local followers and requests resolve to the moved accounts;
        // the remote Mastodon follower is skipped for the Move handshake.
        self::assertSame(1, $results['followers']['rows']);
        self::assertSame(1, $results['followers']['skipped_rows']);
        self::assertSame(1, $results['follow_requests']['rows']);

        $db = $this->server->runtime->database;
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM draft WHERE account_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            "SELECT COUNT(*) FROM social_scheduled_post WHERE author_id = :id AND state = 'scheduled'",
            ['id' => 'alice'],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_follower WHERE local_user_id = :id AND actor_id = :actor',
            ['id' => 'alice', 'actor' => 'https://old.example/@bob'],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM follow_request WHERE target_account_id = :id AND actor_handle = :handle',
            ['id' => 'alice', 'handle' => 'dave'],
        ));
        // Deferred and unknown sections never write.
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM social_post'));
    }

    /**
     * @return array<string, mixed>
     */
    private function mappedDocument(string $postId, ?string $pinPostId = null, ?string $archivePostId = null): array
    {
        $postUrl = 'http://localhost:3000/api/v1/posts/' . rawurlencode($postId);
        $pinPostId ??= $postId;
        $archivePostId ??= $postId;
        $pinPostUrl = 'http://localhost:3000/api/v1/posts/' . rawurlencode($pinPostId);
        $archivePostUrl = 'http://localhost:3000/api/v1/posts/' . rawurlencode($archivePostId);

        return [
            'format' => 'aloha-account-export',
            'version' => 1,
            'instance' => ['url' => 'http://localhost:3000', 'name' => 'Aloha Test'],
            'favourites' => [
                ['post_id' => $postId, 'created_at' => '2026-11-02T09:00:00+00:00', 'post_url' => $postUrl],
            ],
            'bookmarks' => [
                ['post_id' => $postId, 'created_at' => '2026-11-03T09:00:00+00:00', 'post_url' => $postUrl],
            ],
            'pinned_posts' => [
                ['post_id' => $pinPostId, 'position' => 0, 'pinned_at' => '2026-11-04T09:00:00+00:00', 'post_url' => $pinPostUrl],
            ],
            'archived_posts' => [
                ['post_id' => $archivePostId, 'archived_at' => '2026-11-05T09:00:00+00:00', 'post_url' => $archivePostUrl],
            ],
            'drafts' => [
                [
                    'context' => 'composer',
                    'content' => 'restore me',
                    'content_warning' => null,
                    'visibility' => 'public',
                    'language' => null,
                    'attachment_ids' => '["att-from-source"]',
                    'in_reply_to_id' => $postId,
                    'quoted_post_id' => null,
                    'poll_options' => '["yes","no"]',
                    'poll_multiple' => 0,
                    'poll_hide_totals' => 0,
                    'poll_expires_in' => 3600,
                    'updated_at' => '2026-11-06T09:00:00+00:00',
                ],
            ],
            'scheduled_posts' => [
                [
                    'content' => 'scheduled restore',
                    'content_warning' => null,
                    'visibility' => 'public',
                    'language' => null,
                    'attachment_ids' => '["att-from-source"]',
                    'recipient_ids' => '[]',
                    'in_reply_to_id' => $postId,
                    'scheduled_at' => (new \DateTimeImmutable('+2 days'))->format(\DateTimeInterface::ATOM),
                    'created_at' => '2026-11-07T09:00:00+00:00',
                    'state' => 'scheduled',
                    'published_at' => null,
                    'failure_reason' => null,
                    'poll' => null,
                ],
            ],
        ];
    }

    public function testMappedSectionsResolvePostsHostedOnTheTarget(): void
    {
        $post = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'a local post', Visibility::Public),
        );
        // Archiving drops a post's pins, so the pin and the archive target
        // different posts — the same split a real export has when only some
        // posts were archived.
        $pinPost = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'a pinnable post', Visibility::Public),
        );

        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $this->mappedDocument($post->id, $pinPost->id, $post->id),
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $results = [];
        foreach (json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'] as $result) {
            $results[$result['name']] = $result;
        }

        foreach (['favourites', 'bookmarks', 'pinned_posts', 'archived_posts', 'drafts', 'scheduled_posts'] as $name) {
            self::assertSame('applied', $results[$name]['status'], $name);
            self::assertSame(1, $results[$name]['rows'], $name);
            self::assertSame(0, $results[$name]['skipped_rows'], $name);
            self::assertNotEmpty($results[$name]['undo'], $name);
        }

        $db = $this->server->runtime->database;
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_favourite WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post->id],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_bookmark WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post->id],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_post_pin WHERE owner_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $pinPost->id],
        ));
        self::assertNotNull($db->fetchValue(
            'SELECT archived_at FROM social_post WHERE id = :post',
            ['post' => $post->id],
        ));

        // Media never crosses: the source attachment id was dropped, not copied.
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM social_attachment'));
        $draft = $db->fetchOne('SELECT * FROM draft WHERE account_id = :id', ['id' => 'alice']);
        self::assertSame('[]', (string) $draft['attachment_ids']);
        self::assertSame($post->id, (string) $draft['in_reply_to_id']);
        $scheduled = $db->fetchOne(
            "SELECT * FROM social_scheduled_post WHERE author_id = :id AND state = 'scheduled'",
            ['id' => 'alice'],
        );
        self::assertSame('[]', (string) $scheduled['attachment_ids']);
        self::assertSame($post->id, (string) $scheduled['in_reply_to_id']);
    }

    public function testMappedSectionsAreIdempotent(): void
    {
        $post = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'another local post', Visibility::Public),
        );
        $pinPost = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'another pinnable post', Visibility::Public),
        );
        $document = $this->mappedDocument($post->id, $pinPost->id, $post->id);
        // Two drafts share the (account, context) key space; the second run
        // must not overwrite or duplicate.
        $this->server->json('POST', '/api/v1/host/import/apply', $document, $this->cookies, $this->csrf);
        $second = $this->server->json('POST', '/api/v1/host/import/apply', $document, $this->cookies, $this->csrf);
        self::assertSame(200, $second->status, $second->body);
        $results = [];
        foreach (json_decode($second->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'] as $result) {
            $results[$result['name']] = $result;
        }

        foreach (['favourites', 'bookmarks', 'pinned_posts', 'archived_posts', 'drafts', 'scheduled_posts'] as $name) {
            self::assertSame(0, $results[$name]['rows'], $name);
        }

        $db = $this->server->runtime->database;
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM social_favourite WHERE user_id = :id', ['id' => 'alice']));
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM draft WHERE account_id = :id', ['id' => 'alice']));
        self::assertSame(1, (int) $db->fetchValue(
            "SELECT COUNT(*) FROM social_scheduled_post WHERE author_id = :id AND state = 'scheduled'",
            ['id' => 'alice'],
        ));
    }

    public function testMappedRowsThatDoNotResolveAreSkipped(): void
    {
        $document = $this->mappedDocument('no-such-post');
        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $document,
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $response->status, $response->body);
        $results = [];
        foreach (json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['import']['results'] as $result) {
            $results[$result['name']] = $result;
        }

        // The draft has an unresolvable reply target: the reference is dropped
        // but the draft itself still restores. The scheduled row cannot keep
        // a reply it cannot resolve, so it is skipped entirely.
        self::assertSame(1, $results['drafts']['rows']);
        self::assertSame(0, $results['scheduled_posts']['rows']);
        self::assertSame(1, $results['scheduled_posts']['skipped_rows']);
        foreach (['favourites', 'bookmarks', 'pinned_posts', 'archived_posts'] as $name) {
            self::assertSame(0, $results[$name]['rows'], $name);
            self::assertSame(1, $results[$name]['skipped_rows'], $name);
        }
    }

    public function testUndoReversesRecordedMappedWrites(): void
    {
        $post = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'undo me', Visibility::Public),
        );
        $pinPost = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'undo pin', Visibility::Public),
        );
        $this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $this->mappedDocument($post->id, $pinPost->id, $post->id),
            $this->cookies,
            $this->csrf,
        );

        $db = $this->server->runtime->database;
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM social_favourite WHERE user_id = :id', ['id' => 'alice']));
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM social_post_pin WHERE owner_id = :id', ['id' => 'alice']));

        // Collect every recorded undo op from a fresh apply and reverse them
        // through the service, the same order ImportJobs::rollback uses.
        $operations = [];
        $post2 = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'undo me too', Visibility::Public),
        );
        $pinPost2 = $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'undo pin too', Visibility::Public),
        );
        $apply = json_decode($this->server->json(
            'POST',
            '/api/v1/host/import/apply',
            $this->mappedDocument($post2->id, $pinPost2->id, $post2->id),
            $this->cookies,
            $this->csrf,
        )->body, true)['import'];
        foreach (array_reverse($apply['results']) as $result) {
            foreach (array_reverse($result['undo'] ?? []) as $op) {
                $operations[] = $op;
            }
        }

        $account = $this->server->runtime->accounts->find('alice');
        self::assertNotNull($account);
        $outcome = $this->server->runtime->imports->undo($account, $operations);
        self::assertSame(0, $outcome['failed']);
        self::assertGreaterThan(0, $outcome['undone']);

        self::assertSame(0, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_favourite WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post2->id],
        ));
        self::assertSame(0, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_bookmark WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post2->id],
        ));
        self::assertSame(0, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_post_pin WHERE owner_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $pinPost2->id],
        ));
        self::assertNull($db->fetchValue(
            'SELECT archived_at FROM social_post WHERE id = :post',
            ['post' => $post2->id],
        ));
    }
}
