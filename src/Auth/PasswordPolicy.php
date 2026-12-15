<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Auth;

/**
 * The host's single password policy.
 *
 * Every path that creates or replaces a password validates through this class:
 * setup, registration, administration, the emailed reset flow and the CLI
 * tools. Keeping the limits in one place prevents a password that one entry
 * point accepts from being silently rejected by another.
 *
 * Besides length, new passwords are screened against a built-in list of
 * the most common passwords (plus generated year/suffix variants of the
 * classic bases): an exact match after trimming and lower-casing is
 * refused. This is a local top-list, not a breach corpus — it stops the
 * passwords everyone tries first and cannot prove a given passphrase is
 * absent from any particular leak.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;

    /**
     * The byte limit protects the hasher from unbounded request bodies. A
     * password of 4096 bytes is far beyond any human passphrase.
     */
    public const MAX_LENGTH = 4096;

    public static function maxBytes(): int
    {
        return PasswordHasher::maxPasswordBytes();
    }

    /**
     * A user-facing error for an unacceptable password, or null when it is
     * acceptable.
     */
    public static function error(string $password): ?string
    {
        if (mb_strlen($password, 'UTF-8') < self::MIN_LENGTH) {
            return 'The password needs at least ' . self::MIN_LENGTH . ' characters.';
        }

        if (strlen($password) > self::maxBytes()) {
            return 'The password is too long for the configured hasher (maximum '
                . self::maxBytes() . ' bytes).';
        }

        if (self::isCommonPassword($password)) {
            return 'The password is too common and appears in public breach lists. '
                . 'Choose a less predictable passphrase.';
        }

        return null;
    }

    /** @var array<string, true>|null */
    private static ?array $commonPasswords = null;

    private static function isCommonPassword(string $password): bool
    {
        $normalized = mb_strtolower(trim($password), 'UTF-8');
        if ($normalized === '') {
            return false;
        }

        self::$commonPasswords ??= self::buildCommonPasswordList();

        return isset(self::$commonPasswords[$normalized]);
    }

    /**
     * The classic most-common passwords plus generated suffix variants
     * (`1`, `123`, `!`, recent years) of the word bases. Longer passphrases
     * that merely contain a listed word are not screened — only exact
     * matches of the whole (trimmed, lower-cased) password.
     *
     * @return array<string, true>
     */
    private static function buildCommonPasswordList(): array
    {
        $bases = [
            'password', 'passw0rd', 'p@ssw0rd', 'passwd', 'letmein', 'welcome',
            'admin', 'administrator', 'login', 'master', 'dragon', 'monkey',
            'football', 'baseball', 'sunshine', 'shadow', 'superman', 'batman',
            'trustno1', 'iloveyou', 'nicole', 'michelle', 'jessica', 'ashley',
            'michael', 'ninja', 'mustang', 'freedom', 'whatever', 'qazwsx',
            'starwars', 'pokemon', 'naruto', 'hello123', 'secret', 'hacker',
            'destiny', 'computer', 'charlie', 'thomas', 'jordan', 'hunter',
            'ranger', 'buster', 'soccer', 'hockey', 'killer', 'george', 'crazy',
            'damien', 'pepper', 'changeme', 'default', 'root', 'guest', 'demo',
            'test123', 'alpha', 'access', 'flower', 'hottie', 'loveme', 'zaq1zaq1',
            'football1', 'cheese', 'orange', 'violet', 'snoopy', 'guitar', 'silver',
            'golden', 'happy', 'summer', 'winter', 'spring', 'autumn', 'purple',
            'diamond', 'tiger', 'lion', 'eagle', 'falcon', 'wizard', 'warrior',
            'knight', 'viking', 'samurai', 'cowboy', 'bandit', 'sniper', 'tango',
            'sierra', 'alpha1', 'bravo', 'mango', 'banana', 'apple1', 'strawberry',
            'chocolate', 'cookies', 'coffee', 'whisky', 'vodka', 'beer123',
            'alohasocial', 'aloha123', 'social1', 'instance', 'qwerty', 'asdfgh', 'zxcvbnm',
        ];
        $exact = [
            '123456', '1234567', '12345678', '123456789', '1234567890',
            '12345', '1234', '123123', '111111', '11111111', '000000',
            '00000000', '12121212', '11223344', '123123123', '87654321',
            '0987654321', '654321', 'qwerty', 'qwertyuiop', 'asdfgh',
            'zxcvbn', '1q2w3e4r', '1qaz2wsx', 'qazwsx123', 'abcd1234',
            'abc123', 'a123456', '_passw0rd', 'pass_word', 'password123',
            'password1', 'password1234', '123qwe', 'qwe123', '7777777',
            '88888888', '999999999', '666666', '696969', 'love123',
        ];

        $list = [];
        foreach ($exact as $word) {
            $list[$word] = true;
        }
        foreach ($bases as $word) {
            $list[$word] = true;
            foreach (['1', '12', '123', '1234', '!', '2023', '2024', '2025', '2026', '007', '69', '99'] as $suffix) {
                $list[$word . $suffix] = true;
            }
        }

        return $list;
    }
}
