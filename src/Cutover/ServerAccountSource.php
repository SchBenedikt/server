<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Cutover;

use AlohaSocial\Core\Migration\CutoverAccountSource;
use AlohaSocial\Server\Accounts\AccountRepository;

/**
 * The standalone host's {@see CutoverAccountSource}: account rows
 * projected from the host account table (enabled accounts only,
 * matching the directory semantics), with actor URLs following
 * the /@handle convention and signing key ids derived from them.
 * This is the same seam the Nextcloud bridge implements over NC
 * users; the core runner stays host-neutral.
 */
final class ServerAccountSource implements CutoverAccountSource
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly string $instanceUrl,
    ) {
    }

    public function accountRows(): array
    {
        $rows = [];
        foreach ($this->localUserIds() as $accountId) {
            $actorUrl = rtrim($this->instanceUrl, '/') . '/@' . rawurlencode($accountId);
            $rows[] = [
                'legacy_user_id' => $accountId,
                'local_user_id' => $accountId,
                'actor_url' => $actorUrl,
                'key_id' => $actorUrl . '#main-key',
            ];
        }

        return $rows;
    }

    public function localUserIds(): array
    {
        $ids = [];
        $offset = 0;
        while (true) {
            $page = $this->accounts->search('', 80, $offset);
            if ($page === []) {
                break;
            }
            foreach ($page as $accountId) {
                $ids[] = $accountId;
            }
            if (count($page) < 80) {
                break;
            }
            $offset += count($page);
        }

        return $ids;
    }
}
