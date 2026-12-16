#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge warm pool.
 *
 * Starting an upstream MCP server and completing its handshake costs seconds
 * (npx resolution, remote initialization). The bridge keeps `--warm` servers
 * initialized ahead of demand so a client's `initialize` is answered from the
 * cached result. The fake upstream below takes 1.5s to answer `initialize`.
 * Asserts:
 *
 *  1. The first client pays the cold start; the next client is answered
 *     immediately with its own request id.
 *  2. A warm server is fully usable afterwards, and received exactly one
 *     `notifications/initialized` (the client's copy is not replayed).
 *  3. A client whose `initialize` params differ from the template gets an
 *     on-demand server and its own handshake.
 *  4. `--warm=0` spawns on demand only.
 *  5. Stopping the bridge leaves no upstream process behind, including
 *     servers that were still warming.
 *  6. A client that disconnects cleanly returns its upstream to the pool, so
 *     back-to-back sessions beyond the warm target are all immediate.
 *  7. An upstream released with a request in flight, or after a
 *     cancellation, is killed rather than handed to the next client.
 *
 *   node tests/mcp-bridge/warm-pool-smoke.mjs
 */
import { spawn } from 'child_process';
import net from 'net';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';
import { mkdtempSync, readdirSync, rmSync, writeFileSync } from 'fs';
import os from 'os';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');
const INIT_DELAY_MS = 1500;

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

// Fake upstream: answers `initialize` after INIT_DELAY_MS, counts
// `notifications/initialized`, reports its pid and count via tools/call, and
// records its pid in the state dir while alive.
const FAKE_SERVER = `
import { writeFileSync, unlinkSync } from 'fs';
import { join } from 'path';
const marker = join(process.argv[2], 'alive-' + process.pid);
writeFileSync(marker, '');
const drop = () => { try { unlinkSync(marker); } catch {} };
process.on('exit', drop);
process.on('SIGTERM', () => process.exit(0));
let initialized = 0;
let buffer = '';
const reply = (id, result) => process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id, result }) + '\\n');
process.stdin.on('data', chunk => {
	buffer += chunk;
	let newline;
	while ((newline = buffer.indexOf('\\n')) !== -1) {
		const message = JSON.parse(buffer.slice(0, newline));
		buffer = buffer.slice(newline + 1);
		if (message.method === 'initialize') {
			setTimeout(() => reply(message.id, { protocolVersion: '2025-06-18', capabilities: {}, serverInfo: { name: 'fake', version: '1' } }), ${INIT_DELAY_MS});
		} else if (message.method === 'notifications/initialized') {
			initialized++;
		} else if (message.method === 'tools/call') {
			reply(message.id, { pid: process.pid, initialized });
		} else if (message.method === 'slow/never') {
			// Never answers: the request stays in flight.
		}
	}
});
`;

function bootBridge(stateDir, warm, extra = []) {
	const fake = join(stateDir, 'fake-server.mjs');
	writeFileSync(fake, FAKE_SERVER);
	const args = [BRIDGE, '--command=node', `--args=${fake},${stateDir}`, '--server-key=test', `--state-dir=${stateDir}`, ...extra];
	if (warm !== undefined) args.push(`--warm=${warm}`);

	return new Promise((resolve, reject) => {
		const proc = spawn('node', args, { stdio: ['ignore', 'ignore', 'pipe'] });
		const bridge = { proc, port: 0, exited: false };
		let stderr = '';
		proc.stderr.on('data', d => {
			stderr += d.toString();
			const port = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (port && !bridge.port) {
				bridge.port = Number(port[1]);
				resolve(bridge);
			}
		});
		proc.on('exit', () => {
			bridge.exited = true;
		});
		setTimeout(() => reject(new Error(`bridge boot timed out: ${stderr}`)), 5000);
	});
}

/** Run one MCP session: initialize, initialized, tools/call. */
function session(port, clientName = 'smoke') {
	return new Promise((resolve, reject) => {
		const startedAt = Date.now();
		const out = { initMs: 0, initId: null, call: null };
		const sock = connectBridge(port);
		const send = message => sock.write(JSON.stringify(message) + '\n');
		let buffer = '';
		sock.on('data', chunk => {
			buffer += chunk;
			let newline;
			while ((newline = buffer.indexOf('\n')) !== -1) {
				const message = JSON.parse(buffer.slice(0, newline));
				buffer = buffer.slice(newline + 1);
				if (message.id === 41) {
					out.initMs = Date.now() - startedAt;
					out.initId = message.id;
					send({ jsonrpc: '2.0', method: 'notifications/initialized' });
					send({ jsonrpc: '2.0', id: 42, method: 'tools/call', params: { name: 'probe', arguments: {} } });
				} else if (message.id === 42) {
					out.call = message.result;
					sock.destroy();
					resolve(out);
				}
			}
		});
		sock.on('error', reject);
		send({ jsonrpc: '2.0', id: 41, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: clientName, version: '1' } } });
		setTimeout(() => reject(new Error('session timed out')), 10000);
	});
}

