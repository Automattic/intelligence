#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge admission queue (--admission-wait).
 *
 * With --max-clients=1:
 *  1. A second client that connects while the slot is held is queued, not
 *     refused, and is admitted (gets a real upstream response) once the
 *     first client disconnects within the admission wait.
 *  2. With --admission-wait=300, a client queued past the wait receives the
 *     JSON-RPC busy frame (-32000, matching id) and is closed.
 *
 *   node tests/mcp-bridge/admission-queue-smoke.mjs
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

function assert(label, cond, detail) {
	if (cond) {
		pass++;
		console.log(`  ✓ ${label}`);
	} else {
		fail++;
		console.log(`  ✗ ${label}${detail ? `\n      ${detail}` : ''}`);
	}
}

// Echo server: answers every request with its own pid.
const FAKE_MCP_SERVER_SOURCE =
	"let buf = '';\n" +
	"process.stdin.on('data', chunk => {\n" +
	"  buf += chunk.toString('utf8');\n" +
	"  let nl;\n" +
	"  while ((nl = buf.indexOf('\\n')) !== -1) {\n" +
	"    const line = buf.slice(0, nl);\n" +
	"    buf = buf.slice(nl + 1);\n" +
	"    if (!line.trim()) continue;\n" +
	"    let msg;\n" +
	"    try { msg = JSON.parse(line); } catch { continue; }\n" +
	"    process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: msg.id ?? null, result: { pid: process.pid } }) + '\\n');\n" +
	"  }\n" +
	"});\n" +
	"setInterval(() => {}, 60000);\n";

function bootBridge(stateDir, admissionWait) {
	const fakeServerPath = join(stateDir, 'fake-mcp-server.mjs');
	writeFileSync(fakeServerPath, FAKE_MCP_SERVER_SOURCE);
	const bridgeArgs = [
		BRIDGE,
		'--command=node',
		`--args=${fakeServerPath}`,
		'--server-key=test',
		`--state-dir=${stateDir}`,
		'--max-clients=1',
		`--admission-wait=${admissionWait}`,
	];
	return new Promise((resolve, reject) => {
		const proc = spawn('node', bridgeArgs, { stdio: ['ignore', 'ignore', 'pipe'] });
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

function openClient(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port, () => resolve(sock));
		sock.on('error', reject);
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
			if (buf.length > 0) resolve(buf);
			else reject(new Error('socket closed before any data'));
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
		if (socket.destroyed) return resolve();
		const timer = setTimeout(() => reject(new Error('socket did not close in time')), timeoutMs);
		socket.once('close', () => {
			clearTimeout(timer);
			resolve();
		});
	});
}

async function stopBridge(bridge) {
	if (!bridge || !bridge.proc || bridge.proc.exitCode !== null) return;
	bridge.proc.kill('SIGTERM');
	await new Promise(r => bridge.proc.once('exit', r));
}

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-admission-'));
	trackBridgeState(stateDir);
	let bridge;
	try {
		console.log('[1] queued client is admitted after the first disconnects within --admission-wait');
		bridge = await bootBridge(stateDir, 5000);
		const first = await openClient(bridge.port);
		first.write(JSON.stringify({ jsonrpc: '2.0', id: 'first', method: 'whoami' }) + '\n');
		const firstResp = JSON.parse(await readOneFrame(first));
		assert('first client is served', firstResp.result && firstResp.result.pid > 0, JSON.stringify(firstResp));

		const second = await openClient(bridge.port);
		second.write(JSON.stringify({ jsonrpc: '2.0', id: 'second', method: 'whoami' }) + '\n');
		const secondFrame = readOneFrame(second, 4000);
		let early = null;
		secondFrame.then(f => { early = f; }, () => {});
		await new Promise(r => setTimeout(r, 300));
		assert('second client is queued (no frame while the slot is held)', early === null, `got=${early}`);

		const released = Date.now();
		first.end();
		const secondResp = JSON.parse(await secondFrame);
		assert('queued client gets a real upstream response, not the busy frame',
			!secondResp.error && secondResp.result && secondResp.result.pid > 0 && secondResp.id === 'second',
			JSON.stringify(secondResp));
		assert('queued client is admitted promptly after the slot frees', Date.now() - released < 2000, `elapsed=${Date.now() - released}ms`);
		second.end();
		await waitForClose(second);
		await stopBridge(bridge);
		bridge = null;

		console.log('\n[2] client queued past --admission-wait=300 receives the busy frame');
		bridge = await bootBridge(stateDir, 300);
		const holder = await openClient(bridge.port);
		holder.write(JSON.stringify({ jsonrpc: '2.0', id: 'holder', method: 'whoami' }) + '\n');
		await readOneFrame(holder);

		const queued = await openClient(bridge.port);
		const queuedAt = Date.now();
		queued.write(JSON.stringify({ jsonrpc: '2.0', id: 'queued-7', method: 'tools/list' }) + '\n');
		const busy = JSON.parse(await readOneFrame(queued, 4000));
		const waited = Date.now() - queuedAt;
		assert('busy frame is JSON-RPC 2.0', busy.jsonrpc === '2.0');
		assert('busy frame echoes the request id', busy.id === 'queued-7', `got id=${JSON.stringify(busy.id)}`);
		assert('busy frame has error.code -32000', busy.error && busy.error.code === -32000, JSON.stringify(busy.error));
		assert('busy frame mentions the concurrency limit', busy.error && /concurrency|limit/i.test(busy.error.message), JSON.stringify(busy.error));
		assert('busy frame arrives after the admission wait, not immediately', waited >= 250 && waited < 2500, `waited=${waited}ms`);
		await waitForClose(queued);
		assert('busy client socket closes cleanly', true);
		holder.end();
	} finally {
		await stopBridge(bridge);
		if (existsSync(stateDir)) rmSync(stateDir, { recursive: true, force: true });
	}

	console.log(`\n${pass} passed, ${fail} failed`);
	process.exit(fail > 0 ? 1 : 0);
}

run().catch(e => {
	console.error('test harness error:', e);
	process.exit(2);
});
