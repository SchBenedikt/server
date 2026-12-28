/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Pins the stylesheet architecture decision: aloha.css is the single
 * palette source, tokens.css carries structural tokens, every text/background
 * token pair meets WCAG AA contrast (>= 4.5:1 for normal text), and the
 * total CSS line budget only ever shrinks as legacy layers are retired
 * component by component.
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const SRC = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (name: string): string => readFileSync(join(SRC, name), 'utf8');

/** Extract the `--var: value;` declarations of one :root block. */
function rootBlock(css: string, selector: RegExp): Map<string, string> {
	const match = selector.exec(css);
	if (match === null) {
		throw new Error(`selector not found: ${String(selector)}`);
	}
	const open = css.indexOf('{', match.index);
	const close = css.indexOf('\n}', open);
	const vars = new Map<string, string>();
	const body = css.slice(open, close).replace(/\/\*[\s\S]*?\*\//g, '');
	for (const declaration of body.split(';')) {
		const parsed = /^\s*(--[a-z0-9-]+):\s*(.+?)\s*$/.exec(declaration);
		if (parsed !== null) {
			vars.set(parsed[1], parsed[2]);
		}
	}

	return vars;
}

function luminance(hex: string): number {
	const channels = [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16) / 255);
	const linearized = channels.map((channel) =>
		channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4,
	);

	return 0.2126 * linearized[0] + 0.7152 * linearized[1] + 0.0722 * linearized[2];
}

function contrast(foreground: string, background: string): number {
	const [hi, lo] = [luminance(foreground), luminance(background)].sort((a, b) => b - a);

	return (hi + 0.05) / (lo + 0.05);
}

const TEXT_TOKENS = [
	'--a-text',
	'--a-text-strong',
	'--a-muted',
	'--a-faint',
	'--a-accent',
	'--a-mint',
	'--a-amber',
	'--a-rose',
	'--a-danger',
	'--a-success',
] as const;

describe('aloha.css palette', () => {
	const css = read('aloha.css');
	const light = rootBlock(css, /:root,\s*:root\[data-theme='light'\]/);
	const dark = rootBlock(css, /:root\[data-theme='dark'\]/);

	it.each(TEXT_TOKENS)('%s meets WCAG AA on light surfaces', (token) => {
		for (const surface of ['--a-bg', '--a-surface', '--a-bg-soft']) {
			expect(contrast(light.get(token)!, light.get(surface)!), `${token} on ${surface}`).toBeGreaterThanOrEqual(4.5);
		}
	});

	it.each(TEXT_TOKENS)('%s meets WCAG AA on dark surfaces', (token) => {
		for (const surface of ['--a-bg', '--a-surface']) {
			expect(contrast(dark.get(token)!, dark.get(surface)!), `${token} on ${surface}`).toBeGreaterThanOrEqual(4.5);
		}
	});

	it('white text on the coral primary meets WCAG AA in both themes', () => {
		expect(contrast(light.get('--a-primary-ink')!, light.get('--a-primary')!)).toBeGreaterThanOrEqual(4.5);
		expect(contrast(light.get('--a-primary-ink')!, light.get('--a-primary-strong')!)).toBeGreaterThanOrEqual(4.5);
		expect(contrast(dark.get('--a-primary-ink')!, dark.get('--a-primary')!)).toBeGreaterThanOrEqual(4.5);
	});

	it.each(['--a-primary', '--a-primary-strong'] as const)('%s meets WCAG AA on light surfaces and the soft tint', (token) => {
		for (const surface of ['--a-bg', '--a-surface', '--a-bg-soft', '--a-primary-soft']) {
			expect(contrast(light.get(token)!, light.get(surface)!), `${token} on ${surface}`).toBeGreaterThanOrEqual(4.5);
		}
	});

	it('semantic text tokens meet WCAG AA on their matching soft tint', () => {
		for (const [token, tint] of [
			['--a-primary', '--a-primary-soft'],
			['--a-accent', '--a-accent-soft'],
			['--a-mint', '--a-mint-soft'],
			['--a-amber', '--a-amber-soft'],
			['--a-rose', '--a-rose-soft'],
			['--a-danger', '--a-danger-soft'],
			['--a-success', '--a-mint-soft'],
		]) {
			expect(contrast(light.get(token)!, light.get(tint)!), `${token} on ${tint}`).toBeGreaterThanOrEqual(4.5);
		}
	});

	it('coral-on-dark text meets WCAG AA on the deep-sea surface', () => {
		expect(contrast(light.get('--a-coral-on-dark')!, light.get('--a-deepsea')!)).toBeGreaterThanOrEqual(4.5);
	});
});

describe('aloha.css corner radii', () => {
	const light = rootBlock(read('aloha.css'), /:root,\s*:root\[data-theme='light'\]/);

	it('uses a shared, increasing scale from controls to large surfaces', () => {
		const radii = ['--a-radius-sm', '--a-radius-md', '--a-radius-lg', '--a-radius-xl', '--a-radius-2xl', '--a-radius-pill']
			.map((token) => Number.parseFloat(light.get(token) ?? ''));

		expect(radii).toEqual([4, 8, 12, 16, 20, 999]);
		expect(radii.every((radius, index) => index === 0 || radius > radii[index - 1])).toBe(true);
	});
});

describe('stylesheet layering', () => {
	it('keeps the palette in aloha.css alone (tokens.css has no color palette)', () => {
		const tokens = read('tokens.css');
		expect(tokens).not.toMatch(/--a-(bg|main|surface|text|primary|accent|border)\w*\s*:\s*#[0-9a-f]{3,8}/i);
		expect(tokens).toContain('--space-4:');
		expect(tokens).toContain('--a-post-gutter:');
	});

	it('defines shared spacing, motion, focus, and layer tokens', () => {
		const tokens = read('tokens.css');
		for (const token of [
			'--space-1: 4px;',
			'--space-8: 48px;',
			'--z-sidebar: 40;',
			'--z-mobile-header: 90;',
			'--z-mobile-nav: 95;',
			'--motion-fast: 120ms;',
			'--motion-standard: 180ms;',
			'--focus-ring:',
			'--focus-outline:',
			'--focus-offset: 2px;',
		]) {
			expect(tokens).toContain(token);
		}
	});

	it('keeps total CSS within the shrinking budget (ratchet down as layers retire)', () => {
		const files = readdirSync(SRC).filter((name) => name.endsWith('.css'));
		expect(files).toContain('aloha.css');
		const total = files.reduce(
			(sum, name) => sum + (existsSync(join(SRC, name)) ? read(name).split('\n').length : 0),
			0,
		);
		// 21,618 lines at the audit that removed the tokens.css palette
		// duplicate. Lower this number whenever a legacy layer shrinks;
		// never raise it without deleting an equivalent amount elsewhere.
		expect(total).toBeLessThanOrEqual(21_700);
	});
});
