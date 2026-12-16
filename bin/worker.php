<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Server\Bootstrap\ApplicationFactory;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Support\RestoreHold;

/**
 * Pull one bounded AT Protocol page and project stored records into social tables.
 *
 * A relay outage must not stop the queue worker, so both steps are best
 * effort here; the core marks the checkpoint stale and the next tick retries.
 */
function syncAtproto(Runtime $runtime): bool
{
    if ($runtime->app->atprotoSync === null) {
        return true;
    }

    $ok = true;

    // Reconciliation is local work over records already stored in the
    // database, so it must continue while a relay pull is backed off or fails.
    if ($runtime->federation->atprotoBackoff === null || $runtime->federation->atprotoBackoff->ready()) {
        try {
            $runtime->app->atprotoSync->sync(100);
            $runtime->federation->atprotoBackoff?->recordSuccess();
            $runtime->administration->service->taskSuccess('atproto-sync');
        } catch (Throwable $exception) {
            $ok = false;
            $runtime->administration->service->taskFailure('atproto-sync', $exception->getMessage());
            $delay = $runtime->federation->atprotoBackoff?->recordFailure() ?? 0;
            fwrite(
                STDERR,
                'AT Protocol sync failed: ' . $exception->getMessage()
                . ($delay > 0 ? ' (retrying in ' . $delay . 's)' : '') . "\n",
            );
        }
    }

    if ($runtime->federation->atprotoReconciler !== null
        && ($runtime->federation->atprotoReconcileBackoff === null || $runtime->federation->atprotoReconcileBackoff->ready())
    ) {
        try {
            $runtime->federation->atprotoReconciler->run();
            $runtime->federation->atprotoReconcileBackoff?->recordSuccess();
            $runtime->administration->service->taskSuccess('atproto-reconcile');
        } catch (Throwable $exception) {
            $ok = false;
            $runtime->administration->service->taskFailure('atproto-reconcile', $exception->getMessage());
            $delay = $runtime->federation->atprotoReconcileBackoff?->recordFailure() ?? 0;
            fwrite(
                STDERR,
                'AT Protocol reconciliation failed: ' . $exception->getMessage()
                . ($delay > 0 ? ' (retrying in ' . $delay . 's)' : '') . "\n",
            );
        }
    }

    return $ok;
}

/**
 * Fill the public counters of followed federated posts.
 *
 * Feed cards read these numbers without a network call, so the worker has to
 * warm the cache. Failures are per post and never stop the queue.
 */
