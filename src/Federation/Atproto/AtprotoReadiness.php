<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Server\Config\HostConfig;

use function is_readable;
use function parse_url;
use function preg_match;
use function rtrim;
use function str_starts_with;
use function strcasecmp;
use function strtolower;
use function trim;

/**
 * Explains whether the configured AT Protocol features can work.
 *
 * The settings screens and the admin report both need the same answer to
 * "is this configuration coherent?", so the checks live here instead of
 * being duplicated in controllers. Every problem has a stable code and a
 * severity; messages are safe to show to a member or an operator and never
 * include secrets.
 */
final class AtprotoReadiness
{
    private const HANDLE_DOMAIN_PATTERN = '/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/';

    public function __construct(
        private readonly HostConfig $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $instanceOrigin = rtrim(trim($this->config->instanceUrl), '/');
        $pdsUrl = rtrim(trim($this->config->atprotoPdsUrl), '/');
        $handleDomain = strtolower(trim($this->config->atprotoPdsHandleDomain));
        $plcUrl = rtrim(trim($this->config->atprotoPlcUrl), '/');
        $jetstreamUrl = trim($this->config->atprotoJetstreamUrl);

        $originIsHttps = strtolower((string) parse_url($instanceOrigin, PHP_URL_SCHEME)) === 'https';
        $pdsIsHttps = strtolower((string) parse_url($pdsUrl, PHP_URL_SCHEME)) === 'https';
        $plcIsHttps = strtolower((string) parse_url($plcUrl, PHP_URL_SCHEME)) === 'https';
        $originMatches = $instanceOrigin !== '' && $pdsUrl !== '' && strcasecmp($instanceOrigin, $pdsUrl) === 0;
        $handleDomainValid = preg_match(self::HANDLE_DOMAIN_PATTERN, $handleDomain) === 1;
        $secretAvailable = $this->config->secretKey !== null || is_readable($this->config->secretKeyFile);
        $jetstreamConfigured = $jetstreamUrl !== '';
        $jetstreamSecure = !$jetstreamConfigured || str_starts_with(strtolower($jetstreamUrl), 'wss://');

        $issues = [];
        $pdsEnabled = $this->config->atprotoPds;
        if ($pdsEnabled) {
            if (!$originIsHttps) {
                $issues[] = [
                    'code' => 'atproto_origin_insecure',
                    'severity' => 'error',
                    'message' => 'The instance origin is not HTTPS. The native PDS needs a public HTTPS origin.',
                ];
            }
            if (!$pdsIsHttps) {
                $issues[] = [
                    'code' => 'atproto_pds_url_insecure',
                    'severity' => 'error',
                    'message' => 'The public PDS URL is not HTTPS. AT Protocol clients cannot reach an insecure PDS.',
                ];
            }
            if ($originMatches === false) {
                $issues[] = [
                    'code' => 'atproto_pds_url_mismatch',
                    'severity' => 'error',
                    'message' => 'The public PDS URL does not match the instance origin. DID documents and handle discovery will point to a different host.',
                ];
            }
            if (!$handleDomainValid) {
                $issues[] = [
                    'code' => 'atproto_handle_domain_invalid',
                    'severity' => 'warning',
                    'message' => 'The handle domain is not a valid public DNS name. Members cannot verify handles under it.',
                ];
            }
            if (!$plcIsHttps) {
                $issues[] = [
                    'code' => 'atproto_plc_url_insecure',
                    'severity' => 'error',
                    'message' => 'The PLC directory URL is not HTTPS. DID operations are refused.',
                ];
            }
            if (!$secretAvailable) {
                $issues[] = [
                    'code' => 'atproto_secret_missing',
                    'severity' => 'error',
                    'message' => 'The instance secret is unavailable. The PDS cannot seal keys or sign operations.',
                ];
            }
            if (!$this->config->atprotoPublish) {
                $issues[] = [
                    'code' => 'atproto_publish_disabled',
                    'severity' => 'warning',
                    'message' => 'The native PDS is enabled, but AT Protocol publishing is off. Members cannot publish, mirror or connect accounts.',
                ];
            }
        }
        if ($jetstreamConfigured && !$jetstreamSecure) {
            $issues[] = [
                'code' => 'atproto_jetstream_insecure',
                'severity' => 'warning',
                'message' => 'The Jetstream relay URL does not use wss://. Use an encrypted relay.',
            ];
        }

        $pdsReady = !$pdsEnabled || ($originIsHttps && $pdsIsHttps && $originMatches && $handleDomainValid && $plcIsHttps && $secretAvailable);
        $hasErrorIssues = false;
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? '') === 'error') {
                $hasErrorIssues = true;
                break;
            }
        }

        return [
            // Configuration validation only: these checks read HostConfig
            // values and file readability. They never prove that the PDS,
            // PLC or Jetstream endpoints answer, or that a readable secret
            // file holds a usable key. Runtime state lives in the admin
            // status report's health state; member-facing screens must not
            // present 'ready' here as a live probe result.
            'scope' => 'configuration_validation',
            'runtime_checked' => false,
            'config_valid' => !$hasErrorIssues,
            'ready' => $pdsReady,
            'publish_enabled' => $this->config->atprotoPublish,
            'instance_origin' => $instanceOrigin,
            'origin_is_https' => $originIsHttps,
            'secret_key_available' => $secretAvailable,
            'pds' => [
                'enabled' => $pdsEnabled,
                'ready' => $pdsReady,
                'url' => $pdsUrl,
                'url_is_https' => $pdsIsHttps,
                'matches_instance_origin' => $originMatches,
                'handle_domain' => $handleDomain,
                'handle_domain_valid' => $handleDomainValid,
                'plc_url' => $plcUrl,
                'plc_url_is_https' => $plcIsHttps,
            ],
            'jetstream' => [
                'configured' => $jetstreamConfigured,
                'url' => $jetstreamUrl,
                'secure' => $jetstreamSecure,
            ],
            'issues' => $issues,
        ];
    }

    /**
     * The member-facing projection of {@see report()}.
     *
     * Ordinary signed-in users get the same issue codes and booleans, but
     * never the configured PLC/Jetstream URLs, the instance origin or
     * whether the instance secret file is available: those are operator
     * diagnostics, and a configured URL can carry credentials or tokens in
     * its userinfo/query that a member screen has no reason to receive.
     * The admin report and the CLI keep the full {@see report()}.
     *
     * @return array<string, mixed>
     */
    public function userReport(): array
    {
        $report = $this->report();
        $report['pds']['plc_url_configured'] = ($report['pds']['plc_url'] ?? '') !== '';
        unset(
            $report['instance_origin'],
            $report['secret_key_available'],
            $report['pds']['plc_url'],
            $report['jetstream']['url'],
        );

        return $report;
    }
}
