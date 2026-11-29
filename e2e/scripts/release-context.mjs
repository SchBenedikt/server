#!/usr/bin/env node
/**
 * Record the release context for an e2e run (#198).
 *
 * Writes a JSON file the CI failure artifacts carry alongside the Playwright
 * report: which server revision, which pinned alohasocial/core commit, which
 * runtimes and which database backend the journeys ran against. Only
 * non-secret fields are recorded — never DSNs, credentials or tokens.
 *
 * Usage: node scripts/release-context.mjs <output-path>
 */
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const e2eDir = join(dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = join(e2eDir, '..');
const out = process.argv[2] ?? join(e2eDir, 'test-results', 'release-context.json');

function tryExec(command, args, cwd = repoRoot) {
	try {
		return execFileSync(command, args, { cwd, encoding: 'utf8' }).trim();
	} catch {
		return null;
	}
}

function coreReference() {
	try {
		const lock = JSON.parse(readFileSync(join(repoRoot, 'composer.lock'), 'utf8'));
		const core = (lock.packages ?? []).find((p) => p.name === 'alohasocial/core');
		return core?.source?.reference ?? core?.dist?.reference ?? null;
	} catch {
		return null;
	}
}

const dbDsn = process.env.ALOHASOCIAL_E2E_DB_DSN ?? '';
const context = {
	captured_at: new Date().toISOString(),
	server: {
		git_sha: tryExec('git', ['rev-parse', 'HEAD']),
		git_ref: tryExec('git', ['rev-parse', '--abbrev-ref', 'HEAD']),
		dirty: tryExec('git', ['status', '--porcelain']) !== '',
	},
	core: {
		package: 'alohasocial/core',
		reference: coreReference(),
	},
	runtime: {
		php: tryExec('php', ['-r', 'echo PHP_VERSION;']),
		node: process.version,
		playwright: tryExec('npx', ['playwright', '--version'], e2eDir),
	},
	target: {
		// Driver name only; credentials and host details stay out of artifacts.
		database: dbDsn.startsWith('pgsql') ? 'postgresql' : 'sqlite',
		ci: process.env.CI === 'true' || process.env.CI === '1',
	},
};

mkdirSync(dirname(out), { recursive: true });
writeFileSync(out, JSON.stringify(context, null, 2) + '\n');
console.log(`Release context written to ${out}`);
