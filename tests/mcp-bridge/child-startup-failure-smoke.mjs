#!/usr/bin/env node
/**
 * Smoke test for reporting an MCP server that dies at startup.
 *
 * Boots the bridge against a fake MCP server that writes a module-not-found
 * error to stderr and exits 1 before answering anything. A client that
 * sends `initialize` must receive a JSON-RPC error with its own id that
 * carries the child's exit code and stderr, not a bare socket close.
 * A healthy server that answers first must keep the ordinary close
 * behaviour when it later exits.
 *
 *   node tests/mcp-bridge/child-startup-failure-smoke.mjs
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
	} else {
		fail++;
		console.log(`  ✗ ${label}${detail ? `\n      ${detail}` : ''}`);
	}
}

function bootBridge(stateDir, serverSource, key) {
	const serverPath = join(stateDir, `${key}-server.mjs`);
	writeFileSync(serverPath, serverSource);
	return new Promise((resolve, reject) => {
		const proc = spawn('node', [BRIDGE, '--command=node', `--args=${serverPath}`, `--server-key=${key}`, `--state-dir=${stateDir}`], { stdio: ['ignore', 'ignore', 'pipe'] });
		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const match = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (match) resolve({ proc, port: Number(match[1]) });
		});
		setTimeout(() => reject(new Error(`bridge boot timed out: ${stderr}`)), 5000);
	});
}

/** Send lines, then collect everything until the socket closes. */
function exchange(port, lines) {
	return new Promise((resolve, reject) => {
		const socket = connectBridge(port, () => {
			for (const line of lines) socket.write(line + '\n');
		});
		let buf = '';
		socket.on('data', d => { buf += d.toString('utf8'); });
		socket.on('close', () => resolve(buf));
		socket.on('error', reject);
		setTimeout(() => { socket.destroy(); resolve(buf); }, 5000);
	});
}

const initialize = id => JSON.stringify({ jsonrpc: '2.0', id, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 't', version: '1' } } });

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-startup-failure-'));
	trackBridgeState(stateDir);
	const bridges = [];
	try {
		console.log('\n[1] a child that dies before answering is reported with its real error');
		const crashing = await bootBridge(
			stateDir,
			"process.stderr.write('Error: Cannot find module /nope/dist/index.js\\n');\nprocess.exit(1);\n",
			'crash'
		);
		bridges.push(crashing.proc);
		const raw = await exchange(crashing.port, [initialize(7)]);
		const frames = raw.split('\n').filter(Boolean).map(l => { try { return JSON.parse(l); } catch { return null; } });
		const error = frames.find(f => f && f.error);
		assert('client receives a JSON-RPC error frame', Boolean(error), `raw: ${JSON.stringify(raw)}`);
		if (error) {
			assert('the error echoes the request id', error.id === 7, `id=${JSON.stringify(error.id)}`);
			assert('the error names a startup exit with code 1', /exited during startup \(code=1\)/.test(error.error.message), error.error.message);
			assert('the error carries the child stderr', error.error.message.includes('Cannot find module /nope/dist/index.js'), error.error.message);
		}

		console.log('\n[2] a child that already answered keeps the ordinary close');
		const healthy = await bootBridge(
			stateDir,
			"process.stdin.on('data', d => {\n" +
			"  const m = JSON.parse(String(d).split('\\n')[0]);\n" +
			"  process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: m.id, result: {} }) + '\\n');\n" +
			"  process.stderr.write('shutting down\\n');\n" +
			"  setTimeout(() => process.exit(1), 50);\n" +
			"});\n",
			'healthy'
		);
		bridges.push(healthy.proc);
		const raw2 = await exchange(healthy.port, [initialize(9)]);
		const frames2 = raw2.split('\n').filter(Boolean).map(l => JSON.parse(l));
		assert('the child answer is delivered', frames2.length >= 1 && frames2[0].id === 9 && 'result' in frames2[0], raw2);
		assert('no startup error is fabricated after an answer', !frames2.some(f => f.error), raw2);
	} finally {
		for (const proc of bridges) proc.kill('SIGTERM');
		rmSync(stateDir, { recursive: true, force: true });
	}
	console.log(`\nchild-startup-failure smoke: ${pass} passed, ${fail} failed`);
	process.exit(fail > 0 ? 1 : 0);
}

run().catch(error => {
	console.error(error);
	process.exit(1);
});
