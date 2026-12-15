<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordPolicy;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;
use function trim;

final class PasswordPolicyTest extends TestCase
{
    public function testPolicyCountsCharactersAndKeepsSpaces(): void
    {
        self::assertNull(PasswordPolicy::error('  eight  '));
        self::assertNotNull(PasswordPolicy::error(' seven '));
        self::assertNull(PasswordPolicy::error(str_repeat('ä', PasswordPolicy::MIN_LENGTH)));
        self::assertNotNull(PasswordPolicy::error(str_repeat('ä', PasswordPolicy::MIN_LENGTH - 1)));
    }

    public function testByteLimitMatchesTheConfiguredHasher(): void
    {
        $limit = PasswordPolicy::maxBytes();

        self::assertSame(
            PasswordHasher::supportsArgon2id() ? PasswordPolicy::MAX_LENGTH : PasswordHasher::BCRYPT_MAX_BYTES,
            $limit,
        );
        self::assertNull(PasswordPolicy::error(str_repeat('a', $limit)));
        self::assertNotNull(PasswordPolicy::error(str_repeat('a', $limit + 1)));
    }

    public function testHasherVerifiesTheExactSecretIncludingWhitespace(): void
    {
        $hasher = new PasswordHasher();
        $password = '  exact secret  ';
        $hash = $hasher->hash($password);

        self::assertTrue($hasher->verify($password, $hash));
        self::assertFalse($hasher->verify(trim($password), $hash));
        self::assertFalse($hasher->needsRehash($hash));
    }

    public function testCommonPasswordsAreRejected(): void
    {
        foreach (['password', 'Password1', '12345678', '  password  ', 'letmein2026', 'qwerty123', 'alohasocial', '123456'] as $common) {
            self::assertNotNull(PasswordPolicy::error($common), $common);
        }
        self::assertStringContainsString('too common', (string) PasswordPolicy::error('password'));
    }

    public function testUncommonPassphrasesStillPass(): void
    {
        self::assertNull(PasswordPolicy::error('correct-horse-battery-staple'));
        // Only exact matches are screened; a listed word inside a longer
        // unique passphrase is fine.
        self::assertNull(PasswordPolicy::error('my-password-is-great-2026'));
        self::assertNull(PasswordPolicy::error('Tr7$kQ9!mZ2#wobble'));
    }
}
