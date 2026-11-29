<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\NotificationTypePolicy;

/**
 * Enforces the recipient's `notify_*` toggles on in-app notifications.
 *
 * The Settings section promises "which events create an entry in your
 * notifications", so a muted type must not record a row at all — which also
 * keeps it out of unread counts, the bell and Web Push. The mapping mirrors
 * {@see \AlohaSocial\Server\Push\NotificationPushSink}.
 */
final class NotificationTypePolicyAdapter implements NotificationTypePolicy
{
    public function __construct(
        private readonly Preferences $preferences,
    ) {
    }

    public function allows(string $recipientId, NotificationType $type): bool
    {
        $preferences = $this->preferences->forAccount($recipientId);

        return match ($type) {
            NotificationType::Favourite => (bool) ($preferences['notify_favourites'] ?? true),
            NotificationType::Follow => (bool) ($preferences['notify_follows'] ?? true),
            NotificationType::Mention => (bool) ($preferences['notify_mentions'] ?? true),
            NotificationType::Reblog => (bool) ($preferences['notify_boosts'] ?? true),
        };
    }
}