function refreshRemoteEngagement(Runtime $runtime, int $limit = 10): bool
{
    try {
        $runtime->federation->remoteEngagementRefresher->refresh($limit);
        $runtime->administration->service->taskSuccess('engagement');

        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('engagement', $exception->getMessage());
        fwrite(STDERR, 'Remote engagement refresh failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

/**
 * Warm display names and avatars for the actors of cached federated posts.
 *
 * One guarded actor request per author; the timeline reads the cache and
 * never waits for a peer. A failed actor backs off in the cache service.
 */
function refreshRemoteActorProfiles(Runtime $runtime, int $limit = 8): bool
{
    try {
        $runtime->federation->remoteActorProfiles->refreshStale($limit);
        $runtime->administration->service->taskSuccess('actor-profiles');

        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('actor-profiles', $exception->getMessage());
        fwrite(STDERR, 'Remote actor profile refresh failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

/**
 * Deliver queued transactional mail (password resets today).
 *
 * A failing transport leaves rows pending with bounded backoff; the next
 * tick retries. Cancelled rows are swept so the table stays small.
 */
function dispatchMailOutbox(Runtime $runtime): bool
{
    try {
        $runtime->accountsAuth->passwordReset->prune();
        $runtime->accountsAuth->emailVerification->prune();
        $runtime->accountsAuth->emailChange->prune();
        $runtime->mail->mailOutbox->prune();
        $result = $runtime->mail->mailOutbox->dispatch(10);
        $runtime->administration->service->taskSuccess('mail');
        if ($result['failed'] > 0) {
            fwrite(STDERR, 'Mail outbox marked ' . $result['failed'] . " message(s) failed.\n");

            return false;
        }

        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('mail', $exception->getMessage());
        fwrite(STDERR, 'Mail outbox dispatch failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

/**
 * Deliver queued Web Push notifications.
 *
 * The notification sink only enqueues; this step performs the bounded batch
 * of HTTPS posts so a slow push service never holds a request or the queue
 * worker. Failed rows back off in the table; gone endpoints are removed by
 * the sender itself.
 */
function dispatchPush(Runtime $runtime): bool
{
    try {
        $delivered = 0;
        $failed = 0;
        // Overall time budget for this tick: one delivery fans out to every
        // device endpoint of an account (each with its own timeout), so a
        // slow push service must not hold the whole tick hostage. Rows not
        // reached stay due and are retried next tick.
        $deadline = microtime(true) + 20.0;
        foreach ($runtime->mail->pushSubscriptions->dueDeliveries(10) as $delivery) {
            if (microtime(true) >= $deadline) {
                fwrite(STDERR, "Push delivery time budget reached; remaining deliveries deferred to the next tick.\n");
                break;
            }
            $outcome = $runtime->mail->pushSender->deliverForAccount(
                (string) $delivery['account_id'],
                (string) $delivery['payload'],
            );
            if ($outcome['failed'] > 0) {
                ++$failed;
                $runtime->mail->pushSubscriptions->retryDelivery(
                    (string) $delivery['id'],
                    (int) $delivery['attempts'],
                );
            } else {
                $runtime->mail->pushSubscriptions->completeDelivery((string) $delivery['id']);
                $delivered += $outcome['sent'] + $outcome['gone'];
            }
        }
        $runtime->administration->service->taskSuccess('push');
        if ($failed > 0) {
            fwrite(STDERR, 'Push delivery deferred ' . $failed . " notification(s) for retry.\n");
        }

        // Deferred push deliveries retry next tick by design; only a
        // tick-level failure counts against the exit code.
        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('push', $exception->getMessage());
        fwrite(STDERR, 'Push delivery failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

/**
 * Drain one bounded batch from the core job queue. A crashing handler must
 * not kill the worker loop: the job stays claimed and the core retry/dead
 * letter path owns it from here.
 */
/**
 * @return array{handled: int, ok: bool}
 */
function drainQueue(Runtime $runtime, int $limit): array
{
    try {
        $handled = $runtime->app->worker->runOnce($limit);
        $runtime->administration->service->taskSuccess('queue');

        return ['handled' => $handled, 'ok' => true];
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('queue', $exception->getMessage());
        fwrite(STDERR, 'Queue batch failed: ' . $exception->getMessage() . "\n");

        return ['handled' => 0, 'ok' => false];
    }
}

/**
 * Drain queued account-import jobs. Each job checkpoints after every
 * section, so a crash or a cancel request resumes rather than restarts.
 */
function runImportJobs(Runtime $runtime): bool
{
    try {
        $processed = $runtime->community->importJobs->runBatch(2);
        $runtime->administration->service->taskSuccess('imports');
        if ($processed > 0) {
            fwrite(STDOUT, 'Processed ' . $processed . " import job(s).\n");
        }

        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('imports', $exception->getMessage());
        fwrite(STDERR, 'Import job batch failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

/** Complete host cleanup after Core's durable account erasure reaches `erased`. */
function finalizeAccountErasures(Runtime $runtime): bool
{
    try {
        $result = $runtime->accountsAuth->accountErasureCleanup->finalizeCompleted();
        $runtime->administration->service->taskSuccess('erasure');
        if ($result['failed'] > 0) {
            fwrite(
                STDERR,
                'Account erasure cleanup will retry failed accounts on a later worker tick. ('
                . $result['failed'] . ")\n",
            );

            return false;
        }

        return true;
    } catch (Throwable $exception) {
        $runtime->administration->service->taskFailure('erasure', $exception->getMessage());
        fwrite(STDERR, 'Account erasure cleanup scan failed: ' . $exception->getMessage() . "\n");

        return false;
    }
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// $argv is unset when register_argc_argv=Off; do not depend on that ini.
$argv ??= [];

$once = in_array('--once', array_slice($argv, 1), true);

try {
    $hostConfig = HostConfig::load($root);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Worker cannot start: ' . $exception->getMessage() . "\n");
    exit(1);
}

// Single-instance lock: in --once (cron) mode overlapping invocations would
// duplicate every tick's work and race the file backoff; in loop mode this
// stops a second supervised copy from being started by accident. The handle
// intentionally stays open for the process lifetime.
$lockDirectory = $hostConfig->varDirectory;
if ($lockDirectory === '' || $lockDirectory[0] !== '/') {
    $lockDirectory = $root . '/' . $lockDirectory;
}
if (!is_dir($lockDirectory)) {
    @mkdir($lockDirectory, 0775, true);
}
$lockHandle = @fopen($lockDirectory . '/worker.lock', 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "Another worker instance is already running — this invocation is skipped.\n");
    exit(0);
}

try {
    $runtime = (new ApplicationFactory($hostConfig, $root))->boot();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Worker cannot start: ' . $exception->getMessage() . "\n");
    exit(1);
}

// A completed `bin/restore.php --apply` leaves var/restore.pending behind:
// the worker must not deliver outbound federation or mail on top of freshly
// restored state until an operator confirms with `bin/restore.php --confirm`.
// Reference capture is load-bearing: the loop below reassigns $runtime on
// env-file reload, and a by-value capture would keep checking the OLD
// config's var directory forever.
$restoreHold = function () use (&$runtime): bool {
    return RestoreHold::active($runtime->config);
};

if ($once) {
    if ($restoreHold()) {
        fwrite(STDOUT, "Restore hold active — worker tick skipped. Confirm with bin/restore.php --confirm.\n");
        exit(0);
    }
    try {
        $runtime->administration->service->heartbeat();
    } catch (Throwable $exception) {
        // A heartbeat write failure (typically the database being briefly
        // unavailable) must not kill the loop: stay alive and retry next
        // tick; the stale heartbeat is itself the dashboard signal.
        fwrite(STDERR, 'Worker heartbeat failed: ' . $exception->getMessage() . "\n");
    }
    // Cron/monitoring reads the exit code: every tick reports whether it
    // completed, so a failed tick is visible to the scheduler instead of
    // hiding behind the dashboard's taskFailure rows alone.
    $ok = true;
    $ok = finalizeAccountErasures($runtime) && $ok;
    $ok = dispatchMailOutbox($runtime) && $ok;
    $ok = dispatchPush($runtime) && $ok;
    $ok = runImportJobs($runtime) && $ok;
    // The job queue drains BEFORE the sequential remote refreshes: those
    // fetch up to 25+25 origin documents per tick and previously ran ahead
    // of federation delivery, delaying signed deliveries by minutes when
    // peers were slow.
    $drain = drainQueue($runtime, 10);
    $ok = $drain['ok'] && $ok;
    $ok = syncAtproto($runtime) && $ok;
    $ok = refreshRemoteEngagement($runtime, 25) && $ok;
    $ok = refreshRemoteActorProfiles($runtime, 25) && $ok;
    fwrite(STDOUT, 'handled=' . $drain['handled'] . "\n");
    exit($ok ? 0 : 1);
}

$stop = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void {
        $stop = true;
    });
    pcntl_signal(SIGINT, static function () use (&$stop): void {
        $stop = true;
    });
}

$lastEngagementRefresh = 0;
$lastActorProfileRefresh = 0;
$envFile = $runtime->config->envFile;
$envStamp = is_file($envFile) ? (int) filemtime($envFile) : 0;
while (!$stop) {
    // Web setup and deployments rewrite the env file atomically. Rebuild the
    // runtime at a batch boundary so a long-running worker uses the same
    // origin and mail settings as the next web request instead of waiting for
    // a manual service restart.
    clearstatcache(true, $envFile);
    $newStamp = is_file($envFile) ? (int) filemtime($envFile) : 0;
    if ($newStamp !== $envStamp) {
        try {
            $reloaded = HostConfig::load($root);
            $runtime = (new ApplicationFactory($reloaded, $root))->boot();
            $envFile = $runtime->config->envFile;
            $envStamp = is_file($envFile) ? (int) filemtime($envFile) : $newStamp;
            fwrite(STDERR, "Configuration reloaded from " . $envFile . ".\n");
        } catch (Throwable $exception) {
            // Keep the previous runtime. Retry only after the file changes
            // again, so a broken configuration does not flood the journal.
            $envStamp = $newStamp;
            fwrite(STDERR, 'Configuration reload failed; keeping the previous runtime: ' . $exception->getMessage() . "\n");
        }
    }

    if ($restoreHold()) {
        // No heartbeat is written while held, so monitoring reports the
        // worker as stale — that is the intended "paused" signal.
        sleep(5);
        continue;
    }

    // A non-empty batch is drained immediately; an empty one sleeps, so the
    // worker is not a busy loop. The queue drains before the AT Protocol
    // sync and the remote refreshes (sequential origin fetches) so signed
    // federation deliveries are never stuck behind cache warming.
    try {
        $runtime->administration->service->heartbeat();
    } catch (Throwable $exception) {
        // A heartbeat write failure (typically the database being briefly
        // unavailable) must not kill the loop: stay alive and retry next
        // tick; the stale heartbeat is itself the dashboard signal.
        fwrite(STDERR, 'Worker heartbeat failed: ' . $exception->getMessage() . "\n");
    }
    finalizeAccountErasures($runtime);
    dispatchMailOutbox($runtime);
    dispatchPush($runtime);
    runImportJobs($runtime);
    $handled = drainQueue($runtime, 10)['handled'];
    syncAtproto($runtime);

    // Origin requests are rate-limited per peer, so a small batch once a
    // minute is enough to keep visible cards current.
    if (time() - $lastEngagementRefresh >= 60) {
        refreshRemoteEngagement($runtime);
        $lastEngagementRefresh = time();
    }

    if (time() - $lastActorProfileRefresh >= 60) {
        refreshRemoteActorProfiles($runtime);
        $lastActorProfileRefresh = time();
    }

    if ($handled === 0) {
        usleep(500_000);
    }
}

fwrite(STDOUT, "Worker stopped.\n");
