/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { dialogFocus, tabbableWithin } from './dialogFocus';

type Hooks = { mounted(el: HTMLElement): void; unmounted(el: HTMLElement): void };
const hooks = dialogFocus as unknown as Hooks;

beforeAll(() => {
	// jsdom has no layout engine, so every element reports zero client
	// rects; the trap's visibility filter would see an empty dialog.
	HTMLElement.prototype.getClientRects = () => [new DOMRect(0, 0, 10, 10)] as unknown as DOMRectList;
});

function dialog(): HTMLElement {
	const el = document.createElement('div');
	el.setAttribute('tabindex', '-1');
	el.innerHTML = '<button id="a">A</button><button id="b">B</button><input id="c" />';
	document.body.appendChild(el);
	return el;
}

function tab(el: HTMLElement, shift = false): KeyboardEvent {
	const event = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: shift, bubbles: true, cancelable: true });
	el.dispatchEvent(event);
	return event;
}

describe('dialogFocus directive', () => {
	afterEach(() => {
		document.body.innerHTML = '';
	});

	it('moves focus into the dialog on mount', () => {
		const el = dialog();
		hooks.mounted(el);
		expect(document.activeElement).toBe(el);
	});

	it('wraps Tab from the last control to the first, and Shift+Tab back', () => {
		const el = dialog();
		hooks.mounted(el);
		const [a, , c] = [...el.querySelectorAll<HTMLElement>('button, input')];

		c?.focus();
		const forward = tab(el);
		expect(forward.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(a);

		const backward = tab(el, true);
		expect(backward.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(c);
	});

	it('lists only tabbable descendants', () => {
		const el = dialog();
		expect(tabbableWithin(el).map((node) => node.id)).toEqual(['a', 'b', 'c']);
	});

	it('restores focus to the invoker on unmount', () => {
		const invoker = document.createElement('button');
		invoker.textContent = 'Open';
		document.body.appendChild(invoker);
		invoker.focus();

		const el = dialog();
		hooks.mounted(el);
		expect(document.activeElement).toBe(el);

		hooks.unmounted(el);
		expect(document.activeElement).toBe(invoker);
	});
});
