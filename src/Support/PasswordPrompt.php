<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Support;

/**
 * Interactive password entry for the operator console scripts.
 *
 * On a TTY the echo is suppressed while typing (stty -echo, always
 * restored in the finally block); piped stdin keeps the plain read and
 * says so on the output stream, because claiming suppression there
 * would be dishonest. The returned value has trailing CR/LF stripped,
 * matching the previous inline reads in both account scripts.
 */
final class PasswordPrompt
{
    /**
     * @param resource $input
     * @param resource $output
     */
    public static function read($input, $output, string $prompt): string
    {
        fwrite($output, $prompt);

        if (PHP_OS_FAMILY !== 'Windows' && stream_isatty($input)) {
            shell_exec('stty -echo');
            try {
                $line = fgets($input);
            } finally {
                shell_exec('stty echo');
                fwrite($output, "\n");
            }

            return rtrim((string) $line, "\r\n");
        }

        $line = fgets($input);
        fwrite($output, "Note: the password was read from standard input without echo suppression.\n");

        return rtrim((string) $line, "\r\n");
    }
}
