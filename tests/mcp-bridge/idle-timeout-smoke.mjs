#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge's per-connection inactivity timeout
 *.
 *
 * Boots the bridge with a short `--idle-timeout` against a fake MCP
 * server that consumes stdin and never emits stdout. Asserts:
 *
 *  1. A connection that sends no traffic for longer than the idle
 *     window is closed by the bridge (force-close), and the upstream
 *     MCP child is torn down with it.
 *  2. A connection that keeps sending data within the idle window
 *     stays alive indefinitely (sliding-window reset, not fire-once).
 *  3. A connection that goes silent on the client side but still
 *     receives traffic from the upstream child stays alive — the
 *     watchdog resets on traffic in EITHER direction.
 *  4. `--idle-timeout=0` disables the watchdog entirely; a quiet
 *     connection survives well past what would otherwise trip it.
 *  5. After the watchdog closes a wedged client, its slot is freed
 *     for new connections (i.e. the timer correctly fires the same
 *     `detach()` chain everything else uses).
 *
 *   node tests/mcp-bridge/idle-timeout-smoke.mjs
 *
 * Pure-Node, no test framework. Mirrors busy-rejection-smoke.mjs and
 * concurrency-smoke.mjs.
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
 * Quiet fake MCP server: consumes stdin, never writes stdout. Reports
 * its PID once on a special tag-line so the test can verify cleanup.
 * The PID line goes to stderr (not stdout) so it doesn't reach the
 * bridge's TCP client and confuse any JSON-RPC parsing on the wire.
 */
const QUIET_FAKE_SERVER_SOURCE =
	"process.stderr.write('FAKE_PID:' + process.pid + '\\n');\n" +
	"process.stdin.resume();\n" +
	"process.stdin.on('data', () => {});\n" +
	"setInterval(() => {}, 60000);\n";

/**
 * Echo fake MCP server: responds to any inbound JSON-RPC frame with a
 * trivial result. Used for the chatty-keeps-alive test where we want
 * the bridge to forward responses back so we can verify the connection
 * stays open under load.
 */
const ECHO_FAKE_SERVER_SOURCE =
	"process.stderr.write('FAKE_PID:' + process.pid + '\\n');\n" +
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
	"    process.stdout.write(JSON.stringify({\n" +
	"      jsonrpc: '2.0',\n" +
	"      id: msg.id ?? null,\n" +
	"      result: { ok: true }\n" +
	"    }) + '\\n');\n" +
	"  }\n" +
	"});\n" +
	"setInterval(() => {}, 60000);\n";

/**
 * Server-driven fake: emits a stdout line every `intervalMs` regardless
 * of whether the client sends anything. Lets us verify the watchdog
 * resets on bridge→client traffic, not just client→bridge.
 */
function serverDrivenFakeSource(intervalMs) {
	return (
		"process.stderr.write('FAKE_PID:' + process.pid + '\\n');\n" +
		"process.stdin.resume();\n" +
		"process.stdin.on('data', () => {});\n" +
		"let n = 0;\n" +
		`setInterval(() => {\n` +
		`  process.stdout.write(JSON.stringify({ jsonrpc: '2.0', method: 'tick', params: { n: ++n } }) + '\\n');\n` +
		`}, ${intervalMs});\n`
	);
}

function bootBridge(stateDir, opts = {}) {
	const fakeServerName = `fake-${opts.fakeName || 'server'}.mjs`;
	const fakeServerPath = join(stateDir, fakeServerName);
	writeFileSync(fakeServerPath, opts.fakeSource || QUIET_FAKE_SERVER_SOURCE);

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
	if (opts.idleTimeout !== undefined) {
		bridgeArgs.push(`--idle-timeout=${opts.idleTimeout}`);
	}

	return new Promise((resolve, reject) => {
		const proc = spawn('node', bridgeArgs, { stdio: ['ignore', 'ignore', 'pipe'] });

		const childPids = [];
		let stderr = '';
		let resolved = false;
		proc.stderr.on('data', d => {
			const chunk = d.toString();
			stderr += chunk;
			// Capture all FAKE_PID lines as children spawn.
			const matches = chunk.matchAll(/FAKE_PID:(\d+)/g);
			for (const m of matches) childPids.push(Number(m[1]));
			const portMatch = stderr.match(/MCP bridge running on 127\.0\.0\.1:(\d+)/);
			if (portMatch && !resolved) {
				resolved = true;
				resolve({ proc, port: Number(portMatch[1]), childPids });
			}
		});

		proc.on('exit', code => {
			if (code !== null && code !== 0 && !resolved) reject(new Error(`bridge exited ${code}: ${stderr}`));
		});

		setTimeout(() => {
			if (!resolved) reject(new Error(`bridge boot timed out: ${stderr}`));
		}, 5000);
	});
}

