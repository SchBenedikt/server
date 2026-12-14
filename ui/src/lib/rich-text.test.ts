/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { hasMarkup, sanitizeMarkup } from './rich-text';

describe('sanitizeMarkup', () => {
	it('keeps allowed markup and safe links', () => {
		const out = sanitizeMarkup('<p>Hello <strong>world</strong> <a href="https://example.com/x">link</a></p>');
		expect(out).toContain('<strong>world</strong>');
		expect(out).toContain('href="https://example.com/x"');
		expect(out).toContain('rel="nofollow noopener noreferrer"');
		expect(out).toContain('target="_blank"');
	});

	it('drops script, style and svg together with their children', () => {
		const out = sanitizeMarkup(
			'<p>before</p><script>alert(1)</script><style>p{}</style><svg><a href="https://evil.example"><text>x</text></a></svg><p>after</p>',
		);
		expect(out).not.toContain('alert');
		expect(out).not.toContain('evil.example');
		expect(out).toContain('before');
		expect(out).toContain('after');
	});

	it('drops images, iframes and forms instead of loading them', () => {
		const out = sanitizeMarkup('<p>a</p><img src="https://evil.example/x.png" onerror="alert(1)"><iframe src="https://evil.example"></iframe><form><input></form>');
		expect(out).not.toContain('<img');
		expect(out).not.toContain('<iframe');
		expect(out).not.toContain('<form');
		expect(out).not.toContain('onerror');
	});

	it('strips event handlers and attributes from allowed tags', () => {
		const out = sanitizeMarkup('<p onclick="alert(1)" style="color:red">text</p>');
		expect(out).toBe('<p>text</p>');
	});

	it('unwraps javascript: links, including entity-encoded ones', () => {
		expect(sanitizeMarkup('<a href="javascript:alert(1)">click</a>')).toBe('click');
		expect(sanitizeMarkup('<a href="java&#115;cript:alert(1)">click</a>')).toBe('click');
		expect(sanitizeMarkup('<a href="JaVaScRiPt:alert(1)">click</a>')).toBe('click');
	});

	it('unwraps protocol-relative and data: links', () => {
		expect(sanitizeMarkup('<a href="//evil.example">click</a>')).toBe('click');
		expect(sanitizeMarkup('<a href="data:text/html,<script>alert(1)</script>">click</a>')).toBe('click');
	});

	it('keeps mailto links and leaves fragment links in-page', () => {
		const mail = sanitizeMarkup('<a href="mailto:a@example.com">mail</a>');
		expect(mail).toContain('href="mailto:a@example.com"');
		const frag = sanitizeMarkup('<a href="#top">top</a>');
		expect(frag).toContain('href="#top"');
		expect(frag).not.toContain('target=');
	});

	it('keeps the text of unknown wrappers but loses the element', () => {
		const out = sanitizeMarkup('<marquee><custom-x>hello</custom-x></marquee>');
		expect(out).toBe('hello');
	});

	it('drops math content instead of rendering foreign markup', () => {
		const out = sanitizeMarkup('<math><mtext><script>alert(1)</script>owned</mtext></math><p>ok</p>');
		expect(out).not.toContain('owned');
		expect(out).not.toContain('alert');
		expect(out).toContain('<p>ok</p>');
	});
});

describe('hasMarkup', () => {
	it('detects allowlisted tags only', () => {
		expect(hasMarkup('<p>hi</p>')).toBe(true);
		expect(hasMarkup('plain < text')).toBe(false);
	});
});
