/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Directive } from 'vue';

/**
 * Moves focus into a freshly mounted dialog so Escape/keyboard events
 * bubble through the overlay's keydown handler. Requires tabindex="-1"
 * on the element.
 */
export const dialogFocus: Directive<HTMLElement> = {
	mounted(el) {
		el.focus();
	},
};
