<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Server\Community\InstancePages;
use Closure;
use LogicException;

/**
 * Instance-page administration (rules/terms/privacy texts): listing,
 * saving and deleting pages with audit records.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminPagesService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly ?InstancePages $pages,
        private readonly Closure $record,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function instancePages(): array
    {
        return $this->pages?->all() ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function saveInstancePage(string $adminId, string $slug, mixed $title, mixed $body, mixed $published): array
    {
        $pages = $this->requirePages();
        $page = $pages->save($adminId, $slug, $title, $body, $published);
        ($this->record)($adminId, 'page.save', 'instance_page', (string) $page['slug'], [
            'title' => (string) $page['title'],
            'published' => $page['published'],
        ]);

        return $page;
    }

    public function deleteInstancePage(string $adminId, string $slug): void
    {
        $pages = $this->requirePages();
        $pages->delete($slug);
        ($this->record)($adminId, 'page.delete', 'instance_page', $slug, []);
    }

    /** Number of published pages (0 when the surface is not configured). */
    public function publishedCount(): int
    {
        return $this->pages === null ? 0 : count($this->pages->published());
    }

    private function requirePages(): InstancePages
    {
        if ($this->pages === null) {
            throw new LogicException('Instance pages are not configured.');
        }

        return $this->pages;
    }
}
