#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge's process-level inactivity exit.
 *
 * Callers find a bridge by a key that includes the credential fingerprint, so
 * a rotated credential leaves the previous bridge unreachable. The bridge
 * retires itself after `--exit-idle` seconds with no client. Asserts:
 *
 *  1. A bridge that never receives a client exits on its own.
 *  2. A connected client keeps the bridge alive past the window, and the
 *     window restarts once that client disconnects.
 *  3. `--exit-idle=0` disables the exit.
 *
 *   node tests/mcp-bridge/exit-idle-smoke.mjs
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

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

function bootBridge(stateDir, exitIdle) {
	const fake = join(stateDir, 'fake-server.mjs');
	writeFileSync(fake, "process.stdin.resume();\nsetInterval(() => {}, 60000);\n");
	const args = [BRIDGE, '--command=node', `--args=${fake}`, '--server-key=test', `--state-dir=${stateDir}`, `--exit-idle=${exitIdle}`];

	return new Promise((resolve, reject) => {
		const proc = spawn('node', args, { stdio: ['ignore', 'ignore', 'pipe'] });
		const bridge = { proc, port: 0, exitedAt: 0, exitCode: null };
		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const port = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (port && !bridge.port) {
				bridge.port = Number(port[1]);
				bridge.startedAt = Date.now();
				resolve(bridge);
			}
		});
		proc.on('exit', code => {
			bridge.exitedAt = Date.now();
			bridge.exitCode = code;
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

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'intelligence-exit-idle-'));
	trackBridgeState(stateDir);
	const bridges = [];
	try {
		console.log('[1] a bridge with no client exits after the window');
		const idle = await bootBridge(stateDir, 1);
		bridges.push(idle);
		await sleep(2500);
		assert('bridge exited', idle.exitedAt > 0);
		assert('exit is clean (code 0)', idle.exitCode === 0, `code ${idle.exitCode}`);

		console.log('\n[2] a connected client holds the bridge; disconnect restarts the window');
		const held = await bootBridge(stateDir, 1);
		bridges.push(held);
		const client = await openClient(held.port);
		await sleep(2500);
		assert('bridge alive while a client is connected', held.exitedAt === 0);
		const closedAt = Date.now();
		client.destroy();
		await sleep(2500);
		assert('bridge exited after the client left', held.exitedAt > 0);
		assert('window measured from the disconnect', held.exitedAt - closedAt >= 900, `${held.exitedAt - closedAt}ms`);

		console.log('\n[3] --exit-idle=0 disables the exit');
		const kept = await bootBridge(stateDir, 0);
		bridges.push(kept);
		await sleep(2000);
		assert('bridge still alive', kept.exitedAt === 0);
	} finally {
		for (const b of bridges) {
			if (!b.exitedAt) b.proc.kill('SIGTERM');
		}
		rmSync(stateDir, { recursive: true, force: true });
	}

	console.log(`\nExit-idle smoke: ${pass} passed, ${fail} failed`);
	process.exit(fail > 0 ? 1 : 0);
}

run().catch(err => {
	console.error(err);
	process.exit(1);
});
