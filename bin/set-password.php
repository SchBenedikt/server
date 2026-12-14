<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordPolicy;
use AlohaSocial\Server\Bootstrap\ApplicationFactory;
use AlohaSocial\Server\Config\HostConfig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// $argv is unset when register_argc_argv=Off; do not depend on that ini.
$argv ??= [];

$options = array_slice($argv, 1);
$handle = null;
$password = null;

foreach ($options as $option) {
    if (str_starts_with($option, '--password=')) {
        $password = substr($option, 11);
    } elseif ($handle === null) {
        $handle = $option;
    } else {
        fwrite(STDERR, 'Unexpected argument: ' . $option . "\n");
        exit(2);
    }
}

if ($handle === null) {
    fwrite(STDERR, "Usage: php bin/set-password.php <handle> [--password=secret]\n");
    exit(2);
}

$handle = strtolower(trim($handle));

if ($password === null) {
    fwrite(STDERR, 'New password for ' . $handle . ': ');
    $password = rtrim((string) fgets(STDIN), "\r\n");

    if ($password === '') {
        fwrite(STDERR, "A password is required.\n");
        exit(2);
    }

    fwrite(STDERR, "Note: the password was read from standard input without echo suppression.\n");
}

$passwordError = PasswordPolicy::error($password);
if ($passwordError !== null) {
    fwrite(STDERR, $passwordError . "\n");
    exit(2);
}

try {
    $runtime = (new ApplicationFactory(HostConfig::load($root), $root))->boot();

    $account = $runtime->accountsAuth->accounts->findByHandle($handle);
    if ($account === null) {
        fwrite(STDERR, "No account with the handle @" . $handle . ".\n");
        exit(1);
    }

    $runtime->accountsAuth->accounts->updatePasswordHash($account->id, (new PasswordHasher())->hash($password));

    // A CLI password change is the operator's lock-out tool for a
    // compromised account, so it must revoke exactly like an emailed or
    // admin-initiated reset: web sessions, native-PDS sessions, Mastodon
    // OAuth tokens/codes, outstanding MFA challenges and any pending
    // email-address change. Revoking only web sessions (the previous
    // behaviour) left 30/90-day bearer credentials valid.
    $now = Time::format($runtime->clock->now());
    $runtime->database->execute('DELETE FROM session WHERE account_id = :account_id', ['account_id' => $account->id]);
    $runtime->database->execute('DELETE FROM atproto_session WHERE account_id = :account_id', ['account_id' => $account->id]);
    $runtime->database->execute(
        'UPDATE mastodon_oauth_token SET revoked_at = :now WHERE account_id = :account_id AND revoked_at IS NULL',
        ['now' => $now, 'account_id' => $account->id],
    );
    $runtime->database->execute(
        'UPDATE mastodon_oauth_code SET consumed_at = :now WHERE account_id = :account_id AND consumed_at IS NULL',
        ['now' => $now, 'account_id' => $account->id],
    );
    $runtime->database->execute('DELETE FROM mfa_pending WHERE account_id = :account_id', ['account_id' => $account->id]);
    $runtime->accountsAuth->emailChange->cancelForAccount($account->id);

    fwrite(STDOUT, 'Password updated for @' . $account->id . "; all credentials revoked.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'Could not update the password: ' . $exception->getMessage() . "\n");
    exit(1);
}
