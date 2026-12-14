<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Server\Accounts\Invitations;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Registration invitation administration: listing, issuing (plaintext
 * shown once, hash stored) and revoking invitation codes.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminInvitationsService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly ?Invitations $invitations,
        private readonly Closure $record,
    ) {
    }

    /**
     * @return array{invitations: list<array<string, mixed>>}
     */
    public function invitations(): array
    {
        return ['invitations' => $this->requireInvitations()->all()];
    }

    /**
     * Issues a registration invitation. The plaintext code is returned once
     * and never stored; only its hash persists.
     *
     * @return array<string, mixed>
     */
    public function createInvitation(string $adminId, int $maxUses, ?int $expiresInDays, ?string $note): array
    {
        try {
            $result = $this->requireInvitations()->create($adminId, $maxUses, $expiresInDays, $note);
        } catch (InvalidArgumentException $exception) {
            throw AdminException::invalid($exception->getMessage());
        }

        ($this->record)($adminId, 'invitation.create', 'account_invitation', (string) ($result['invitation']['id'] ?? ''), [
            'max_uses' => $maxUses,
            'expires_in_days' => $expiresInDays,
        ]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeInvitation(string $adminId, string $id): array
    {
        if (!$this->requireInvitations()->revoke($id)) {
            throw AdminException::invalid('This invitation does not exist or is already revoked.', [
                'id' => 'Unknown invitation.',
            ]);
        }

        ($this->record)($adminId, 'invitation.revoke', 'account_invitation', $id, []);

        return ['revoked' => true];
    }

    private function requireInvitations(): Invitations
    {
        if ($this->invitations === null) {
            throw new LogicException('Invitations are not wired into this runtime.');
        }

        return $this->invitations;
    }
}
