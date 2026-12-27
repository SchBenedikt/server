<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var callable $escape
 * @var string $csrf
 * @var string $token
 * @var bool $tokenValid
 * @var string|null $tokenExpiresAt
 * @var string $effectiveUrl
 * @var string $envFile
 * @var list<string> $environmentWarnings
 * @var list<array{id: string, group: string, status: string, summary: string, detail: ?string, remediation: ?string}> $checks
 * @var string|null $error
 * @var array<string, string> $errors
 * @var array<string, string> $values
 */

?>
<section class="card setup-page">
    <h1>Set up your instance</h1>
    <p class="muted">
        Choose the public address before the first account exists. Actor IDs,
        WebFinger handles and federation links are derived from it, so this is
        the moment to use the final domain.
    </p>
    <p class="muted">
        Effective origin: <code><?= $escape($effectiveUrl) ?></code> from
        <code><?= $escape($envFile) ?></code>.
    </p>

    <?php foreach ($environmentWarnings as $warning): ?>
        <p class="error" role="status"><?= $escape($warning) ?></p>
    <?php endforeach; ?>

    <?php if ($error !== null): ?>
        <p class="error" role="alert"><?= $escape($error) ?></p>
    <?php endif; ?>

    <?php if (!$tokenValid): ?>
        <h2>Setup is locked</h2>
        <p>
            This page needs the one-time token printed by the setup command.
            Run <code>php bin/setup-token.php</code> on the server and open the
            URL it prints. The token is also stored in
            <code>var/setup.token</code>.
        </p>
        <p class="muted">
            No token is accepted after the first administrator exists. The
            destructive <code>bin/reset.php</code> is only for deliberately
            wiping an installation.
        </p>
    <?php else: ?>
        <?php if ($tokenExpiresAt !== null): ?>
            <p class="muted">
                This setup link expires at
                <time datetime="<?= $escape($tokenExpiresAt) ?>"><?= $escape($tokenExpiresAt) ?></time>
                UTC. Run <code>php bin/setup-token.php</code> again if it has
                expired.
            </p>
        <?php endif; ?>

        <?php
        $attention = array_values(array_filter(
            $checks,
            static fn (array $check): bool => $check['status'] === 'fail' || $check['status'] === 'warn',
        ));
        ?>
        <h2>Readiness</h2>
        <?php if ($attention === []): ?>
            <p class="notice">All local checks pass. External federation checks run from the admin area after the instance is reachable.</p>
        <?php else: ?>
            <p class="muted">
                These checks run locally and do not contact other servers. Fix failures before creating the instance.
            </p>
            <?php foreach ($attention as $check): ?>
                <?php if ($check['status'] === 'fail'): ?>
                    <p class="error" role="alert">
                        <strong><?= $escape($check['summary']) ?></strong>
                        <?php if ($check['detail'] !== null): ?> — <?= $escape($check['detail']) ?><?php endif; ?>
                        <?php if ($check['remediation'] !== null): ?><br><?= $escape($check['remediation']) ?><?php endif; ?>
                    </p>
                <?php else: ?>
                    <p class="muted">
                        <?= $escape($check['summary']) ?>
                        <?php if ($check['detail'] !== null): ?> — <?= $escape($check['detail']) ?><?php endif; ?>
                        <?php if ($check['remediation'] !== null): ?><br><?= $escape($check['remediation']) ?><?php endif; ?>
                    </p>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>

        <form method="post" action="/setup">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="token" value="<?= $escape($token) ?>">

            <h2><span class="setup-step" aria-hidden="true">1</span> Public identity</h2>
            <label for="setup-url">Public URL</label>
            <input
                id="setup-url"
                name="url"
                type="url"
                required
                maxlength="255"
                placeholder="https://social.example"
                value="<?= $escape($values['url']) ?>"
                autocomplete="url"
            >
            <p class="muted">Use the final HTTPS origin. A path is not supported.</p>
            <?php if (isset($errors['url'])): ?>
                <p class="error" role="alert"><?= $escape($errors['url']) ?></p>
            <?php endif; ?>

            <label for="setup-name">Instance name</label>
            <input
                id="setup-name"
                name="name"
                type="text"
                required
                maxlength="80"
                value="<?= $escape($values['name']) ?>"
                autocomplete="organization"
            >
            <?php if (isset($errors['name'])): ?>
                <p class="error" role="alert"><?= $escape($errors['name']) ?></p>
            <?php endif; ?>

            <label for="setup-description">Short description</label>
            <input
                id="setup-description"
                name="description"
                type="text"
                maxlength="500"
                value="<?= $escape($values['description']) ?>"
            >
            <?php if (isset($errors['description'])): ?>
                <p class="error" role="alert"><?= $escape($errors['description']) ?></p>
            <?php endif; ?>

            <label for="setup-contact">Contact email</label>
            <input
                id="setup-contact"
                name="contact"
                type="email"
                maxlength="254"
                value="<?= $escape($values['contact']) ?>"
                autocomplete="email"
            >
            <p class="muted">Shown to other servers and used for federation questions.</p>
            <?php if (isset($errors['contact'])): ?>
                <p class="error" role="alert"><?= $escape($errors['contact']) ?></p>
            <?php endif; ?>

            <h2><span class="setup-step" aria-hidden="true">2</span> Email delivery (optional)</h2>
            <p class="muted">
                Verification and notification emails are written to the log until you
                configure SMTP. You can also do this later in the configuration file.
            </p>
            <label for="setup-mail-transport">Transport</label>
            <select id="setup-mail-transport" name="mail_transport">
                <option value="log" <?= ($values['mail_transport'] ?? 'log') === 'log' ? 'selected' : '' ?>>Write to the log (default)</option>
                <option value="smtp" <?= ($values['mail_transport'] ?? '') === 'smtp' ? 'selected' : '' ?>>SMTP server</option>
            </select>
            <?php if (isset($errors['mail_transport'])): ?>
                <p class="error" role="alert"><?= $escape($errors['mail_transport']) ?></p>
            <?php endif; ?>

            <label for="setup-smtp-host">SMTP server</label>
            <input
                id="setup-smtp-host"
                name="smtp_host"
                type="text"
                maxlength="255"
                placeholder="smtp.example.org"
                value="<?= $escape($values['smtp_host'] ?? '') ?>"
                autocomplete="off"
            >
            <?php if (isset($errors['smtp_host'])): ?>
                <p class="error" role="alert"><?= $escape($errors['smtp_host']) ?></p>
            <?php endif; ?>

            <label for="setup-smtp-port">Port</label>
            <input
                id="setup-smtp-port"
                name="smtp_port"
                type="text"
                inputmode="numeric"
                maxlength="5"
                placeholder="587"
                value="<?= $escape($values['smtp_port'] ?? '') ?>"
                autocomplete="off"
            >
            <?php if (isset($errors['smtp_port'])): ?>
                <p class="error" role="alert"><?= $escape($errors['smtp_port']) ?></p>
            <?php endif; ?>

            <label for="setup-smtp-encryption">Encryption</label>
            <select id="setup-smtp-encryption" name="smtp_encryption">
                <option value="starttls" <?= ($values['smtp_encryption'] ?? 'starttls') === 'starttls' ? 'selected' : '' ?>>STARTTLS (recommended)</option>
                <option value="tls" <?= ($values['smtp_encryption'] ?? '') === 'tls' ? 'selected' : '' ?>>Implicit TLS</option>
                <option value="none" <?= ($values['smtp_encryption'] ?? '') === 'none' ? 'selected' : '' ?>>None</option>
            </select>
            <?php if (isset($errors['smtp_encryption'])): ?>
                <p class="error" role="alert"><?= $escape($errors['smtp_encryption']) ?></p>
            <?php endif; ?>

            <label for="setup-smtp-user">SMTP username</label>
            <input
                id="setup-smtp-user"
                name="smtp_user"
                type="text"
                maxlength="255"
                value="<?= $escape($values['smtp_user'] ?? '') ?>"
                autocomplete="off"
            >
            <?php if (isset($errors['smtp_user'])): ?>
                <p class="error" role="alert"><?= $escape($errors['smtp_user']) ?></p>
            <?php endif; ?>

            <label for="setup-smtp-password">SMTP password</label>
            <input
                id="setup-smtp-password"
                name="smtp_password"
                type="password"
                maxlength="500"
                autocomplete="new-password"
            >
            <p class="muted">Leave empty when the server needs no password. Never shown again.</p>

            <label for="setup-mail-from">Sender address</label>
            <input
                id="setup-mail-from"
                name="mail_from"
                type="email"
                maxlength="254"
                placeholder="no-reply@<?= $escape((string) (parse_url($effectiveUrl, PHP_URL_HOST) ?: 'localhost')) ?>"
                value="<?= $escape($values['mail_from'] ?? '') ?>"
                autocomplete="off"
            >
            <p class="muted">Defaults to no-reply@ this instance's domain.</p>
            <?php if (isset($errors['mail_from'])): ?>
                <p class="error" role="alert"><?= $escape($errors['mail_from']) ?></p>
            <?php endif; ?>

            <h2><span class="setup-step" aria-hidden="true">3</span> Bluesky &amp; AT Protocol (optional)</h2>
            <p class="muted">
                Members can connect an existing Bluesky account at any time in
                Settings — no decision is needed now, and linking works without
                a PDS. Turn on the built-in PDS only if this instance should
                also issue its own AT Protocol identities (DIDs and handles).
            </p>

            <div class="setup-group">
                <label class="setup-toggle" for="setup-atproto-pds">
                    <input
                        id="setup-atproto-pds"
                        name="atproto_pds"
                        type="checkbox"
                        value="1"
                        <?= ($values['atproto_pds'] ?? '') !== '' ? 'checked' : '' ?>
                    >
                    <span>
                        <strong>Host the native AT Protocol PDS on this instance</strong>
                        <small>
                            Issues member handles under your domain and stores
                            their repositories here. Needs a public HTTPS origin,
                            DNS control for the handle domain and a matching TLS
                            certificate. Identities cannot move to another host
                            without exporting their rotation key first.
                        </small>
                    </span>
                </label>
                <?php if (isset($errors['atproto_pds'])): ?>
                    <p class="error" role="alert"><?= $escape($errors['atproto_pds']) ?></p>
                <?php endif; ?>

                <div class="setup-subfields">
                    <label for="setup-atproto-handle-domain">Handle domain</label>
                    <input
                        id="setup-atproto-handle-domain"
                        name="atproto_pds_handle_domain"
                        type="text"
                        maxlength="253"
                        placeholder="<?= $escape((string) (parse_url($values['url'], PHP_URL_HOST) ?: 'localhost')) ?>"
                        value="<?= $escape($values['atproto_pds_handle_domain']) ?>"
                        autocomplete="off"
                    >
                    <p class="muted">
                        Defaults to the instance domain; member handles look like
                        <code>name.handle-domain</code>. Point a wildcard DNS
                        record for the handle domain at this instance and publish a
                        <code>_atproto.&lt;handle&gt;</code> TXT record with the DID
                        (or serve <code>/.well-known/atproto-did</code>) so Bluesky
                        can verify each handle.
                    </p>
                    <?php if (isset($errors['atproto_pds_handle_domain'])): ?>
                        <p class="error" role="alert"><?= $escape($errors['atproto_pds_handle_domain']) ?></p>
                    <?php endif; ?>

                    <label for="setup-atproto-plc">PLC directory</label>
                    <input
                        id="setup-atproto-plc"
                        name="atproto_plc_url"
                        type="url"
                        maxlength="255"
                        placeholder="https://plc.directory"
                        value="<?= $escape($values['atproto_plc_url']) ?>"
                        autocomplete="off"
                    >
                    <p class="muted">Leave empty to use the public PLC directory. Keep the default unless you run a private directory; a private directory breaks discovery for other hosts.</p>
                    <?php if (isset($errors['atproto_plc_url'])): ?>
                        <p class="error" role="alert"><?= $escape($errors['atproto_plc_url']) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <h2><span class="setup-step" aria-hidden="true">4</span> First administrator</h2>
            <label for="setup-handle">Handle</label>
            <input
                id="setup-handle"
                name="handle"
                type="text"
                required
                maxlength="30"
                pattern="[a-z0-9][a-z0-9_-]{1,29}"
                value="<?= $escape($values['handle']) ?>"
                autocomplete="username"
            >
            <p class="muted">2–30 lowercase characters, digits, “_” or “-”.</p>
            <?php if (isset($errors['handle'])): ?>
                <p class="error" role="alert"><?= $escape($errors['handle']) ?></p>
            <?php endif; ?>

            <label for="setup-email">Email address</label>
            <input
                id="setup-email"
                name="email"
                type="email"
                required
                maxlength="254"
                value="<?= $escape($values['email']) ?>"
                autocomplete="email"
            >
            <?php if (isset($errors['email'])): ?>
                <p class="error" role="alert"><?= $escape($errors['email']) ?></p>
            <?php endif; ?>

            <label for="setup-display-name">Display name</label>
            <input
                id="setup-display-name"
                name="display_name"
                type="text"
                maxlength="80"
                value="<?= $escape($values['display_name']) ?>"
                autocomplete="name"
            >
            <?php if (isset($errors['display_name'])): ?>
                <p class="error" role="alert"><?= $escape($errors['display_name']) ?></p>
            <?php endif; ?>

            <label for="setup-password">Password</label>
            <input
                id="setup-password"
                name="password"
                type="password"
                required
                minlength="8"
                maxlength="200"
                autocomplete="new-password"
            >
            <?php if (isset($errors['password'])): ?>
                <p class="error" role="alert"><?= $escape($errors['password']) ?></p>
            <?php endif; ?>

            <label for="setup-password-confirm">Repeat password</label>
            <input
                id="setup-password-confirm"
                name="password_confirm"
                type="password"
                required
                minlength="8"
                maxlength="200"
                autocomplete="new-password"
            >
            <?php if (isset($errors['password_confirm'])): ?>
                <p class="error" role="alert"><?= $escape($errors['password_confirm']) ?></p>
            <?php endif; ?>

            <h2><span class="setup-step" aria-hidden="true">5</span> Review</h2>
            <dl class="setup-review">
                <dt>Public URL</dt><dd><?= $escape($values['url']) ?></dd>
                <dt>Instance name</dt><dd><?= $escape($values['name']) ?></dd>
                <dt>Handle</dt><dd><?= $escape($values['handle']) ?>@<?= $escape((string) (parse_url($values['url'], PHP_URL_HOST) ?: 'localhost')) ?></dd>
                <dt>Email delivery</dt><dd><?= ($values['mail_transport'] ?? 'log') === 'smtp' ? 'SMTP' : 'Log (no emails sent)' ?></dd>
                <dt>Bluesky / AT Protocol</dt><dd><?= ($values['atproto_pds'] ?? '') !== ''
                    ? 'Native PDS — member handles under ' . $escape($values['atproto_pds_handle_domain'] !== '' ? $values['atproto_pds_handle_domain'] : (string) (parse_url($values['url'], PHP_URL_HOST) ?: 'localhost'))
                    : 'Not configured — members link a Bluesky account later in Settings' ?></dd>
            </dl>
            <p class="muted">
                The public URL becomes part of every actor ID and federation
                link — it cannot be changed later without breaking them.
            </p>

            <button type="submit">Create the instance</button>
        </form>
    <?php endif; ?>
</section>
