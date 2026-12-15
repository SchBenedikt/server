<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Cutover\CutoverRunnerFactory;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The standalone cutover wiring: the factory builds a runner over
 * this host's stores, the round trip over the same instance is a
 * no-op, and an export imports cleanly into a fresh instance.
 */
final class CutoverRunnerFactoryTest extends TestCase
{
    public function testRoundTripAndCrossInstanceImport(): void
    {
        $source = new TestServer();
        $account = $source->createAccount('alice');

        $posts = new PdoPostRepository($source->runtime->database);
        $posts->insert(new Post(
            'post-1',
            $account->id,
            'Hello from the old instance',
            Visibility::Public,
            Time::parse('2026-11-11T10:00:00Z'),
            poll: new Poll([new PollOption('Yes', 3), new PollOption('No', 1)], false, false, Time::parse('2026-11-18T10:00:00Z'), 4, 4),
        ));

        $runner = CutoverRunnerFactory::create(
            $source->runtime->database,
            $source->config,
            new AccountRepository($source->runtime->database, new SystemClock()),
            new SystemClock(),
        );

        $roundTrip = $runner->verifyRoundTrip(Time::parse('2026-11-11T15:00:00Z'));
        self::assertTrue($roundTrip->passed());
        self::assertContains('queue', $roundTrip->export->omittedSections);
        self::assertContains('accounts', $roundTrip->import->deferredSections);

        $export = $runner->export(Time::parse('2026-11-11T15:00:00Z'));
        self::assertSame(1, $export->counts()['accounts'] ?? null);
        self::assertSame(1, $export->counts()['posts'] ?? null);
        self::assertSame($account->id, $export->dataset['accounts'][0]['local_user_id']);

        $json = $runner->exportJson(Time::parse('2026-11-11T15:00:00Z'));
        self::assertTrue($runner->validate($json)->passed());

        $destination = new TestServer();
        $destinationRunner = CutoverRunnerFactory::create(
            $destination->runtime->database,
            $destination->config,
            new AccountRepository($destination->runtime->database, new SystemClock()),
            new SystemClock(),
        );
        $import = $destinationRunner->import($json);
        self::assertTrue($import->accepted(), json_encode($import->conflicts, JSON_THROW_ON_ERROR));
        self::assertSame(1, $import->imported['posts'] ?? null);

        $moved = (new PdoPostRepository($destination->runtime->database))->find('post-1');
        self::assertNotNull($moved);
        self::assertSame(4, $moved->poll?->votesCount);
    }
}
