<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Support\CoreVersion;
use AlohaSocial\Server\Support\EnvFile;
use Closure;

/**
 * Operator-facing runtime settings: the effective configuration view and
 * validated writes to the persistent env file.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminSettingsService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly HostConfig $config,
        private readonly Closure $record,
    ) {
    }

    /**
     * The operator-facing settings that can be changed at runtime. Changes are
     * written to the persistent env file and take effect on the next request
     * (some deployment settings need a container restart).
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return [
            'core' => [
                'installed' => CoreVersion::current(),
                'reference' => CoreVersion::details()['reference'],
                'channel' => $this->config->coreChannel,
                'version' => $this->config->coreVersion,
                'env_file' => $this->config->envFile,
                'apply_command' => 'php bin/core-version.php',
            ],
            'registrations' => [
                'enabled' => $this->config->registrations,
                'approval' => $this->config->registrationApproval,
            ],
            'atproto' => [
                'publish' => $this->config->atprotoPublish,
                'pds_enabled' => $this->config->atprotoPds,
                'pds_url' => $this->config->atprotoPdsUrl,
                'handle_domain' => $this->config->atprotoPdsHandleDomain,
                'plc_url' => $this->config->atprotoPlcUrl,
            ],
            'instance' => [
                'name' => $this->config->instanceName,
                'description' => $this->config->instanceDescription,
                'contact_email' => $this->config->contactEmail,
            ],
            'moderation' => [
                'publish_domain_blocks' => $this->config->publishDomainBlocks,
            ],
            'jetstream' => $this->config->atprotoJetstreamUrl,
            'restart_required' => false,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function updateSettings(string $adminId, array $input): array
    {
        $bool = static function (mixed $value, bool $default): bool {
            if ($value === null) {
                return $default;
            }

            return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
        };

        $channel = HostConfig::normalizeCoreChannel((string) ($input['core_channel'] ?? $this->config->coreChannel));
        $version = trim((string) ($input['core_version'] ?? $this->config->coreVersion));
        if ($channel === 'release' && $version !== ''
            && preg_match('/^v?\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version) !== 1
        ) {
            throw AdminException::invalid('Use a tagged Core version such as 0.7.0.', [
                'core_version' => 'Expected a release tag like 0.7.0.',
            ]);
        }

        $publish = $bool($input['atproto_publish'] ?? null, $this->config->atprotoPublish);
        $pdsEnabled = $bool($input['atproto_pds'] ?? null, $this->config->atprotoPds);
        $pdsUrl = rtrim(trim((string) ($input['atproto_pds_url'] ?? $this->config->atprotoPdsUrl)), '/');
        $handleDomain = HostConfig::normalizeHandleDomain((string) ($input['atproto_pds_handle_domain'] ?? $this->config->atprotoPdsHandleDomain));
        $plcUrl = rtrim(trim((string) ($input['atproto_plc_url'] ?? $this->config->atprotoPlcUrl)), '/');

        // The env format is line based: a pasted line break would otherwise
        // corrupt the file when the form is saved.
        $instanceName = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['instance_name'] ?? $this->config->instanceName)));
        if ($instanceName === '' || mb_strlen($instanceName) > 80) {
            throw AdminException::invalid('The instance name needs 1 to 80 characters.', [
                'instance_name' => 'Use a short public name.',
            ]);
        }

        $instanceDescription = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['instance_description'] ?? $this->config->instanceDescription)));
        if (mb_strlen($instanceDescription) > 500) {
            throw AdminException::invalid('The description is too long.', [
                'instance_description' => 'At most 500 characters.',
            ]);
        }

        $contactEmail = trim((string) ($input['contact_email'] ?? $this->config->contactEmail));
        if ($contactEmail !== '' && preg_match('/^[^@\s]+@[^@\s]+$/', $contactEmail) !== 1) {
            throw AdminException::invalid('The contact address is not an email address.', [
                'contact_email' => 'Use an address such as admin@example.org.',
            ]);
        }

        $jetstream = trim((string) ($input['atproto_jetstream'] ?? $this->config->atprotoJetstreamUrl));
        if ($jetstream !== '' && preg_match('#^wss?://[^/]+#i', $jetstream) !== 1) {
            throw AdminException::invalid('The Jetstream relay must be a ws(s) URL.', [
                'atproto_jetstream' => 'Use wss://jetstream2.us-east.bsky.network or leave it empty.',
            ]);
        }

        if ($pdsUrl === '' || preg_match('#^https?://[^/]+#', $pdsUrl) !== 1) {
            throw AdminException::invalid('The PDS URL must be an absolute http(s) URL.', [
                'atproto_pds_url' => 'Use an origin such as https://social.example.',
            ]);
        }
        if ($pdsEnabled && $handleDomain === '') {
            throw AdminException::invalid('A handle domain is required for the native PDS.', [
                'atproto_pds_handle_domain' => 'Use the domain under which member handles are issued.',
            ]);
        }
        if ($pdsEnabled && parse_url($pdsUrl, PHP_URL_SCHEME) !== 'https') {
            throw AdminException::invalid('The native PDS needs a public HTTPS URL.', [
                'atproto_pds_url' => 'Use an https origin such as https://social.example.',
            ]);
        }
        if ($pdsEnabled && parse_url($plcUrl, PHP_URL_SCHEME) !== 'https') {
            throw AdminException::invalid('The PLC directory must use HTTPS.', [
                'atproto_plc_url' => 'Use https://plc.directory unless you run a private directory.',
            ]);
        }
        if (preg_match('#^https?://[^/]+#', $plcUrl) !== 1) {
            throw AdminException::invalid('The PLC directory URL must be an absolute http(s) URL.', [
                'atproto_plc_url' => 'Use https://plc.directory unless you run a private directory.',
            ]);
        }

        EnvFile::set($this->config->envFile, [
            'ALOHASOCIAL_REGISTRATIONS' => $bool($input['registrations'] ?? null, $this->config->registrations) ? 'true' : 'false',
            'ALOHASOCIAL_REGISTRATION_APPROVAL' => $bool($input['registration_approval'] ?? null, $this->config->registrationApproval) ? 'true' : 'false',
            'ALOHASOCIAL_CORE_CHANNEL' => $channel,
            'ALOHASOCIAL_CORE_VERSION' => $version,
            'ALOHASOCIAL_ATPROTO_PUBLISH' => $publish ? 'true' : 'false',
            'ALOHASOCIAL_ATPROTO_PDS' => $pdsEnabled ? 'true' : 'false',
            'ALOHASOCIAL_ATPROTO_PDS_URL' => $pdsUrl,
            'ALOHASOCIAL_ATPROTO_PDS_HANDLE_DOMAIN' => $handleDomain,
            'ALOHASOCIAL_ATPROTO_PLC_URL' => $plcUrl,
            'ALOHASOCIAL_INSTANCE_NAME' => $instanceName,
            'ALOHASOCIAL_INSTANCE_DESCRIPTION' => $instanceDescription,
            'ALOHASOCIAL_CONTACT_EMAIL' => $contactEmail,
            'ALOHASOCIAL_ATPROTO_JETSTREAM' => $jetstream,
            'ALOHASOCIAL_PUBLISH_DOMAIN_BLOCKS' => $bool($input['publish_domain_blocks'] ?? null, $this->config->publishDomainBlocks) ? 'true' : 'false',
        ]);

        $registrations = $bool($input['registrations'] ?? null, $this->config->registrations);
        $approval = $bool($input['registration_approval'] ?? null, $this->config->registrationApproval);

        ($this->record)($adminId, 'settings.update', 'instance', null, [
            'core_channel' => $channel,
            'core_version' => $version,
            'registrations' => $registrations,
            'atproto_publish' => $publish,
            'atproto_pds' => $pdsEnabled,
        ]);

        $settings = $this->settings();
        $settings['core']['channel'] = $channel;
        $settings['core']['version'] = $version;
        $settings['registrations']['enabled'] = $registrations;
        $settings['registrations']['approval'] = $approval;
        $settings['atproto']['publish'] = $publish;
        $settings['atproto']['pds_enabled'] = $pdsEnabled;
        $settings['atproto']['pds_url'] = $pdsUrl;
        $settings['atproto']['handle_domain'] = $handleDomain;
        $settings['atproto']['plc_url'] = $plcUrl;
        $settings['instance']['name'] = $instanceName;
        $settings['instance']['description'] = $instanceDescription;
        $settings['instance']['contact_email'] = $contactEmail;
        $settings['moderation']['publish_domain_blocks'] = $bool(
            $input['publish_domain_blocks'] ?? null,
            $this->config->publishDomainBlocks,
        );
        $settings['jetstream'] = $jetstream;
        $settings['restart_required'] = true;

        return $settings;
    }
}
