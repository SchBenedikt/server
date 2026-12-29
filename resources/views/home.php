<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var callable $escape
 * @var string $name
 * @var string $handle
 * @var bool $isAdmin
 * @var string $actorUrl
 * @var string $instanceUrl
 * @var string $csrf
 * @var string $version
 */

?>
<section class="host-overview">
    <header class="host-overview__hero">
        <div>
            <p class="host-eyebrow">ACCOUNT OVERVIEW</p>
            <h1>Hello, <?= $escape($name) ?></h1>
            <p>Signed in as <strong>@<?= $escape($handle) ?></strong><?= $isAdmin ? ' · Administrator' : '' ?>. Your home on the open social web is ready.</p>
        </div>
        <a class="host-button" href="/app">Open Aloha Social <span aria-hidden="true">→</span></a>
    </header>

    <div class="host-overview__grid">
        <section class="host-overview__section" aria-labelledby="account-heading">
            <h2 id="account-heading">Your identity</h2>
            <dl>
                <dt>Actor</dt>
                <dd><a href="/@<?= $escape(rawurlencode($handle)) ?>"><?= $escape($actorUrl) ?></a></dd>
                <dt>Instance</dt>
                <dd><?= $escape($instanceUrl) ?></dd>
                <dt>Core version</dt>
                <dd><?= $escape($version) ?></dd>
            </dl>
        </section>

        <section class="host-overview__section" aria-labelledby="instance-heading">
            <h2 id="instance-heading">Instance</h2>
            <nav class="host-overview__links" aria-label="Instance resources">
                <?php if ($isAdmin): ?>
                    <a href="/admin">Administration <span>ACCOUNTS · REPORTS · FEDERATION →</span></a>
                <?php endif; ?>
                <a href="/healthz">Service health <span>/healthz →</span></a>
                <a href="/api/v1/instance">Instance API <span>/api/v1/instance →</span></a>
                <a href="/api/v1/timelines/public">Public timeline API <span>/api/v1/timelines/public →</span></a>
                <a href="/.well-known/webfinger?resource=acct:<?= $escape(rawurlencode($handle)) ?>@<?= $escape(parse_url($instanceUrl, PHP_URL_HOST) ?: 'localhost') ?>">WebFinger identity <span>FEDERATION →</span></a>
            </nav>
        </section>
    </div>

    <form class="host-overview__logout" method="post" action="/logout">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <button type="submit" class="secondary">Sign out</button>
    </form>
</section>
