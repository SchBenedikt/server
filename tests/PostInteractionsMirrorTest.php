<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Atproto\AtprotoDeleter;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublisher;
use AlohaSocial\Core\Domain\Federation\InboxResolver;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\Atproto\AtprotoInteractionService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Interactions\PostInteractions;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The ATProto mirror must report a disconnected account with its own
 * reason, not the generic interaction failure. Regression: the catch
 * named a non-existent Domain\Atproto exception class, so the real
 * Service\Atproto exception fell through to the Throwable arm. The
 * service under test is the real (final) AtprotoInteractionService
 * wired without an account resolver, so its writes fail disconnected.
 */
final class PostInteractionsMirrorTest extends TestCase
{
    public function testMirrorBoostReportsADisconnectedAtprotoAccount(): void
    {
        $interactions = $this->interactions();

        self::assertSame(
            ['state' => 'failed', 'retryable' => false, 'reason' => 'atproto_account_not_connected'],
            $interactions->mirrorBoost('alice', 'post-1', true),
        );
    }

    public function testMirrorBoostReportsADisconnectedAtprotoAccountOnUndo(): void
    {
        $interactions = $this->interactions();

        self::assertSame(
            ['state' => 'failed', 'retryable' => false, 'reason' => 'atproto_account_not_connected'],
            $interactions->mirrorBoost('alice', 'post-1', false),
        );
    }

    private function interactions(): PostInteractions
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $connection = new PdoConnection($pdo);
        $connection->execute(
            'CREATE TABLE account_preference ('
            . 'account_id TEXT PRIMARY KEY, default_visibility TEXT, default_quote_policy TEXT, dm_policy TEXT,'
            . ' show_boosts INTEGER, show_replies INTEGER, grouped_conversations INTEGER, discoverable INTEGER,'
            . ' locked INTEGER, notify_follows INTEGER, notify_favourites INTEGER, notify_boosts INTEGER,'
            . ' notify_mentions INTEGER, mirror_likes_to_atproto INTEGER, mirror_boosts_to_atproto INTEGER,'
            . ' recommendations_opt_out INTEGER, mirror_atproto_account_did TEXT, onboarding_dismissed_at TEXT,'
            . ' dismissed_announcements TEXT, ui_locale TEXT, ui_density TEXT, updated_at TEXT)',
        );
        $connection->execute(
            "INSERT INTO account_preference (account_id, mirror_likes_to_atproto, mirror_boosts_to_atproto)"
            . " VALUES ('alice', 1, 1)",
        );

        $clock = new FrozenClock(new DateTimeImmutable('2026-12-14T00:00:00Z'));
        $atproto = new AtprotoInteractionService(
            new ArrayConfig(['social' => ['atproto.publish' => 'true']]),
            new InMemoryPostRepository(),
            $this->createMock(AtprotoPublicationRepository::class),
            null,
            $this->createMock(AtprotoPublisher::class),
            null,
            $clock,
            $this->createMock(AtprotoDeleter::class),
        );

        $postService = new PostService(
            new InMemoryPostRepository(),
            new InMemoryAttachmentRepository(),
            new InMemoryJobQueue($clock, new RandomIdGenerator()),
            $this->createMock(InboxResolver::class),
            new ActivityFactory(new ArrayConfig(['social' => ['instance.url' => 'http://localhost:3000']])),
            $clock,
            new RandomIdGenerator(),
        );

        return new PostInteractions(
            $postService,
            $connection,
            $clock,
            new NotificationService(new InMemoryNotificationRepository(), $clock),
            'http://localhost:3000',
            $atproto,
            new Preferences($connection, $clock),
        );
    }
}
