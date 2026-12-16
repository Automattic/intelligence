#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge's busy-rejection error frame
 *.
 *
 * Boots the bridge against a controllable fake MCP server (`tee` over
 * stdio so it accepts inbound frames without ever responding), opens
 * one TCP client to claim `activeClient`, then opens a second client
 * and asserts:
 *
 *  1. The second client receives a single newline-delimited JSON-RPC
 *     2.0 error frame with `jsonrpc: "2.0"`, the same `id` the client
 *     sent, and `error.code: -32000`.
 *  2. The bridge closes the rejected socket cleanly (no half-open).
 *  3. When the rejected client never sends a frame, the bridge times
 *     out and closes with a null-id error frame instead of pinning the
 *     socket forever.
 *  4. When the rejected client sends malformed JSON, the bridge still
 *     responds with a valid JSON-RPC error (null id) and closes.
 *
 * Pure-Node, no test framework. Mirrors the lightweight smoke style of
 * tests/mcp/inspect-schema-lookup-smoke.php and tests/wiki/*-smoke.php.
 *
 *   node tests/mcp-bridge/busy-rejection-smoke.mjs
 *
 * Exits non-zero on first failed assertion.
 */
import { spawn } from 'child_process';
import net from 'net';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';
import { mkdtempSync, rmSync, existsSync, writeFileSync } from 'fs';
import os from 'os';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');

let pass = 0;
let fail = 0;
const failures = [];

function assert(label, cond, detail) {
	if (cond) {
		pass++;
		console.log(`  ✓ ${label}`);
	} else {
		fail++;
		failures.push({ label, detail });
		console.log(`  ✗ ${label}${detail ? `\n      ${detail}` : ''}`);
	}
}

/**
 * Boot a bridge against a fake MCP server that just consumes stdin
 * forever and never emits stdout. Keeps the bridge alive (the server
 * doesn't exit) without driving real protocol behavior — we only
 * exercise the rejection path here, not request/response flow.
 *
 * The fake server is written to a script file rather than passed via
 * `node -e` because the bridge's `--args=` flag splits on commas, and
 * a one-liner with `setInterval(..., 60000)` would mangle.
 *
 * `opts.maxClients` (optional): forwarded to the bridge as `--max-clients=N`.
 * Default leaves the bridge's own default in place. The rejection tests
 * pass `1` so a second client trips the cap deterministically.
 */
function bootBridge(stateDir, opts = {}) {
	const fakeServerPath = join(stateDir, 'fake-mcp-server.mjs');
	writeFileSync(
		fakeServerPath,
		"process.stdin.resume();\n" +
		"process.stdin.on('data', () => {});\n" +
		"setInterval(() => {}, 60000);\n"
	);

	const bridgeArgs = [
		BRIDGE,
		'--command=node',
		`--args=${fakeServerPath}`,
		'--server-key=test',
		`--state-dir=${stateDir}`,
	];
	if (opts.maxClients !== undefined) {
		bridgeArgs.push(`--max-clients=${opts.maxClients}`);
	}
	// Clients at capacity are queued by default; these tests pin the
	// immediate-refusal frame, so disable the admission wait.
	bridgeArgs.push(`--admission-wait=${opts.admissionWait ?? 0}`);

	return new Promise((resolve, reject) => {
		const proc = spawn(
			'node',
			bridgeArgs,
			{ stdio: ['ignore', 'ignore', 'pipe'] }
		);

		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const match = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (match) resolve({ proc, port: Number(match[1]) });
		});

		proc.on('exit', code => {
			if (code !== null && code !== 0) reject(new Error(`bridge exited ${code}: ${stderr}`));
		});

		setTimeout(() => reject(new Error(`bridge boot timed out: ${stderr}`)), 5000);
	});
}

function readOneFrame(socket, timeoutMs = 5000) {
	return new Promise((resolve, reject) => {
		let buf = '';
		const timer = setTimeout(() => {
			cleanup();
			reject(new Error(`timeout waiting for frame; got: ${JSON.stringify(buf)}`));
		}, timeoutMs);
		const onData = chunk => {
			buf += chunk.toString('utf8');
			const newline = buf.indexOf('\n');
			if (newline !== -1) {
				cleanup();
				resolve(buf.slice(0, newline));
			}
		};
		const onClose = () => {
			cleanup();
			if (buf.length > 0) {
				// No newline but socket closed — surface what we got.
				resolve(buf);
			} else {
				reject(new Error('socket closed before any data'));
			}
		};
		function cleanup() {
			clearTimeout(timer);
			socket.removeListener('data', onData);
			socket.removeListener('close', onClose);
		}
		socket.on('data', onData);
		socket.on('close', onClose);
	});
}

function waitForClose(socket, timeoutMs = 5000) {
	return new Promise((resolve, reject) => {
		if (socket.destroyed || socket.closed) return resolve();
		const timer = setTimeout(() => reject(new Error('socket did not close in time')), timeoutMs);
		socket.once('close', () => {
			clearTimeout(timer);
			resolve();
		});
	});
}

