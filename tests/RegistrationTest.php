<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\RegistrationException;
use AlohaSocial\Server\Accounts\RegistrationService;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Tests\Support\TestServer;
use AlohaSocial\Server\Tests\Support\UniqueViolationConnection;
use PHPUnit\Framework\TestCase;

final class RegistrationTest extends TestCase
{
    public function testClosedRegistrationRefusesNewAccounts(): void
    {
        $server = new TestServer(['registrations' => false]);

        $this->expectException(RegistrationException::class);
        $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', 'correct-horse');
    }

    public function testApprovalCreatesADisabledAccount(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => true,
        ]);

        $account = $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', 'correct-horse');

        self::assertTrue($account->isDisabled());
        self::assertSame('approval', $account->disabledReason);
        self::assertTrue($account->isAwaitingRegistration());
        self::assertSame('newbie', $account->handle);
        self::assertNotNull($server->runtime->database->fetchValue(
            "SELECT disabled_at FROM account WHERE id = 'newbie'",
        ));
    }

    public function testApprovalNotifiesTheMemberWhenAnAdminEnablesTheAccount(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => true,
        ]);
        $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', 'correct-horse');

        $server->runtime->administration->service->enableUser('admin', 'newbie');

        $account = $server->runtime->accountsAuth->accounts->find('newbie');
        self::assertNotNull($account);
        self::assertFalse($account->isDisabled());
        self::assertNull($account->disabledReason);

        self::assertSame(1, (int) $server->runtime->database->fetchValue(
            "SELECT COUNT(*) FROM mail_outbox WHERE kind = 'account_approved' AND account_id = 'newbie'",
        ));
    }

    public function testSuspendedAccountsDoNotSendAnApprovalNotice(): void
    {
        $server = new TestServer();
        $server->createAccount('alice', 'alice@example.test');

        $server->runtime->administration->service->disableUser('admin', 'alice');
        $server->runtime->administration->service->enableUser('admin', 'alice');

        self::assertSame(0, (int) $server->runtime->database->fetchValue(
            "SELECT COUNT(*) FROM mail_outbox WHERE kind = 'account_approved'",
        ));
    }

    public function testDuplicateRegistrationIsAConflictInsteadOfAnUnhandledWrite(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => false,
        ]);
        $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', 'correct-horse');

        $this->expectException(RegistrationException::class);
        $this->expectExceptionMessage('already in use');
        $server->runtime->accountsAuth->registration->register('newbie', 'other@example.test', 'correct-horse');
    }

    public function testPostgresUniqueViolationStillMapsToAConflict(): void
    {
        $server = new TestServer(['registrations' => true, 'registration_approval' => false]);

        // PostgreSQL reports a duplicate key as SQLSTATE 23505, not the
        // 23000 SQLite and MySQL produce; the conflict mapping must cover
        // both or a racing signup 500s on Postgres (#194).
        $connection = new UniqueViolationConnection($server->runtime->database, 'INSERT INTO account');
        $registration = new RegistrationService(
            $server->config,
            new AccountRepository($connection, new SystemClock()),
            new PasswordHasher(),
            $connection,
        );

        try {
            $registration->register('racer', 'racer@example.test', 'correct-horse');
            self::fail('The injected unique violation should surface as a conflict.');
        } catch (RegistrationException $exception) {
            self::assertSame(409, $exception->status);
            self::assertStringContainsString('already in use', $exception->getMessage());
        }
    }

    public function testAccountSearchDoesNotMatchPrivateEmailAddresses(): void
    {
        $server = new TestServer();
        $server->createAccount('alice', 'private-alice@example.test');

        self::assertSame([], $server->runtime->accountsAuth->directory->search('private-alice@example.test', 20, 0));
        self::assertSame(['alice'], $server->runtime->accountsAuth->directory->search('ali', 20, 0));
    }

    public function testWithoutApprovalTheAccountCanSignInImmediately(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => false,
        ]);

        $account = $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', 'correct-horse');

        self::assertFalse($account->isDisabled());
        $login = $server->login('newbie', 'correct-horse');
        self::assertSame(303, $login['response']->status);
    }

    public function testRegistrationPreservesLeadingAndTrailingPasswordSpaces(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => false,
        ]);
        $password = '  spaced password  ';

        $server->runtime->accountsAuth->registration->register('newbie', 'new@example.test', $password);

        self::assertSame(303, $server->login('newbie', $password)['response']->status);
        self::assertSame(401, $server->login('newbie', trim($password))['response']->status);
    }

    public function testNativePdsStatusIsExposedToItsOwnerOnly(): void
    {
        $server = new TestServer([
            'atproto_pds' => true,
            'atproto_pds_url' => 'https://social.example',
            'atproto_pds_handle_domain' => 'social.example',
            'atproto_plc_url' => 'https://plc.directory',
        ]);
        $server->createAccount('alice', 'alice@example.test');
        $session = $server->signIn('alice');

        $anonymous = $server->send('GET', '/api/v1/host/atproto');
        self::assertSame(401, $anonymous->status);

        $response = $server->send('GET', '/api/v1/host/atproto', [
            'cookies' => $session['cookies'],
        ]);
        self::assertSame(200, $response->status);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body['enabled']);
        self::assertNull($body['identity']);
        self::assertSame('social.example', $body['handle_domain']);
    }

    public function testProtectedPagesSendAnonymousVisitorsBackAfterSignIn(): void
    {
        $server = new TestServer();

        $app = $server->send('GET', '/admin');
        self::assertSame(303, $app->status);
        self::assertSame('/login?next=%2Fadmin', $app->headers['Location'] ?? '');

        $login = $server->send('GET', '/login', ['query' => ['next' => '/admin']]);
        self::assertSame(200, $login->status);
        self::assertStringContainsString('name="return_to" value="/admin"', $login->body);

        foreach (['https://evil.example', '//evil.example', '/\\evil'] as $unsafe) {
            $rejected = $server->send('GET', '/login', ['query' => ['next' => $unsafe]]);
            self::assertSame(200, $rejected->status);
            self::assertStringNotContainsString('name="return_to"', $rejected->body);
        }
    }

    public function testTheAdminBookmarkHandsOverToTheSharedConsole(): void
    {
        $server = new TestServer();
        $server->createAccount('admin', 'admin@example.test', TestServer::PASSWORD, true);
        $session = $server->signIn('admin');

        $response = $server->send('GET', '/admin', ['cookies' => $session['cookies']]);

        // The standalone HTML admin console is served at /admin again.
        self::assertSame(200, $response->status);
        self::assertStringContainsString('admin.css', $response->body);
        self::assertStringContainsString('admin.js', $response->body);
    }

    public function testAdminSettingsWriteThePersistentEnvFile(): void
    {
        $server = new TestServer();
        $server->createAccount('admin', 'admin@example.test', TestServer::PASSWORD, true);

        $result = $server->runtime->administration->service->updateSettings('admin', [
            'registrations' => true,
            'registration_approval' => false,
            'core_channel' => 'release',
            'core_version' => '0.7.0',
            'atproto_pds' => false,
            'atproto_pds_url' => 'https://social.example',
            'atproto_pds_handle_domain' => 'social.example',
            'atproto_plc_url' => 'https://plc.directory',
        ]);

        self::assertTrue($result['restart_required']);
        self::assertTrue($result['registrations']['enabled']);
        self::assertFalse($result['registrations']['approval']);

        $env = (string) file_get_contents($server->config->envFile);
        self::assertStringContainsString('ALOHASOCIAL_REGISTRATIONS=true', $env);
        self::assertStringContainsString('ALOHASOCIAL_REGISTRATION_APPROVAL=false', $env);
        self::assertStringContainsString('ALOHASOCIAL_CORE_CHANNEL=release', $env);
        self::assertStringContainsString('ALOHASOCIAL_CORE_VERSION=0.7.0', $env);
    }
}
