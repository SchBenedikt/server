<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Db\PdoFactory;
use AlohaSocial\Server\Storage\StorageFactory;
use AlohaSocial\Server\Support\DatabaseBackup;
use AlohaSocial\Server\Support\InstanceManifest;
use AlohaSocial\Server\Support\InstanceRestore;
use AlohaSocial\Server\Support\RestoreHold;
use AlohaSocial\Server\Support\SecretKeyFile;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class InstanceRestoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/restore-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/staging/backup', 0o770, true);
        mkdir($this->directory . '/staging/blobs', 0o770, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testPreflightPassesForAnIntactExport(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');

        $storage = StorageFactory::create($server->config);
        $storage->blobStore->put('media/one.jpg', 'first-bytes');

        $backup = new DatabaseBackup($server->runtime->database, $server->config);
        $snapshot = $backup->create($server->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $server->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($server, $snapshot, $manifest['path']);

        $report = (new InstanceRestore($server->runtime->database, $server->config))
            ->preflight($this->directory . '/staging');

        self::assertTrue($report['ok'], json_encode($report['checks']));
        self::assertSame(['manifest', 'database', 'blobs', 'secret_key', 'origin', 'schema'], array_column($report['checks'], 'name'));
    }

    public function testPreflightDetectsATamperedBlob(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');

        $storage = StorageFactory::create($server->config);
        $storage->blobStore->put('media/one.jpg', 'first-bytes');

        $backup = new DatabaseBackup($server->runtime->database, $server->config);
        $snapshot = $backup->create($server->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $server->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($server, $snapshot, $manifest['path']);
        file_put_contents($this->directory . '/staging/blobs/media/one.jpg', 'tampered!');

        $report = (new InstanceRestore($server->runtime->database, $server->config))
            ->preflight($this->directory . '/staging');

        self::assertFalse($report['ok']);
        $blobs = array_values(array_filter($report['checks'], static fn ($c) => $c['name'] === 'blobs'))[0];
        self::assertFalse($blobs['ok']);
    }

    public function testPreflightRejectsADifferentSecretKey(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');

        $storage = StorageFactory::create($server->config);
        $backup = new DatabaseBackup($server->runtime->database, $server->config);
        $snapshot = $backup->create($server->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $server->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($server, $snapshot, $manifest['path']);

        // Rewrite the staged manifest with a foreign key fingerprint.
        $staged = glob($this->directory . '/staging/backup/*.manifest.json');
        $data = json_decode((string) file_get_contents($staged[0]), true);
        $data['secret_key_fingerprint'] = hash('sha256', 'a-different-key');
        file_put_contents($staged[0], json_encode($data));

        $report = (new InstanceRestore($server->runtime->database, $server->config))
            ->preflight($this->directory . '/staging');

        self::assertFalse($report['ok']);
        $key = array_values(array_filter($report['checks'], static fn ($c) => $c['name'] === 'secret_key'))[0];
        self::assertFalse($key['ok']);
    }

    public function testPreflightRejectsAForeignOrigin(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');

        $storage = StorageFactory::create($server->config);
        $backup = new DatabaseBackup($server->runtime->database, $server->config);
        $snapshot = $backup->create($server->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $server->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($server, $snapshot, $manifest['path']);

        $staged = glob($this->directory . '/staging/backup/*.manifest.json');
        $data = json_decode((string) file_get_contents($staged[0]), true);
        $data['instance_url'] = 'https://other.example';
        file_put_contents($staged[0], json_encode($data));

        $report = (new InstanceRestore($server->runtime->database, $server->config))
            ->preflight($this->directory . '/staging');

        self::assertFalse($report['ok']);
        $origin = array_values(array_filter($report['checks'], static fn ($c) => $c['name'] === 'origin'))[0];
        self::assertFalse($origin['ok']);
    }

    public function testPreflightPredictsTheLegacyExportSecretKeyRefusal(): void
    {
        $source = new TestServer();
        $source->createAccount('alice');
        $storage = StorageFactory::create($source->config);
        $backup = new DatabaseBackup($source->runtime->database, $source->config);
        $snapshot = $backup->create($source->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $source->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);
        $this->stage($source, $snapshot, $manifest['path']);

        // Legacy export: no fingerprint recorded, and no staged key.
        $staged = glob($this->directory . '/staging/backup/*.manifest.json');
        $data = json_decode((string) file_get_contents($staged[0]), true);
        unset($data['secret_key_fingerprint']);
        file_put_contents($staged[0], json_encode($data));

        $target = new TestServer([
            'secret_key_file' => $this->directory . '/absent/secret.key',
            'secret_key' => null,
        ]);
        // Boot materializes a key file; remove it to model the keyless
        // fresh-install target the preflight branch is about.
        @unlink($target->config->secretKeyFile);

        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->preflight($this->directory . '/staging');
        self::assertFalse($report['ok']);
        $key = array_values(array_filter($report['checks'], static fn ($c) => $c['name'] === 'secret_key'))[0];
        self::assertFalse($key['ok']);

        // Staging the exported key flips the same check back to the
        // legacy "cannot be proven" pass.
        file_put_contents(
            $this->directory . '/staging/secret.key',
            base64_encode(random_bytes(32)) . "\n",
        );
        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->preflight($this->directory . '/staging');
        $key = array_values(array_filter($report['checks'], static fn ($c) => $c['name'] === 'secret_key'))[0];
        self::assertTrue($key['ok']);
        self::assertStringContainsString('cannot be proven', $key['detail']);
    }

    public function testPreflightFailsWithoutAManifest(): void
    {
        $server = new TestServer();

        $report = (new InstanceRestore($server->runtime->database, $server->config))
            ->preflight($this->directory . '/staging');

        self::assertFalse($report['ok']);
        self::assertSame('manifest', $report['checks'][0]['name']);
    }

    public function testApplyRestoresIntoAnEmptyTarget(): void
    {
        $source = new TestServer();
        $source->createAccount('alice');

        $storage = StorageFactory::create($source->config);
        $storage->blobStore->put('media/one.jpg', 'first-bytes');

        $backup = new DatabaseBackup($source->runtime->database, $source->config);
        $snapshot = $backup->create($source->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $source->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($source, $snapshot, $manifest['path']);
        copy($source->config->secretKeyFile, $this->directory . '/staging/secret.key');

        $target = new TestServer();
        // A fresh target has no identity material yet; remove the key the
        // boot may already have created so apply installs the exported one.
        if (is_file($target->config->secretKeyFile)) {
            unlink($target->config->secretKeyFile);
        }

        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->apply($this->directory . '/staging');

        self::assertTrue($report['ok'], json_encode($report['steps'] ?? $report['checks']));
        self::assertContains('worker_hold', array_column($report['steps'], 'name'));
        self::assertTrue(RestoreHold::active($target->config));

        // Verify through a fresh connection: the target's runtime connection
        // still points at the replaced SQLite inode.
        $restored = PdoFactory::connect($target->config);
        self::assertSame(1, (int) $restored->fetchValue('SELECT COUNT(*) FROM account'));
        self::assertSame('alice', $restored->fetchValue('SELECT handle FROM account'));

        $blob = rtrim($target->config->blobDirectory, '/') . '/media/one.jpg';
        self::assertFileExists($blob);
        self::assertSame('first-bytes', file_get_contents($blob));

        self::assertSame(
            SecretKeyFile::fingerprint($source->config),
            SecretKeyFile::fingerprint($target->config),
        );

        $restore = new InstanceRestore($restored, $target->config);
        self::assertTrue($restore->confirm());
        self::assertFalse(RestoreHold::active($target->config));
    }

    public function testAPartiallyFailedApplyKeepsTheHoldAndCanResume(): void
    {
        $source = new TestServer();
        $source->createAccount('alice');

        $storage = StorageFactory::create($source->config);
        $storage->blobStore->put('media/one.jpg', 'first-bytes');

        $backup = new DatabaseBackup($source->runtime->database, $source->config);
        $snapshot = $backup->create($source->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $source->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($source, $snapshot, $manifest['path']);
        copy($source->config->secretKeyFile, $this->directory . '/staging/secret.key');

        $target = new TestServer();
        if (is_file($target->config->secretKeyFile)) {
            unlink($target->config->secretKeyFile);
        }
        $blobRoot = rtrim($target->config->blobDirectory, '/');
        chmod($blobRoot, 0o555);

        try {
            $report = (new InstanceRestore($target->runtime->database, $target->config))
                ->apply($this->directory . '/staging');

            // The blob step failed, but the database was already replaced:
            // the worker hold engaged before the first mutation must keep
            // the instance paused instead of serving unconfirmed state.
            self::assertFalse($report['ok']);
            self::assertTrue(RestoreHold::active($target->config));
            $restored = PdoFactory::connect($target->config);
            self::assertSame('alice', $restored->fetchValue('SELECT handle FROM account'));
        } finally {
            chmod($blobRoot, 0o775);
        }

        // Retry now resumes the same held restore instead of refusing the
        // (already restored) target as populated.
        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->apply($this->directory . '/staging');

        self::assertTrue($report['ok'], json_encode($report['steps'] ?? $report['checks']));
        self::assertFileExists($blobRoot . '/media/one.jpg');
        self::assertTrue(RestoreHold::active($target->config));
    }

    public function testApplyRefusesAPopulatedTarget(): void
    {
        $source = new TestServer();
        $source->createAccount('alice');

        $storage = StorageFactory::create($source->config);
        $backup = new DatabaseBackup($source->runtime->database, $source->config);
        $snapshot = $backup->create($source->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $source->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($source, $snapshot, $manifest['path']);
        copy($source->config->secretKeyFile, $this->directory . '/staging/secret.key');

        $target = new TestServer();
        $target->createAccount('bob');
        // Same identity material, so preflight passes and the populated
        // target is refused by the empty-target guard specifically.
        copy($source->config->secretKeyFile, $target->config->secretKeyFile);

        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->apply($this->directory . '/staging');

        self::assertFalse($report['ok']);
        $empty = array_values(array_filter($report['steps'], static fn ($s) => $s['name'] === 'empty_target'))[0];
        self::assertFalse($empty['ok']);
        self::assertFalse(RestoreHold::active($target->config));
        self::assertSame(1, (int) $target->runtime->database->fetchValue('SELECT COUNT(*) FROM account'));
    }

    public function testApplyRefusesWhenPreflightFails(): void
    {
        $source = new TestServer();
        $source->createAccount('alice');

        $storage = StorageFactory::create($source->config);
        $backup = new DatabaseBackup($source->runtime->database, $source->config);
        $snapshot = $backup->create($source->config->varDirectory . '/backups');
        $manifest = new InstanceManifest($backup, $source->config, $storage->blobStore)
            ->create($snapshot['path'], $snapshot['metadata_path']);

        $this->stage($source, $snapshot, $manifest['path']);

        $target = new TestServer();

        $report = (new InstanceRestore($target->runtime->database, $target->config))
            ->apply($this->directory . '/staging');

        // No staged secret.key and no key on the fresh target: identity
        // material cannot be proven, so apply must refuse before writing.
        self::assertFalse($report['ok']);
        self::assertSame([], $report['steps']);
        self::assertFalse(RestoreHold::active($target->config));
    }

    /**
     * Copies the export layout (backup/…, blobs/…) into the staging dir.
     */
    public function testEngageFailsLoudlyWhenTheHoldCannotBeWritten(): void
    {
        $server = new TestServer();
        $varDirectory = $server->config->varDirectory;
        chmod($varDirectory, 0o555);

        try {
            RestoreHold::engage($server->config, 'alohasocial-test.manifest.json');
            self::fail('An unwritable hold file must fail loudly, not silently proceed unpaused.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Cannot engage the restore hold', $exception->getMessage());
        } finally {
            chmod($varDirectory, 0o775);
        }
        self::assertFalse(RestoreHold::active($server->config));
    }

    public function testReleaseFailsLoudlyWhenTheHoldCannotBeRemoved(): void
    {
        $server = new TestServer();
        $varDirectory = $server->config->varDirectory;
        RestoreHold::engage($server->config, 'alohasocial-test.manifest.json');
        self::assertTrue(RestoreHold::active($server->config));

        chmod($varDirectory, 0o555);
        try {
            RestoreHold::release($server->config);
            self::fail('A hold that cannot be removed must fail loudly — reporting "no hold active" would leave the worker paused while the operator believes it resumed.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Cannot release the restore hold', $exception->getMessage());
        } finally {
            chmod($varDirectory, 0o775);
        }

        self::assertTrue(RestoreHold::active($server->config), 'the hold is still engaged after the failed release');
        self::assertTrue(RestoreHold::release($server->config));
        self::assertFalse(RestoreHold::release($server->config), 'releasing with no hold engaged stays a false, not an exception');
    }

    private function stage(TestServer $server, array $snapshot, string $manifestPath): void
    {
        $backupDir = $this->directory . '/staging/backup';

        foreach ([$snapshot['path'], $snapshot['metadata_path'], $manifestPath] as $file) {
            copy($file, $backupDir . '/' . basename($file));
        }

        $storage = StorageFactory::create($server->config);
        foreach ($storage->blobStore->list() as $blobPath) {
            $source = rtrim($server->config->blobDirectory, '/') . '/' . $blobPath;
            $target = $this->directory . '/staging/blobs/' . $blobPath;
            @mkdir(dirname($target), 0o770, true);
            copy($source, $target);
        }
    }
}
