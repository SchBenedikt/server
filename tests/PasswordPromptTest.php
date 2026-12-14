<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Support\PasswordPrompt;
use PHPUnit\Framework\TestCase;

/**
 * The non-TTY path is the testable contract: piped input returns the
 * line without CR/LF and says on the output stream that no echo
 * suppression happened. The TTY path (stty -echo around fgets) cannot
 * be exercised without a pseudo-terminal; it shares the same return
 * contract and is covered by the scripts' own smoke usage.
 */
final class PasswordPromptTest extends TestCase
{
    public function testPipedInputIsReturnedWithoutCrLfAndNotesTheMissingSuppression(): void
    {
        [$result, $output] = $this->promptWithInput("s3cret-pw\r\n");

        self::assertSame('s3cret-pw', $result);
        self::assertStringContainsString('Password: ', $output);
        self::assertStringContainsString('without echo suppression', $output);
    }

    public function testEmptyLineReturnsEmptyString(): void
    {
        [$result] = $this->promptWithInput("\n");

        self::assertSame('', $result);
    }

    /**
     * @return array{string, string}
     */
    private function promptWithInput(string $input): array
    {
        $in = fopen('php://memory', 'r+b');
        self::assertIsResource($in);
        fwrite($in, $input);
        rewind($in);
        $out = fopen('php://memory', 'w+b');
        self::assertIsResource($out);

        $result = PasswordPrompt::read($in, $out, 'Password: ');
        rewind($out);
        $output = (string) stream_get_contents($out);
        fclose($in);
        fclose($out);

        return [$result, $output];
    }
}
