<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var callable $escape
 * @var string $title
 * @var string $instance
 * @var string $content
 * @var bool $appShell
 */

$appShell = $appShell ?? false;

?>
<!DOCTYPE html>
<html lang="<?= $escape($lang ?? 'en') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $escape($title) ?> · <?= $escape($instance) ?></title>
    <link rel="icon" href="/ui/brand/favicon.svg" type="image/svg+xml">
    <?php if (!$appShell): ?>
    <link rel="stylesheet" href="/host.css">
    <?php endif; ?>
</head>
<body class="<?= $appShell ? 'app-shell' : 'host-page' ?>">
    <?php if (!$appShell): ?>
        <header class="host-header">
            <div class="host-header__inner">
                <a class="brand" href="/">
                    <img src="/ui/brand/aloha-mark.svg" alt="">
                    <span class="brand-copy">
                        <strong><?= $escape($instance) ?></strong>
                        <small>Open &amp; federated</small>
                    </span>
                </a>
                <nav class="host-header__nav" aria-label="Primary navigation">
                    <a href="/app">Open the app <span aria-hidden="true">→</span></a>
                </nav>
            </div>
        </header>
    <?php endif; ?>
    <main<?= $appShell ? '' : ' class="host-main"' ?>><?= $content ?></main>
    <?php if (!$appShell): ?>
        <footer class="host-footer">
            <div class="host-footer__inner">
                <span>Aloha Social · Core <?= $escape(\AlohaSocial\Server\Support\CoreVersion::current()) ?></span>
                <span><a href="/app">Open app</a> · <a href="/api/v1/instance">Instance API</a></span>
            </div>
        </footer>
    <?php endif; ?>
</body>
</html>