function openClient(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port, () => resolve(sock));
		sock.on('error', reject);
	});
}

function waitForClose(socket, timeoutMs = 10000) {
	return new Promise((resolve, reject) => {
		if (socket.destroyed) return resolve();
		const timer = setTimeout(() => reject(new Error('socket did not close in time')), timeoutMs);
		socket.once('close', () => {
			clearTimeout(timer);
			resolve();
		});
	});
}

function isAlive(pid) {
	try {
		process.kill(pid, 0);
		return true;
	} catch {
		return false;
	}
}

/**
 * Wait for the next FAKE_PID line on the bridge proc's stderr.
 */
function nextChildPid(bridge, timeoutMs = 3000) {
	const start = Date.now();
	return new Promise((resolve, reject) => {
		const initialCount = bridge.childPids.length;
		const poll = () => {
			if (bridge.childPids.length > initialCount) {
				resolve(bridge.childPids[bridge.childPids.length - 1]);
				return;
			}
			if (Date.now() - start > timeoutMs) {
				reject(new Error('no new child PID observed in time'));
				return;
			}
			setTimeout(poll, 50);
		};
		poll();
	});
}

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-idle-'));
	trackBridgeState(stateDir);
	let bridge;

	try {
		// --- Test 1: silent client beyond the idle window is force-closed.
		console.log('[1] silent client past the idle window is force-closed and child dies');
		bridge = await bootBridge(stateDir, {
			idleTimeout: 1, // 1s window for snappy testing
			maxClients: 4,
			fakeName: 'quiet',
			fakeSource: QUIET_FAKE_SERVER_SOURCE,
		});
		console.log(`bridge ready on port ${bridge.port} (idle-timeout=1s)`);

		const silent = await openClient(bridge.port);
		const silentChildPid = await nextChildPid(bridge);
		assert(`bridge spawned child PID ${silentChildPid} for silent client`, typeof silentChildPid === 'number');
		assert(`silent child alive immediately after connect`, isAlive(silentChildPid));

		const silentStart = Date.now();
		await waitForClose(silent, 5000);
		const silentElapsed = Date.now() - silentStart;
		assert(
			`silent client closed by idle timer within ~1s of the configured 1s window`,
			silentElapsed >= 800 && silentElapsed < 2500,
			`elapsed=${silentElapsed}ms`
		);

		// Allow the SIGTERM/SIGKILL chain to land.
		await new Promise(r => setTimeout(r, 1500));
		assert(`silent child PID ${silentChildPid} is dead after force-close`, !isAlive(silentChildPid));

		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 2: chatty client survives well past the idle window.
		console.log('\n[2] client that keeps sending data within the window stays alive');
		bridge = await bootBridge(stateDir, {
			idleTimeout: 1,
			maxClients: 4,
			fakeName: 'echo',
			fakeSource: ECHO_FAKE_SERVER_SOURCE,
		});
		console.log(`bridge ready on port ${bridge.port} (idle-timeout=1s)`);

		const chatty = await openClient(bridge.port);
		const chattyChildPid = await nextChildPid(bridge);

		// Send a frame every 400ms for ~3s. Idle window is 1s so this
		// resets the timer well before it can fire.
		let chattyClosed = false;
		chatty.once('close', () => { chattyClosed = true; });
		const chattyStart = Date.now();
		for (let i = 0; i < 7; i++) {
			chatty.write(JSON.stringify({ jsonrpc: '2.0', id: i, method: 'noop' }) + '\n');
			await new Promise(r => setTimeout(r, 400));
		}
		const chattyElapsed = Date.now() - chattyStart;
		assert(`chatty client survived ${chattyElapsed}ms of activity (well past 1s idle window)`, !chattyClosed);
		assert(`chatty child PID ${chattyChildPid} still alive`, isAlive(chattyChildPid));

		// Use destroy() rather than end() — half-close lingers because the
		// bridge keeps streaming echo responses from the still-running
		// upstream child. destroy() closes both directions, matching how
		// a real PHP process disconnects on completion.
		chatty.destroy();
		await waitForClose(chatty);
		await new Promise(r => setTimeout(r, 500));
		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 3: server-driven traffic resets the watchdog from the
		// bridge→client direction. Client sends one frame and goes silent;
		// the upstream child emits a tick every 400ms; connection stays alive.
		console.log('\n[3] server-driven stdout resets the watchdog (long-running tool call)');
		bridge = await bootBridge(stateDir, {
			idleTimeout: 1,
			maxClients: 4,
			fakeName: 'serverdriven',
			fakeSource: serverDrivenFakeSource(400),
		});
		console.log(`bridge ready on port ${bridge.port} (idle-timeout=1s, server emits every 400ms)`);

		const longRun = await openClient(bridge.port);
		const longRunChildPid = await nextChildPid(bridge);
		// Drain inbound traffic so the OS doesn't backpressure.
		longRun.on('data', () => {});

		// Send one initial frame to start the conversation, then go silent.
		longRun.write(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'long-call' }) + '\n');

		let longRunClosed = false;
		longRun.once('close', () => { longRunClosed = true; });

		// Wait 3s — well past 3x the idle window. Without server-driven
		// reset, the watchdog would have fired after 1s.
		await new Promise(r => setTimeout(r, 3000));
		assert('long-running connection stayed alive across 3s of client silence', !longRunClosed);
		assert(`long-running child PID ${longRunChildPid} still alive`, isAlive(longRunChildPid));

		// destroy() closes both directions; end() would half-close and
		// the bridge's still-ticking server would keep the conn open.
		longRun.destroy();
		await waitForClose(longRun);
		await new Promise(r => setTimeout(r, 500));
		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 4: --idle-timeout=0 disables the watchdog entirely.
		console.log('\n[4] --idle-timeout=0 disables the watchdog (silent client survives)');
		bridge = await bootBridge(stateDir, {
			idleTimeout: 0,
			maxClients: 4,
			fakeName: 'quiet-disabled',
			fakeSource: QUIET_FAKE_SERVER_SOURCE,
		});
		console.log(`bridge ready on port ${bridge.port} (idle-timeout=0, disabled)`);

		const survivor = await openClient(bridge.port);
		const survivorChildPid = await nextChildPid(bridge);
		let survivorClosed = false;
		survivor.once('close', () => { survivorClosed = true; });

		// Wait 2.5s — would have tripped a 1s watchdog twice over.
		await new Promise(r => setTimeout(r, 2500));
		assert('silent client survives 2.5s when --idle-timeout=0', !survivorClosed);
		assert(`survivor child PID ${survivorChildPid} still alive`, isAlive(survivorChildPid));

		survivor.destroy();
		await waitForClose(survivor);
		await new Promise(r => setTimeout(r, 500));
		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 5: idle-killed slot is reusable for a new connection.
		console.log('\n[5] slot freed by idle timeout is immediately reusable');
		bridge = await bootBridge(stateDir, {
			idleTimeout: 1,
			maxClients: 1, // single slot — frees only via idle close
			fakeName: 'quiet-cap1',
			fakeSource: QUIET_FAKE_SERVER_SOURCE,
		});
		console.log(`bridge ready on port ${bridge.port} (idle-timeout=1s, max-clients=1)`);

		const wedge = await openClient(bridge.port);
		const wedgeChildPid = await nextChildPid(bridge);

		// Wait for the watchdog to free the slot.
		await waitForClose(wedge, 5000);
		await new Promise(r => setTimeout(r, 1500));
		assert(`wedged child PID ${wedgeChildPid} is dead after idle close`, !isAlive(wedgeChildPid));

		// Now open a new client. It should succeed (slot is free) and
		// get its own MCP server, not a busy-rejection.
		const replacement = await openClient(bridge.port);
		const replacementChildPid = await nextChildPid(bridge);
		assert(`replacement client got its own child PID ${replacementChildPid}`, typeof replacementChildPid === 'number');
		assert(`replacement child distinct from wedged child`, replacementChildPid !== wedgeChildPid);
		assert(`replacement child is alive`, isAlive(replacementChildPid));

		replacement.destroy();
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
