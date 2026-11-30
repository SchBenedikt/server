#!/usr/bin/env node
/**
 * TLS-terminating proxy harness for the #198 release gate.
 *
 * Boots the same disposable instance as bin/e2e-serve.php on a loopback
 * HTTP port, generates a throwaway self-signed certificate with openssl,
 * and serves https://127.0.0.1:<tlsPort> through a small Node TLS proxy.
 * Playwright then runs the `tls` project against that origin with
 * ignoreHTTPSErrors, proving the app works behind a TLS-terminating
 * reverse proxy — the deployment shape every production install uses.
 *
 * The instance URL is pinned to the TLS origin (ALOHASOCIAL_E2E_INSTANCE_URL)
 * so cookie flags and generated links see the same scheme users get.
 *
 * Usage: node scripts/tls-serve.mjs
 * Env:   ALOHASOCIAL_E2E_TLS_PORT (default 4174),
 *        ALOHASOCIAL_E2E_TLS_BACKEND_PORT (default 4175),
 *        plus every ALOHASOCIAL_E2E_* variable bin/e2e-serve.php honours
 *        (DB DSN, credentials) — they pass through to the instance.
 *
 * Prints `TLS_READY url=https://127.0.0.1:<port>` once the proxy answers;
 * stays in the foreground until SIGINT/SIGTERM.
 */

import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { request as httpRequest } from 'node:http';
import { createServer as createHttpsServer } from 'node:https';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const e2eDir = dirname(dirname(fileURLToPath(import.meta.url)));
const root = dirname(e2eDir);

const tlsPort = Number(process.env.ALOHASOCIAL_E2E_TLS_PORT ?? 4174);
const backendPort = Number(process.env.ALOHASOCIAL_E2E_TLS_BACKEND_PORT ?? 4175);
const tlsUrl = `https://127.0.0.1:${tlsPort}`;
const backendUrl = `http://127.0.0.1:${backendPort}`;

const work = mkdtempSync(join(tmpdir(), 'aloha-e2e-tls-'));
const certPath = join(work, 'cert.pem');
const keyPath = join(work, 'key.pem');

function fail(message) {
	console.error(message);
	process.exit(2);
}

// --- Self-signed certificate (SAN covers localhost and 127.0.0.1). ---
try {
	execFileSync('openssl', [
		'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
		'-keyout', keyPath, '-out', certPath,
		'-days', '1',
		'-subj', '/CN=localhost',
		'-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1',
	], { stdio: 'pipe' });
} catch (error) {
	fail(`openssl could not generate the TLS certificate: ${error.message}`);
}

// --- Disposable instance on the loopback backend port. ---
const child = spawn('php', ['bin/e2e-serve.php', String(backendPort)], {
	cwd: root,
	env: {
		...process.env,
		ALOHASOCIAL_E2E_PORT: String(backendPort),
		ALOHASOCIAL_E2E_INSTANCE_URL: tlsUrl,
	},
	stdio: ['ignore', 'pipe', 'pipe'],
});
let childOutput = '';
child.stdout.on('data', (chunk) => { childOutput += chunk; });
child.stderr.on('data', (chunk) => { childOutput += chunk; });
child.on('exit', (code) => {
	if (code !== null && code !== 0) {
		console.error(`e2e-serve exited with ${code}:\n${childOutput}`);
	}
});

function shutdown(code) {
	try {
		child.kill('SIGTERM');
	} catch {
		// already gone
	}
	rmSync(work, { recursive: true, force: true });
	process.exit(code);
}
process.on('SIGINT', () => shutdown(0));
process.on('SIGTERM', () => shutdown(0));

// --- Wait for the backend to answer before terminating TLS in front. ---
const deadline = Date.now() + 90_000;
for (;;) {
	if (child.exitCode !== null) {
		fail(`e2e-serve exited early (${child.exitCode}):\n${childOutput}`);
	}
	try {
		const res = await fetch(`${backendUrl}/login`);
		if (res.ok) {
			break;
		}
	} catch {
		// not up yet
	}
	if (Date.now() > deadline) {
		fail(`Timed out waiting for ${backendUrl}/login`);
	}
	await new Promise((resolve) => setTimeout(resolve, 500));
}

// --- TLS terminator: forward everything to the plain-HTTP backend. ---
const HOP_BY_HOP = new Set([
	'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization',
	'transfer-encoding', 'upgrade', 'te', 'trailer',
]);

const proxy = createHttpsServer(
	{ key: readFileSync(keyPath), cert: readFileSync(certPath) },
	(req, res) => {
		const headers = { ...req.headers };
		for (const name of HOP_BY_HOP) {
			delete headers[name];
		}
		// The backend sees the proxy's address; mark the original scheme so
		// forwarded-proto aware code sees https like a real deployment.
		headers['x-forwarded-proto'] = 'https';
		headers['x-forwarded-host'] = req.headers.host ?? '';

		const upstream = httpRequest(
			{
				host: '127.0.0.1',
				port: backendPort,
				method: req.method,
				path: req.url,
				headers,
			},
			(upstreamRes) => {
				res.writeHead(upstreamRes.statusCode ?? 502, upstreamRes.headers);
				upstreamRes.pipe(res);
			},
		);
		upstream.on('error', () => {
			if (!res.headersSent) {
				res.writeHead(502, { 'content-type': 'text/plain' });
			}
			res.end('Bad gateway');
		});
		req.pipe(upstream);
	},
);

proxy.on('clientError', (_error, socket) => {
	socket.end('HTTP/1.1 400 Bad Request\r\n\r\n');
});

proxy.listen(tlsPort, '127.0.0.1', () => {
	console.log(`TLS_READY url=${tlsUrl}`);
});