/**
 * Initialize, report the upstream pid, then leave in a given state:
 * 'clean' closes with nothing outstanding, 'pending' closes with a request
 * in flight, 'cancelled' cancels that request before closing.
 */
function releasingSession(port, leave) {
	return new Promise((resolve, reject) => {
		const startedAt = Date.now();
		const out = { initMs: 0, pid: 0 };
		const sock = connectBridge(port);
		const send = message => sock.write(JSON.stringify(message) + '\n');
		let buffer = '';
		sock.on('data', chunk => {
			buffer += chunk;
			let newline;
			while ((newline = buffer.indexOf('\n')) !== -1) {
				const message = JSON.parse(buffer.slice(0, newline));
				buffer = buffer.slice(newline + 1);
				if (message.id === 41) {
					out.initMs = Date.now() - startedAt;
					send({ jsonrpc: '2.0', method: 'notifications/initialized' });
					send({ jsonrpc: '2.0', id: 42, method: 'tools/call', params: { name: 'probe', arguments: {} } });
				} else if (message.id === 42) {
					out.pid = message.result.pid;
					if (leave !== 'clean') send({ jsonrpc: '2.0', id: 43, method: 'slow/never' });
					if (leave === 'cancelled') send({ jsonrpc: '2.0', method: 'notifications/cancelled', params: { requestId: 43 } });
					setTimeout(() => {
						sock.end();
						resolve(out);
					}, 50);
				}
			}
		});
		sock.on('error', reject);
		send({ jsonrpc: '2.0', id: 41, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'smoke', version: '1' } } });
		setTimeout(() => reject(new Error('session timed out')), 10000);
	});
}

const pidAlive = pid => {
	try {
		process.kill(pid, 0);
		return true;
	} catch {
		return false;
	}
};

// Each fake upstream leaves a pid marker; count the ones whose process lives.
// (A SIGKILLed upstream cannot remove its own marker.)
const aliveUpstreams = stateDir => readdirSync(stateDir)
	.filter(f => f.startsWith('alive-'))
	.filter(f => {
		try {
			process.kill(Number(f.slice('alive-'.length)), 0);
			return true;
		} catch {
			return false;
		}
	}).length;

async function stop(bridge) {
	if (!bridge.exited) bridge.proc.kill('SIGTERM');
	for (let i = 0; i < 40 && !bridge.exited; i++) await sleep(50);
	await sleep(300);
}

