<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var callable $escape
 * @var string $csrf
 * @var string $client_name
 * @var string $client_id
 * @var string $redirect_uri
 * @var string $scope
 * @var list<string> $scopes
 * @var string $code_challenge
 * @var string $state
 * @var string $instance
 */

?>
<section class="card oauth-card" aria-labelledby="oauth-title">
    <p class="host-eyebrow">FEDIVERSE · APP AUTHORIZATION</p>
    <h1 id="oauth-title">Authorize <?= $escape($client_name) ?>?</h1>
    <p class="oauth-card__lead">This app requests permission to connect to your account on <?= $escape($instance) ?>.</p>

    <h2>Redirect address</h2>
    <code class="oauth-card__redirect"><?= $escape($redirect_uri) ?></code>

    <h2>Requested permissions</h2>
    <ul class="oauth-card__scopes" aria-label="Requested permissions">
        <?php foreach ($scopes as $requestedScope): ?>
            <li><code><?= $escape($requestedScope) ?></code></li>
        <?php endforeach; ?>
    </ul>

    <form method="post" action="/oauth/authorize">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="client_id" value="<?= $escape($client_id) ?>">
        <input type="hidden" name="redirect_uri" value="<?= $escape($redirect_uri) ?>">
        <input type="hidden" name="scope" value="<?= $escape($scope) ?>">
        <input type="hidden" name="code_challenge" value="<?= $escape($code_challenge) ?>">
        <input type="hidden" name="code_challenge_method" value="S256">
        <input type="hidden" name="response_type" value="code">
        <input type="hidden" name="state" value="<?= $escape($state) ?>">
        <div class="oauth-card__actions">
            <button class="secondary" name="decision" value="deny" type="submit">Decline</button>
            <button name="decision" value="approve" type="submit">Authorize</button>
        </div>
    </form>
</section>