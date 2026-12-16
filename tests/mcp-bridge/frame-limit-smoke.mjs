#!/usr/bin/env node
/**
 * Smoke test for the bridge's upstream message size limit.
 *
 * Boots the bridge with `--max-frame-bytes=1048576` against a fake MCP
 * server. Asserts:
 *
 *  1. Ordinary newline-delimited replies are forwarded unchanged.
 *  2. A child that writes a single line longer than the limit is cut off:
 *     the client connection closes after roughly the limit, not after the
 *     whole stream.
 *  3. The bridge keeps serving new clients afterwards.
 *
 *   node tests/mcp-bridge/frame-limit-smoke.mjs
 */
import { spawn } from 'child_process';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';
import { mkdtempSync, rmSync, writeFileSync } from 'fs';
import os from 'os';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');
const LIMIT = 1024 * 1024;
const STREAMED = 8 * LIMIT;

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

const SERVER_SOURCE =
	"let buf = '';\n" +
	"process.stdin.on('data', d => {\n" +
	"  buf += String(d);\n" +
	"  let i;\n" +
	"  while ((i = buf.indexOf('\\n')) !== -1) {\n" +
	"    const m = JSON.parse(buf.slice(0, i));\n" +
	"    buf = buf.slice(i + 1);\n" +
	"    if (m.method === 'big') {\n" +
	`      const chunk = 'A'.repeat(65536);\n` +
	`      let left = ${STREAMED};\n` +
	"      const pump = () => { while (left > 0) { left -= chunk.length; if (!process.stdout.write(chunk)) { process.stdout.once('drain', pump); return; } } };\n" +
	"      pump();\n" +
	"    } else if (m.id !== undefined) {\n" +
	"      process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: m.id, result: { ok: m.method } }) + '\\n');\n" +
	"    }\n" +
	"  }\n" +
	"});\n";

function bootBridge(stateDir, key) {
	const serverPath = join(stateDir, `${key}-server.mjs`);
	writeFileSync(serverPath, SERVER_SOURCE);
	return new Promise((resolve, reject) => {
		const proc = spawn('node', [BRIDGE, '--command=node', `--args=${serverPath}`, `--server-key=${key}`, `--state-dir=${stateDir}`, '--warm=0', `--max-frame-bytes=${LIMIT}`], { stdio: ['ignore', 'ignore', 'pipe'] });
		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const match = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (match) resolve({ proc, port: Number(match[1]), stderr: () => stderr });
		});
		setTimeout(() => reject(new Error(`bridge boot timed out: ${stderr}`)), 5000);
	});
}

/** Send lines, then count bytes until the socket closes or the wait ends. */
function exchange(port, lines, waitMs = 4000) {
	return new Promise((resolve, reject) => {
		const socket = connectBridge(port, () => {
			for (const line of lines) socket.write(line + '\n');
		});
		let bytes = 0;
		let text = '';
		let closed = false;
		socket.on('data', d => {
			bytes += d.length;
			if (text.length < 4096) text += d.toString('utf8').slice(0, 4096);
		});
		socket.on('close', () => { closed = true; resolve({ bytes, text, closed }); });
		socket.on('error', reject);
		setTimeout(() => { socket.destroy(); resolve({ bytes, text, closed }); }, waitMs);
	});
}

const frame = (id, method) => JSON.stringify({ jsonrpc: '2.0', id, method, params: {} });

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-frame-limit-'));
	trackBridgeState(stateDir);
	let bridge = null;
	try {
		bridge = await bootBridge(stateDir, 'frame-limit');

		console.log('\n[1] ordinary replies are forwarded');
		const small = await exchange(bridge.port, [frame(1, 'initialize'), frame(2, 'ping')], 1000);
		const lines = small.text.split('\n').filter(Boolean).map(l => JSON.parse(l));
		assert('both replies arrive intact', lines.length === 2 && lines[0].id === 1 && lines[1].result.ok === 'ping', small.text);

		console.log('\n[2] an oversized upstream line closes the connection near the limit');
		const big = await exchange(bridge.port, [frame(1, 'initialize'), frame(2, 'big')]);
		assert('the client connection is closed by the bridge', big.closed, `bytes=${big.bytes}`);
		assert('far less than the streamed output is forwarded', big.bytes < 2 * LIMIT, `bytes=${big.bytes} of ${STREAMED}`);
		assert('the bridge logs the limit', /exceeded 1048576 bytes/.test(bridge.stderr()), bridge.stderr());

		console.log('\n[3] the bridge keeps serving new clients');
		const after = await exchange(bridge.port, [frame(5, 'initialize')], 1000);
		assert('a new client is answered', /"id":5/.test(after.text), after.text);
	} finally {
		if (bridge) bridge.proc.kill('SIGTERM');
		rmSync(stateDir, { recursive: true, force: true });
	}
	console.log(`\nframe-limit smoke: ${pass} passed, ${fail} failed`);
	process.exit(fail > 0 ? 1 : 0);
}

run().catch(error => {
	console.error(error);
	process.exit(1);
});