async function run() {
	const dirs = [];
	const bridges = [];
	const tempDir = () => {
		const dir = mkdtempSync(join(os.tmpdir(), 'intelligence-warm-pool-'));
		trackBridgeState(dir);
		dirs.push(dir);
		return dir;
	};
	try {
		console.log('[1] the first client is cold; the next is answered from the pool');
		const dir = tempDir();
		const bridge = await bootBridge(dir);
		bridges.push(bridge);
		const cold = await session(bridge.port);
		assert('cold handshake waits for the upstream', cold.initMs >= INIT_DELAY_MS - 50, `${cold.initMs}ms`);
		await sleep(INIT_DELAY_MS + 500);
		const warm = await session(bridge.port);
		assert('warm handshake is immediate', warm.initMs < 300, `${warm.initMs}ms`);
		assert('warm reply carries the client request id', warm.initId === 41);

		console.log('\n[2] a warm server is usable and saw one initialized notification');
		assert('tools/call answered by the warm server', Boolean(warm.call && warm.call.pid));
		assert('warm server received exactly one notifications/initialized', warm.call && warm.call.initialized === 1, JSON.stringify(warm.call));
		assert('cold server received exactly one notifications/initialized', cold.call && cold.call.initialized === 1, JSON.stringify(cold.call));
		assert('each session gets its own upstream', cold.call.pid !== warm.call.pid);

		console.log('\n[3] different initialize params spawn on demand');
		const other = await session(bridge.port, 'another-client');
		assert('mismatched handshake waits for its own upstream', other.initMs >= INIT_DELAY_MS - 50, `${other.initMs}ms`);
		assert('on-demand server received one notifications/initialized', other.call && other.call.initialized === 1, JSON.stringify(other.call));

		console.log('\n[5] stopping the bridge leaves no upstream behind');
		await sleep(INIT_DELAY_MS + 500);
		await session(bridge.port);
		assert('pool upstreams are running before shutdown', aliveUpstreams(dir) >= 3, `${aliveUpstreams(dir)} alive`);
		await stop(bridge);
		assert('no upstream survives shutdown', aliveUpstreams(dir) === 0, `${aliveUpstreams(dir)} alive`);

		console.log('\n[6] a cleanly released upstream returns to the pool');
		const recycleDir = tempDir();
		const recycler = await bootBridge(recycleDir, 1);
		bridges.push(recycler);
		const first = await releasingSession(recycler.port, 'clean');
		await sleep(INIT_DELAY_MS + 500);
		const seen = new Set([first.pid]);
		const quick = [];
		for (let i = 0; i < 4; i++) {
			const next = await releasingSession(recycler.port, 'clean');
			await sleep(100);
			quick.push(next.initMs);
			seen.add(next.pid);
		}
		assert('back-to-back sessions beyond the warm target are immediate', quick.every(ms => ms < 300), JSON.stringify(quick));
		assert('sessions reuse released upstreams instead of spawning', seen.size <= 2, `${seen.size} distinct upstreams`);

		console.log('\n[7] an upstream released mid-request is not reused');
		const pending = await releasingSession(recycler.port, 'pending');
		const cancelled = await releasingSession(recycler.port, 'cancelled');
		await sleep(1500);
		assert('upstream with a request in flight is killed', !pidAlive(pending.pid), `pid ${pending.pid}`);
		assert('upstream with a cancelled request is killed', !pidAlive(cancelled.pid), `pid ${cancelled.pid}`);
		const after = await releasingSession(recycler.port, 'clean');
		assert('next session never gets a dirty upstream', after.pid !== pending.pid && after.pid !== cancelled.pid);

		console.log('\n[8] an aged-out warm server is replaced before a client needs it');
		const agingDir = tempDir();
		const aging = await bootBridge(agingDir, 1, ['--warm-max-age=3']);
		bridges.push(aging);
		await sleep(INIT_DELAY_MS + 500);
		const primer = await releasingSession(aging.port, 'clean');
		await sleep(3000 + INIT_DELAY_MS + 1000);
		const afterQuiet = await releasingSession(aging.port, 'clean');
		assert('a client after the max age gets an initialized server immediately', afterQuiet.initMs < 300, `${afterQuiet.initMs}ms`);
		assert('the aged-out server was retired', afterQuiet.pid !== primer.pid);

		console.log('\n[4] --warm=0 spawns on demand only');
		const coldDir = tempDir();
		const onDemand = await bootBridge(coldDir, 0);
		bridges.push(onDemand);
		await session(onDemand.port);
		await sleep(INIT_DELAY_MS + 500);
		const second = await session(onDemand.port);
		assert('second handshake still waits for the upstream', second.initMs >= INIT_DELAY_MS - 50, `${second.initMs}ms`);
		await sleep(300);
		assert('no idle upstream kept', aliveUpstreams(coldDir) === 0, `${aliveUpstreams(coldDir)} alive`);
	} finally {
		for (const b of bridges) await stop(b);
		for (const dir of dirs) rmSync(dir, { recursive: true, force: true });
	}

	console.log(`\nWarm-pool smoke: ${pass} passed, ${fail} failed`);
	process.exit(fail > 0 ? 1 : 0);
}

run().catch(err => {
	console.error(err);
	process.exit(1);
});
