<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the vendored @alohasocial/ui package: the host builds against the
 * committed ui/shared-ui/dist, so a missing or half-synced copy breaks the
 * frontend build and silently ships stale components.
 */
final class SharedUiPackageTest extends TestCase
{
    private static function sharedUiDir(): string
    {
        return dirname(__DIR__) . '/ui/shared-ui';
    }

    public function testRevisionRecordsTheCoreCommitThePackageWasBuiltFrom(): void
    {
        $revision = trim((string) @file_get_contents(self::sharedUiDir() . '/REVISION'));

        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $revision);

        // The guard's actual point: the vendored package must be built from
        // the core commit composer.lock pins. (Previously this only checked
        // the format while REVISION and the lock had already drifted apart.)
        $lock = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/composer.lock'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $reference = null;
        foreach ($lock['packages'] as $package) {
            if (($package['name'] ?? null) === 'alohasocial/core') {
                $reference = $package['source']['reference'] ?? null;
                break;
            }
        }

        self::assertSame(
            $reference,
            $revision,
            'ui/shared-ui was not built from the composer.lock core commit; re-sync with ui/scripts/sync-shared-ui.sh.',
        );
    }

    public function testCommittedDistContainsThePackageEntryPoints(): void
    {
        $dist = self::sharedUiDir() . '/dist';

        self::assertFileExists($dist . '/index.js');
        self::assertFileExists($dist . '/index.css');
        self::assertFileExists($dist . '/index.d.ts');
        self::assertFileExists($dist . '/host-bridge.d.ts');
    }

    public function testPackageManifestNamesTheSharedPackage(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(self::sharedUiDir() . '/package.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame('@alohasocial/ui', $manifest['name']);
        self::assertSame('./dist/index.js', $manifest['main']);
        self::assertSame('./dist/index.css', $manifest['style']);
    }
}