function openClient(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port, () => resolve(sock));
		sock.on('error', reject);
	});
}

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-test-'));
	trackBridgeState(stateDir);
	let bridge;

	try {
		// Cap at 1 so a second client deterministically trips the
		// concurrency limit. The default cap (8) is exercised in the
		// concurrency test below with its own bridge.
		bridge = await bootBridge(stateDir, { maxClients: 1 });
		console.log(`bridge ready on port ${bridge.port} (max-clients=1)`);

		// --- Test 1: well-formed rejected request gets matching-id error.
		console.log('\n[1] well-formed second client gets JSON-RPC error with matching id');
		const first = await openClient(bridge.port);
		// Settle: send one frame so the per-client child has spawned
		// and the slot is fully claimed before we open a second client.
		first.write(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'noop' }) + '\n');
		await new Promise(r => setTimeout(r, 100));

		const second = await openClient(bridge.port);
		const requestId = 'test-request-7';
		second.write(JSON.stringify({ jsonrpc: '2.0', id: requestId, method: 'tools/list' }) + '\n');

		const rawFrame = await readOneFrame(second);
		let parsed;
		try { parsed = JSON.parse(rawFrame); } catch (e) {
			assert('rejection frame is valid JSON', false, `raw: ${JSON.stringify(rawFrame)}`);
		}
		if (parsed) {
			assert('rejection frame has jsonrpc: "2.0"', parsed.jsonrpc === '2.0', `got jsonrpc=${JSON.stringify(parsed.jsonrpc)}`);
			assert('rejection frame echoes the request id', parsed.id === requestId, `got id=${JSON.stringify(parsed.id)}`);
			assert('rejection frame has error.code -32000', parsed.error && parsed.error.code === -32000, `got error=${JSON.stringify(parsed.error)}`);
			assert('rejection frame has descriptive error.message', parsed.error && typeof parsed.error.message === 'string' && parsed.error.message.length > 0, `got message=${JSON.stringify(parsed.error && parsed.error.message)}`);
			assert('rejection frame does NOT have a result key', !('result' in parsed), `got keys=${JSON.stringify(Object.keys(parsed))}`);
		}

		await waitForClose(second);
		assert('rejected socket closes cleanly', true);

		// --- Test 3: rejected client that never sends a frame eventually times out.
		console.log('\n[2] silent second client times out and gets null-id error');
		const silent = await openClient(bridge.port);
		// Don't write anything. Bridge should close with a null-id error after
		// the rejection timeout (2000ms). Give it 5s.
		const silentStart = Date.now();
		const silentRaw = await readOneFrame(silent, 5000);
		const elapsed = Date.now() - silentStart;
		let silentParsed;
		try { silentParsed = JSON.parse(silentRaw); } catch {
			assert('silent rejection frame is valid JSON', false, `raw: ${JSON.stringify(silentRaw)}`);
		}
		if (silentParsed) {
			assert('silent rejection has null id', silentParsed.id === null, `got id=${JSON.stringify(silentParsed.id)}`);
			assert('silent rejection has error.code -32000', silentParsed.error && silentParsed.error.code === -32000, `got error=${JSON.stringify(silentParsed.error)}`);
		}
		assert('silent rejection lands within ~2.5s of connect', elapsed < 2500, `elapsed=${elapsed}ms`);
		await waitForClose(silent);

		// --- Test 4: malformed JSON still produces a valid JSON-RPC error.
		console.log('\n[3] malformed second-client frame still gets a valid JSON-RPC error');
		const malformed = await openClient(bridge.port);
		malformed.write('this-is-not-json\n');
		const malformedRaw = await readOneFrame(malformed);
		let malformedParsed;
		try { malformedParsed = JSON.parse(malformedRaw); } catch {
			assert('malformed rejection frame is itself valid JSON', false, `raw: ${JSON.stringify(malformedRaw)}`);
		}
		if (malformedParsed) {
			assert('malformed rejection has jsonrpc: "2.0"', malformedParsed.jsonrpc === '2.0');
			assert('malformed rejection has null id (correlation impossible)', malformedParsed.id === null, `got id=${JSON.stringify(malformedParsed.id)}`);
			assert('malformed rejection has error.code -32000', malformedParsed.error && malformedParsed.error.code === -32000);
		}
		await waitForClose(malformed);

		// Cleanup the active client so the bridge can shut down gracefully.
		first.end();
	} finally {
		if (bridge && bridge.proc) {
			bridge.proc.kill('SIGTERM');
			await new Promise(r => bridge.proc.once('exit', r));
		}
		if (existsSync(stateDir)) rmSync(stateDir, { recursive: true, force: true });
	}

	console.log(`\n${pass} passed, ${fail} failed`);
	if (fail > 0) {
		console.log('\nFailures:');
		for (const f of failures) console.log(`  - ${f.label}${f.detail ? `: ${f.detail}` : ''}`);
		process.exit(1);
	}
}

run().catch(e => {
	console.error('test harness error:', e);
	process.exit(2);
});
