<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class EmailVerificationTest extends TestCase
{
    private function server(): TestServer
    {
        return new TestServer([
            'registrations' => true,
            'registration_approval' => false,
            'registration_email_verify' => true,
        ]);
    }

    public function testRegistrationRequiresEmailVerificationBeforeLogin(): void
    {
        $server = $this->server();

        $form = $server->send('GET', '/signup');
        $cookies = $server->cookiesFrom($form);
        $csrf = $server->csrfFrom($form->body);
        self::assertNotNull($csrf);

        $response = $server->form('/signup', [
            '_csrf' => $csrf,
            'handle' => 'newbie',
            'email' => 'newbie@example.test',
            'display_name' => '',
            'password' => 'correct-horse',
            'password_confirm' => 'correct-horse',
        ], $cookies);
        self::assertSame(303, $response->status);
        self::assertSame('/login?verify=1', $response->header('Location'));

        // Disabled until the mailed link is consumed; no session can start.
        self::assertNotSame(303, $server->login('newbie', 'correct-horse')['response']->status);

        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(1, $mails);
        $message = (string) file_get_contents($mails[0]);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', $message, $match));
        $token = $match[1];

        // The stored row holds only the hash, never the plain token.
        self::assertSame(0, (int) $server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM email_verification WHERE token_hash = :hash',
            ['hash' => $token],
        ));

        $verified = $server->send('GET', '/verify-email', [
            'query' => ['token' => $token],
        ]);
        self::assertSame(200, $verified->status);
        self::assertStringContainsString('Email verified', $verified->body);

        self::assertSame(303, $server->login('newbie', 'correct-horse')['response']->status);

        // Single use: the same link cannot be replayed.
        $replay = $server->send('GET', '/verify-email', [
            'query' => ['token' => $token],
        ]);
        self::assertSame(400, $replay->status);
    }

    public function testVerificationWithApprovalKeepsAccountDisabled(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => true,
            'registration_email_verify' => true,
        ]);

        $account = $server->runtime->accountsAuth->registration->register(
            'pending',
            'pending@example.test',
            'correct-horse',
        );
        self::assertTrue($account->isDisabled());
        self::assertSame('verification', $account->disabledReason);

        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(1, $mails);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', (string) file_get_contents($mails[0]), $match));

        self::assertTrue($server->runtime->accountsAuth->emailVerification->verify($match[1], false));
        $verified = $server->runtime->accountsAuth->accounts->find('pending');
        self::assertNotNull($verified);
        self::assertNotNull($verified->emailVerifiedAt);
        self::assertTrue($verified->isDisabled(), 'Approval must still gate sign-in after verification.');
        self::assertSame('approval', $verified->disabledReason);
    }

    /**
     * Regression: clicking an old verification link must never resurrect an
     * account an administrator suspended after registration, nor rewrite the
     * suspension into the approval queue. The mailbox proof is recorded;
     * the suspension (and its reason) stays exactly as the admin left it.
     */
    public function testVerificationLinkCannotResurrectASuspendedAccount(): void
    {
        $server = $this->server();

        $account = $server->runtime->accountsAuth->registration->register(
            'suspended',
            'suspended@example.test',
            'correct-horse',
        );
        self::assertSame('verification', $account->disabledReason);

        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(1, $mails);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', (string) file_get_contents($mails[0]), $match));
        $token = $match[1];

        // Administrator enables pending review, then suspends for abuse.
        $server->runtime->accountsAuth->accounts->enable('suspended');
        $server->runtime->accountsAuth->accounts->disable('suspended', 'admin');

        self::assertTrue($server->runtime->accountsAuth->emailVerification->verify($token, true));

        $after = $server->runtime->accountsAuth->accounts->find('suspended');
        self::assertNotNull($after);
        self::assertNotNull($after->emailVerifiedAt, 'Mailbox proof is recorded.');
        self::assertTrue($after->isDisabled(), 'Suspension must survive the verification click.');
        self::assertSame('admin', $after->disabledReason);

        // Resend must not mint fresh links for a suspended account either.
        $server->runtime->accountsAuth->emailVerification->resend('suspended');
        self::assertSame(0, (int) $server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM email_verification WHERE account_id = :id',
            ['id' => 'suspended'],
        ));
    }

    public function testInvitedRegistrationVerifiesStraightIntoActivation(): void
    {
        $server = new TestServer([
            'registrations' => true,
            'registration_approval' => true,
            'registration_email_verify' => true,
        ]);
        $server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $invite = $server->runtime->accountsAuth->invitations->create('alice', 1, null, null);

        $account = $server->runtime->accountsAuth->registration->register(
            'invited',
            'invited@example.test',
            'correct-horse',
            null,
            $invite['code'],
        );
        self::assertTrue($account->isDisabled());
        self::assertSame('invite_verification', $account->disabledReason);

        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(1, $mails);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', (string) file_get_contents($mails[0]), $match));

        // The host requires approval, but the invite already pre-approved
        // this registration: mailbox proof must activate the account.
        self::assertTrue($server->runtime->accountsAuth->emailVerification->verify($match[1], false));
        $verified = $server->runtime->accountsAuth->accounts->find('invited');
        self::assertNotNull($verified);
        self::assertNotNull($verified->emailVerifiedAt);
        self::assertFalse($verified->isDisabled());
        self::assertNull($verified->disabledReason);
    }

    public function testExpiredVerificationLinkIsRejectedAndResendStillWorks(): void
    {
        $server = $this->server();
        $server->runtime->accountsAuth->registration->register('newbie', 'newbie@example.test', 'correct-horse');

        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(1, $mails);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', (string) file_get_contents($mails[0]), $match));
        $staleToken = $match[1];

        // Age the outstanding token past its TTL without touching the row
        // shape the service relies on.
        $server->runtime->database->execute(
            "UPDATE email_verification SET expires_at = '2000-01-01T00:00:00Z'",
        );
        self::assertFalse($server->runtime->accountsAuth->emailVerification->verify($staleToken, false));
        self::assertTrue($server->runtime->accountsAuth->accounts->find('newbie')?->isDisabled());

        // Resend replaces the dead token and the fresh link verifies.
        $server->runtime->accountsAuth->emailVerification->resend('newbie@example.test');
        $server->runtime->mail->mailOutbox->dispatch(10);
        $mails = glob($server->config->mailLogDirectory . '/*.eml');
        self::assertCount(2, $mails);
        $tokens = [];
        foreach ($mails as $mail) {
            self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', (string) file_get_contents($mail), $match));
            $tokens[] = $match[1];
        }
        $freshToken = array_values(array_diff($tokens, [$staleToken]))[0] ?? null;
        self::assertNotNull($freshToken, 'resend issued a fresh verification link');

        self::assertTrue($server->runtime->accountsAuth->emailVerification->verify($freshToken, true));
        self::assertFalse($server->runtime->accountsAuth->accounts->find('newbie')?->isDisabled() ?? true);
    }

    public function testResendIsGenericAndIssuesFreshLink(): void
    {
        $server = $this->server();
        $server->runtime->accountsAuth->registration->register('newbie', 'newbie@example.test', 'correct-horse');

        $before = (int) $server->runtime->database->fetchValue('SELECT COUNT(*) FROM email_verification');
        self::assertSame(1, $before);

        $server->runtime->accountsAuth->emailVerification->resend('newbie');
        self::assertSame(1, (int) $server->runtime->database->fetchValue('SELECT COUNT(*) FROM email_verification'));

        // Unknown identifiers change nothing and reveal nothing.
        $server->runtime->accountsAuth->emailVerification->resend('nobody');
        self::assertSame(1, (int) $server->runtime->database->fetchValue('SELECT COUNT(*) FROM email_verification'));
    }
}
