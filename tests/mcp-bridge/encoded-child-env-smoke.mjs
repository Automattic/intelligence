#!/usr/bin/env node
/**
 * Smoke test for MCP bridge upstream env delivery over the stdin startup
 * payload (--child-env-stdin).
 *
 *   node tests/mcp-bridge/encoded-child-env-smoke.mjs
 */
import { spawn } from 'child_process';
import net from 'net';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';
import { mkdtempSync, rmSync, writeFileSync } from 'fs';
import os from 'os';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');

let pass = 0;
let fail = 0;

function assert(label, cond, detail) {
	if (cond) {
		pass++;
		console.log(`  ✓ ${label}`);
		return;
	}

	fail++;
	console.log(`  ✗ ${label}${detail ? `\n      ${detail}` : ''}`);
}

function encodedEnv(vars) {
	return Buffer.from(JSON.stringify(vars), 'utf8').toString('base64');
}

function bootBridge(stateDir, script, env = {}, payload = null) {
	return new Promise((resolve, reject) => {
		const proc = spawn(process.execPath, [
			BRIDGE,
			`--command=${process.execPath}`,
			`--args=${script}`,
			'--server-key=encoded-env-test',
			`--state-dir=${stateDir}`,
			...(payload === null ? [] : ['--child-env-stdin']),
		], {
			env: {
				...process.env,
				...env,
			},
			stdio: [payload === null ? 'ignore' : 'pipe', 'ignore', 'pipe'],
		});
		if (payload !== null) proc.stdin.end(payload);

		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const match = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (match) resolve({ proc, port: Number(match[1]), stderr: () => stderr });
		});

		proc.on('exit', code => reject(new Error(`bridge exited ${code}: ${stderr}`)));
		setTimeout(() => reject(new Error(`bridge boot timed out: ${stderr}`)), 5000);
	});
}

function readOneChunk(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port);
		let buf = '';
		const timer = setTimeout(() => {
			sock.destroy();
			reject(new Error(`timeout waiting for output; got ${JSON.stringify(buf)}`));
		}, 5000);

		sock.on('data', chunk => {
			buf += chunk.toString('utf8');
		});
		sock.on('close', () => {
			clearTimeout(timer);
			resolve(buf);
		});
		sock.on('error', error => {
			clearTimeout(timer);
			reject(error);
		});
	});
}

async function runBridgeCase(env, payload = null) {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-env-'));
	trackBridgeState(stateDir);
	const script = join(stateDir, 'print-env.mjs');
	writeFileSync(script, `
const payload = {
  CUSTOM_SECRET: process.env.CUSTOM_SECRET || '',
  NUMERIC_VALUE: process.env.NUMERIC_VALUE || '',
  BAD_NAME_PRESENT: Object.prototype.hasOwnProperty.call(process.env, '1_BAD'),
  WPORG_TRAC_COOKIE: process.env.WPORG_TRAC_COOKIE || '',
  HTTPS_PROXY: process.env.HTTPS_PROXY || '',
  CONTROL_ENV_PRESENT: Object.prototype.hasOwnProperty.call(process.env, 'INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON'),
};
process.stdout.write(JSON.stringify(payload));
`);

	let bridge;
	try {
		bridge = await bootBridge(stateDir, script, env, payload);
		const output = await readOneChunk(bridge.port);
		return JSON.parse(output);
	} finally {
		if (bridge) bridge.proc.kill('SIGTERM');
		rmSync(stateDir, { recursive: true, force: true });
	}
}

async function run() {
	console.log('[1] Stdin startup payload is decoded and filtered');
	const injected = await runBridgeCase({}, JSON.stringify({
		env: {
			CUSTOM_SECRET: 'cookie=value; another=ok',
			NUMERIC_VALUE: 123,
			'1_BAD': 'dropped',
		},
		proxy: { HTTPS_PROXY: 'http://proxy.test:3128' },
	}) + '\n');

	assert('valid string env var injected', injected.CUSTOM_SECRET === 'cookie=value; another=ok', JSON.stringify(injected));
	assert('non-string scalar env var stringified', injected.NUMERIC_VALUE === '123', JSON.stringify(injected));
	assert('invalid env var name dropped', injected.BAD_NAME_PRESENT === false, JSON.stringify(injected));
	assert('proxy from the payload reaches the child', injected.HTTPS_PROXY === 'http://proxy.test:3128', JSON.stringify(injected));

	console.log('\n[1b] The environment channel is not honoured or forwarded');
	const legacy = await runBridgeCase({
		INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON: encodedEnv({ CUSTOM_SECRET: 'from-env' }),
	});
	assert('environment-encoded value is not injected', legacy.CUSTOM_SECRET === '', JSON.stringify(legacy));
	assert('control env var not forwarded to child', legacy.CONTROL_ENV_PRESENT === false, JSON.stringify(legacy));

	console.log('\n[1c] An empty payload still boots the bridge');
	const empty = await runBridgeCase({}, '');
	assert('bridge serves with an empty stdin payload', empty.CUSTOM_SECRET === '', JSON.stringify(empty));

	console.log('\n[2] Bridge no longer contains wporg-specific cookie decoding');
	const wporgSpecific = await runBridgeCase({
		WPORG_TRAC_COOKIE_B64: Buffer.from('secret-cookie', 'utf8').toString('base64'),
	});
	assert('WPORG_TRAC_COOKIE_B64 is not decoded by core bridge', wporgSpecific.WPORG_TRAC_COOKIE === '', JSON.stringify(wporgSpecific));

	if (fail > 0) {
		console.error(`\n${fail} assertion(s) failed; ${pass} passed.`);
		process.exit(1);
	}

	console.log(`\nAll encoded child env smoke assertions passed (${pass}).`);
}

run().catch(error => {
	console.error(error);
	process.exit(1);
});
