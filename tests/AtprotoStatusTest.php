<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class AtprotoStatusTest extends TestCase
{
    public function testIdentityStatusReportsReadinessAndCounts(): void
    {
        $server = new TestServer([
            'instance_url' => 'https://social.example',
            'atproto_publish' => true,
            'atproto_pds' => true,
            'atproto_pds_url' => 'https://social.example',
            'atproto_pds_handle_domain' => 'social.example',
            'atproto_plc_url' => 'https://plc.directory',
        ]);
        $server->createAccount('alice', 'alice@example.test');
        $session = $server->signIn('alice');
        $server->runtime->database->execute(
            'INSERT INTO social_pds_identity'
            . ' (local_user_id, did, handle, signing_key_id, rotation_key_id, head_cid, head_rev, seq, created_at, updated_at)'
            . " VALUES ('alice', 'did:plc:test', 'alice.social.example', 'sign', 'rotate', NULL, NULL, 0,"
            . " '2026-11-18T10:00:00Z', '2026-11-18T10:00:00Z')",
        );
        $created = $server->json('POST', '/xrpc/com.atproto.server.createSession', [
            'identifier' => 'alice',
            'password' => TestServer::PASSWORD,
        ]);
        self::assertSame(200, $created->status, $created->body);

        $post = $server->runtime->app->posts->create(new CreatePost('alice', 'Published to Bsky', Visibility::Public));
        $server->runtime->database->execute(
            'INSERT INTO social_atproto_publication'
            . ' (local_user_id, account_did, post_id, rkey, uri, cid, pds_url, published_at)'
            . ' VALUES (:user, :did, :post, :rkey, :uri, :cid, :pds, :published)',
            [
                'user' => 'alice',
                'did' => 'did:plc:test',
                'post' => $post->id,
                'rkey' => 'abcdefghijklm',
                'uri' => 'at://did:plc:test/app.bsky.feed.post/abcdefghijklm',
                'cid' => 'bafypublished',
                'pds' => 'https://social.example',
                'published' => '2026-11-24T11:30:00Z',
            ],
        );

        $response = $server->send('GET', '/api/v1/host/atproto', ['cookies' => $session['cookies']]);
        self::assertSame(200, $response->status, $response->body);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($body['readiness']['ready']);
        self::assertTrue($body['readiness']['pds']['ready']);
        self::assertTrue($body['readiness']['pds']['matches_instance_origin']);
        self::assertSame([], $body['readiness']['issues']);
        self::assertSame(1, $body['stats']['sessions_active']);
        self::assertSame(1, $body['stats']['publications']);
    }
}
