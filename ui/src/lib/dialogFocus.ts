/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Directive } from 'vue';

const TABBABLE_SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]), '
	+ 'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** Visible, enabled focusable descendants in document order. */
export function tabbableWithin(root: HTMLElement): HTMLElement[] {
	return [...root.querySelectorAll<HTMLElement>(TABBABLE_SELECTOR)]
		.filter((el) => el.getClientRects().length > 0);
}

interface TrapState {
	previouslyFocused: Element | null;
	onKeydown: (event: KeyboardEvent) => void;
}

const traps = new WeakMap<HTMLElement, TrapState>();

/**
 * Focus trap for `role="dialog" aria-modal="true"` surfaces:
 *
 *  - on mount, focus moves into the dialog (the element itself, which
 *    carries tabindex="-1", so overlay Escape handlers keep working);
 *  - Tab / Shift+Tab wrap around inside the dialog instead of escaping
 *    into the page behind the modal;
 *  - on unmount, focus returns to whatever was focused before the dialog
 *    opened (usually the button that invoked it).
 *
 * Previously the directive only moved focus in: keyboard and assistive-tech
 * users tabbed straight into the background page behind an aria-modal dialog.
 */
export const dialogFocus: Directive<HTMLElement> = {
	mounted(el) {
		const previouslyFocused = document.activeElement;

		const onKeydown = (event: KeyboardEvent): void => {
			if (event.key !== 'Tab') {
				return;
			}
			const tabbable = tabbableWithin(el);
			if (tabbable.length === 0) {
				event.preventDefault();
				el.focus();
				return;
			}
			const first = tabbable[0] as HTMLElement;
			const last = tabbable[tabbable.length - 1] as HTMLElement;
			const active = document.activeElement;
			if (event.shiftKey && (active === el || active === first)) {
				event.preventDefault();
				last.focus();
			} else if (!event.shiftKey && active === last) {
				event.preventDefault();
				first.focus();
			}
		};

		el.addEventListener('keydown', onKeydown);
		traps.set(el, { previouslyFocused, onKeydown });
		el.focus();
	},

	unmounted(el) {
		const trap = traps.get(el);
		if (trap === undefined) {
			return;
		}
		el.removeEventListener('keydown', trap.onKeydown);
		traps.delete(el);

		const previous = trap.previouslyFocused;
		if (previous instanceof HTMLElement && previous.isConnected) {
			previous.focus();
		}
	},
};
