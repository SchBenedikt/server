<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Community\FeaturedTags;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The host featured-tag store doubles as the core FeaturedTagRepository, so
 * the UI pin list and the Mastodon featured_tags surface are one truth.
 * Assertions mirror the core contract (idempotent feature, owner scope),
 * with the one documented deviation: profile order is `position`, not a
 * timestamp tie-break.
 */
final class HostFeaturedTagRepositoryTest extends TestCase
{
    public function testFeatureIsIdempotentAndKeepsPositionAndTimestamp(): void
    {
        $server = new TestServer();
        $server->createAccount();
        $tags = new FeaturedTags($server->runtime->database, $server->runtime->clock);

        $first = Time::parse('2026-11-11T10:00:00Z');
        $later = Time::parse('2026-11-12T10:00:00Z');

        self::assertTrue($tags->feature('alice', 'bbb', $first));
        self::assertTrue($tags->feature('alice', 'aaa', $first));
        self::assertFalse($tags->feature('alice', 'bbb', $later));

        // Position order (insertion), not the core's tag tie-break: the
        // profile order is the feature the host UI promises.
        self::assertSame(['bbb', 'aaa'], $tags->tags('alice'));
        self::assertSame(2, $tags->count('alice'));
        self::assertEquals($first, $tags->find('alice', 'bbb')?->featuredAt);
        self::assertNull($tags->find('bob', 'bbb'));
    }

    public function testUnfeatureAndReplacePreserveSurvivorTimestamps(): void
    {
        $server = new TestServer();
        $server->createAccount();
        $tags = new FeaturedTags($server->runtime->database, $server->runtime->clock);

        $pinned = Time::parse('2026-11-11T10:00:00Z');
        self::assertTrue($tags->feature('alice', 'php', $pinned));

        // A host replace() reorder must not rewrite when survivors were pinned.
        $tags->replace('alice', ['dev', 'php']);
        self::assertSame(['dev', 'php'], $tags->tags('alice'));
        self::assertEquals($pinned, $tags->find('alice', 'php')?->featuredAt);

        self::assertTrue($tags->unfeature('alice', 'dev'));
        self::assertFalse($tags->unfeature('alice', 'dev'));
        self::assertSame(['php'], $tags->tags('alice'));
        self::assertSame([], $tags->list('bob'));
    }
}
