<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The operator console must stay a thin, honest dispatcher: discovery
 * output, clean refusal of unknown commands, and verbatim passthrough.
 */
final class ConsoleScriptTest extends TestCase
{
    private function runConsole(string $args): array
    {
        $root = dirname(__DIR__);
        $output = [];
        $code = -1;
        exec(
            sprintf('%s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($root . '/bin/console'), $args),
            $output,
            $code,
        );

        return [$code, implode("\n", $output)];
    }

    public function testListShowsEveryCommand(): void
    {
        [$code, $output] = $this->runConsole('--list');

        self::assertSame(0, $code, $output);
        foreach (['worker', 'update', 'backup', 'doctor', 'create-account', 'set-password'] as $name) {
            self::assertStringContainsString($name, $output);
        }
    }

    public function testHelpExitsZeroAndDocumentsPassthrough(): void
    {
        [$code, $output] = $this->runConsole('--help');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('php bin/console <command>', $output);
    }

    public function testUnknownCommandIsRefused(): void
    {
        [$code, $output] = $this->runConsole('definitely-not-a-command');

        self::assertSame(2, $code);
        self::assertStringContainsString('Unknown command', $output);
    }

    public function testEveryListedCommandScriptExists(): void
    {
        [, $output] = $this->runConsole('--list');
        $root = dirname(__DIR__);

        foreach (explode("\n", trim($output)) as $name) {
            // Every listed command wraps the like-named bin/<name>.php script.
            self::assertFileExists($root . '/bin/' . $name . '.php', $name);
        }
    }
}
