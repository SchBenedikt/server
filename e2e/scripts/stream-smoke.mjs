/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Real WebSocket client smoke for the Mastodon-compatible streaming transport
 * (#178). Node's standard WebSocket implementation connects to
 * /api/v1/streaming?stream=public with an OAuth bearer token in the query
 * (the same form browser Mastodon clients use), creates a public status over
 * the Mastodon API and waits for the status' `update` event.
 *
 * Usage: ALOHA_BASE_URL=http://127.0.0.1:3000 ALOHA_STREAM_TOKEN=... \
 *          node e2e/scripts/stream-smoke.mjs
 */

const baseUrl = (process.env.ALOHA_BASE_URL ?? 'http://127.0.0.1:3000').replace(/\/$/, '');
const token = process.env.ALOHA_STREAM_TOKEN ?? '';
if (token === '') {
	console.error('ALOHA_STREAM_TOKEN is required');
	process.exit(2);
}

const marker = `stream-smoke-${Date.now().toString(36)}`;
const wsUrl = `${baseUrl.replace(/^http/, 'ws')}/api/v1/streaming?stream=public&access_token=${encodeURIComponent(token)}`;

const fail = (message) => {
	console.error(`STREAM SMOKE FAIL: ${message}`);
	process.exit(1);
};

const timeout = setTimeout(() => fail('timed out waiting for the status update event'), 20_000);
const socket = new WebSocket(wsUrl);
let created = false;
let opened = false;

socket.addEventListener('open', async () => {
	opened = true;
	console.log('PASS WebSocket upgrade through the proxy reached the stream daemon');
	try {
		const response = await fetch(`${baseUrl}/api/mastodon/v1/statuses`, {
			method: 'POST',
			headers: {
				Authorization: `Bearer ${token}`,
				'Content-Type': 'application/json',
			},
			body: JSON.stringify({ status: marker, visibility: 'public' }),
		});
		if (!response.ok) {
			fail(`status create failed with ${response.status}: ${await response.text()}`);
		}
		created = true;
	} catch (error) {
		fail(`status create failed: ${error instanceof Error ? error.message : String(error)}`);
	}
});

socket.addEventListener('message', (event) => {
	if (typeof event.data !== 'string') {
		return;
	}
	let frame;
	try {
		frame = JSON.parse(event.data);
	} catch {
		return;
	}
	if (frame?.event !== 'update' || typeof frame?.payload !== 'string') {
		return;
	}
	if (!frame.payload.includes(marker)) {
		return;
	}
	clearTimeout(timeout);
	console.log('PASS authenticated client received the live update event over WebSocket');
	socket.close();
	setTimeout(() => process.exit(0), 100);
});

socket.addEventListener('error', () => {
	clearTimeout(timeout);
	fail(`WebSocket error (opened=${opened}, created=${created})`);
});

socket.addEventListener('close', (event) => {
	if (!opened) {
		clearTimeout(timeout);
		fail(`WebSocket closed before opening (code ${event.code})`);
	}
});
