<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;

use function parse_url;
use function rawurldecode;
use function str_contains;
use function str_starts_with;
use function strpos;
use function substr;

/**
 * Applies the instance moderation policy to AT Protocol identities.
 *
 * ActivityPub actors carry their host in a URL, so the core policy can
 * derive the domain itself. AT Protocol identities are DIDs: an exact
 * restriction targets the DID string, and `did:web` identities additionally
 * inherit a blocked host from the policy. Labelers are judged the same way
 * because a blocked labeler must not influence any projected label.
 */
final readonly class HostAtprotoModerationPolicy implements AtprotoModerationPolicy
{
    public function __construct(
        private ModerationPolicy $policy,
    ) {
    }

    public function allowsAuthor(string $did): bool
    {
        if (!$this->policy->allowsActor($did)) {
            return false;
        }

        $domain = self::didWebDomain($did);

        return $domain === null || $this->policy->allowsDomain($domain);
    }

    public function allowsLabel(AtprotoLabel $label): bool
    {
        return $this->allowsAuthor($label->labelerDid);
    }

    private static function didWebDomain(string $did): ?string
    {
        if (!str_starts_with($did, 'did:web:')) {
            return null;
        }

        $methodSpecific = substr($did, 8);
        if ($methodSpecific === '') {
            return null;
        }

        $colon = strpos($methodSpecific, ':');
        if ($colon !== false) {
            $methodSpecific = substr($methodSpecific, 0, $colon);
        }

        $host = rawurldecode($methodSpecific);
        if (str_contains($host, ':')) {
            $host = (string) parse_url('https://' . $host, PHP_URL_HOST);
        }

        return $host === '' ? null : $host;
    }
}
