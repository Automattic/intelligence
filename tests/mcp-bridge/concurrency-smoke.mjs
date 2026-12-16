#!/usr/bin/env node
/**
 * Smoke test for the MCP bridge's per-client MCP-server model
 *.
 *
 * Boots the bridge against a fake MCP server that echoes its own PID
 * back as the response to any inbound request. Opens N concurrent
 * clients, sends one request each, and asserts:
 *
 *  1. Every client gets a response (no client is starved by another's
 *     traffic).
 *  2. Each client sees a distinct PID — confirming each connection
 *     spawned its own upstream MCP server, not a shared one.
 *  3. When a client disconnects, its child MCP process exits (no
 *     orphan accumulation).
 *  4. The concurrency cap rejects the (cap+1)th client with the
 *     busy-rejection JSON-RPC error frame, but the first `cap` clients
 *     all succeed.
 *
 *   node tests/mcp-bridge/concurrency-smoke.mjs
 *
 * Pure-Node, no test framework. Mirrors the lightweight smoke style
 * of busy-rejection-smoke.mjs.
 */
import { spawn, execSync } from 'child_process';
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
 * Fake MCP server that responds to any inbound JSON-RPC request with
 * `{ jsonrpc: "2.0", id: <inbound-id>, result: { pid: <its own pid>, ppid: <parent pid> } }`.
 * Lets us verify each client got its own dedicated child process and
 * test orphan cleanup via the parent chain.
 */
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
	"    process.stdout.write(JSON.stringify({\n" +
	"      jsonrpc: '2.0',\n" +
	"      id: msg.id ?? null,\n" +
	"      result: { pid: process.pid, ppid: process.ppid }\n" +
	"    }) + '\\n');\n" +
	"  }\n" +
	"});\n" +
	"setInterval(() => {}, 60000);\n";

/**
 * Fake MCP server that ALSO spawns a sibling daemon (a sleeping `node`
 * process) within its own process group, then reports both PIDs back to
 * the client. The sibling has no stdio relationship with the bridge —
 * it only stays alive because it shares the process group of the child
 * the bridge spawned. If the bridge tears down properly via the
 * detached/process-group strategy, both processes die. If not, the
 * sibling outlives the disconnect (orphan).
 *
 * This simulates the failure mode npx exhibits: the bridge spawns
 * `npx -y <pkg>`, npx forks a `node mcp-server.js` and exits, leaving
 * the actual server alive but orphaned from npx's PID.
 */
const FAKE_MCP_SERVER_WITH_SIBLING_SOURCE =
	"import { spawn } from 'child_process';\n" +
	"// Spawn a sleeping sibling. NOT detached — we want it in the same\n" +
	"// process group so the bridge's group-kill catches it. unref() lets\n" +
	"// this process exit independently, but for the test the sibling is\n" +
	"// only torn down when the group dies.\n" +
	"const sibling = spawn(process.argv[0], ['-e', 'setInterval(() => {}, 60000)'], {\n" +
	"  stdio: 'ignore',\n" +
	"});\n" +
	"sibling.unref();\n" +
	"const siblingPid = sibling.pid;\n" +
	"\n" +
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
	"      result: { pid: process.pid, sibling: siblingPid }\n" +
	"    }) + '\\n');\n" +
	"  }\n" +
	"});\n" +
	"setInterval(() => {}, 60000);\n";

function bootBridge(stateDir, opts = {}) {
	const fakeServerName = opts.withSibling
		? 'fake-mcp-server-with-sibling.mjs'
		: 'fake-mcp-server.mjs';
	const fakeServerSource = opts.withSibling
		? FAKE_MCP_SERVER_WITH_SIBLING_SOURCE
		: FAKE_MCP_SERVER_SOURCE;
	const fakeServerPath = join(stateDir, fakeServerName);
	writeFileSync(fakeServerPath, fakeServerSource);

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
	// The cap+1 test pins the immediate-refusal frame; queueing is covered
	// by admission-queue-smoke.mjs.
	bridgeArgs.push(`--admission-wait=${opts.admissionWait ?? 0}`);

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

/**
 * Returns true if a Unix process with `pid` is currently running.
 * Uses `kill -0` semantics via Node's process.kill(pid, 0).
 */
function isAlive(pid) {
	try {
		process.kill(pid, 0);
		return true;
	} catch (e) {
		return false;
	}
}

async function run() {
	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-conc-'));
	trackBridgeState(stateDir);
	let bridge;

	try {
		// --- Test 1 & 2: N concurrent clients each get their own MCP server.
		console.log('[1] N concurrent clients each get a distinct upstream MCP server PID');
		bridge = await bootBridge(stateDir, { maxClients: 4 });
		console.log(`bridge ready on port ${bridge.port} (max-clients=4)`);

		const N = 3;
		const clients = [];
		for (let i = 0; i < N; i++) {
			clients.push(await openClient(bridge.port));
		}

		// Send one request per client, in parallel, and await responses.
		const responses = await Promise.all(
			clients.map(async (sock, i) => {
				const requestId = `client-${i}`;
				sock.write(JSON.stringify({ jsonrpc: '2.0', id: requestId, method: 'whoami' }) + '\n');
				const raw = await readOneFrame(sock);
				return { requestId, raw, parsed: JSON.parse(raw) };
			})
		);

		assert(`${N} concurrent clients each got a response`, responses.length === N);
		for (const { requestId, parsed } of responses) {
			assert(
				`response.id matches request id (${requestId})`,
				parsed.id === requestId,
				`got id=${JSON.stringify(parsed.id)}`
			);
			assert(
				`response carries a numeric PID`,
				parsed.result && typeof parsed.result.pid === 'number',
				`got result=${JSON.stringify(parsed.result)}`
			);
		}

		const pids = responses.map(r => r.parsed.result.pid);
		const uniquePids = new Set(pids);
		assert(
			`all ${N} clients got distinct upstream PIDs (per-client MCP server)`,
			uniquePids.size === N,
			`pids=${JSON.stringify(pids)}`
		);

		// --- Test 3: child process dies when its client disconnects.
		console.log('\n[2] child MCP process exits when its client disconnects');
		const targetPid = pids[0];
		assert(`child PID ${targetPid} is alive before disconnect`, isAlive(targetPid));
		clients[0].end();
		await waitForClose(clients[0]);
		// Give the bridge's SIGTERM a moment to land and the child to exit.
		await new Promise(r => setTimeout(r, 500));
		assert(`child PID ${targetPid} is dead after client disconnect`, !isAlive(targetPid));

		// Sibling children stay alive — disconnecting one client must not
		// affect the others.
		assert(`sibling child PID ${pids[1]} still alive`, isAlive(pids[1]));
		assert(`sibling child PID ${pids[2]} still alive`, isAlive(pids[2]));

		// Cleanup remaining clients.
		for (let i = 1; i < N; i++) clients[i].end();

		// Tear down this bridge before the next subtest boots a fresh one.
		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 4: cap+1 client gets the busy-rejection error frame.
		console.log('\n[3] cap+1 client is rejected with JSON-RPC error frame');
		bridge = await bootBridge(stateDir, { maxClients: 2 });
		console.log(`bridge ready on port ${bridge.port} (max-clients=2)`);

		const ok1 = await openClient(bridge.port);
		const ok2 = await openClient(bridge.port);
		ok1.write(JSON.stringify({ jsonrpc: '2.0', id: 'ok1', method: 'whoami' }) + '\n');
		ok2.write(JSON.stringify({ jsonrpc: '2.0', id: 'ok2', method: 'whoami' }) + '\n');
		const ok1Resp = JSON.parse(await readOneFrame(ok1));
		const ok2Resp = JSON.parse(await readOneFrame(ok2));
		assert('first client at cap got success response', ok1Resp.result && ok1Resp.result.pid > 0);
		assert('second client at cap got success response', ok2Resp.result && ok2Resp.result.pid > 0);

		const overflow = await openClient(bridge.port);
		overflow.write(JSON.stringify({ jsonrpc: '2.0', id: 'overflow', method: 'whoami' }) + '\n');
		const overflowResp = JSON.parse(await readOneFrame(overflow));
		assert('overflow client got jsonrpc 2.0 error', overflowResp.jsonrpc === '2.0');
		assert('overflow client error.code is -32000', overflowResp.error && overflowResp.error.code === -32000);
		assert('overflow client id matches request', overflowResp.id === 'overflow');
		assert('overflow client error.message mentions concurrency', overflowResp.error && /concurrency|limit/i.test(overflowResp.error.message), `got message=${JSON.stringify(overflowResp.error && overflowResp.error.message)}`);
		await waitForClose(overflow);
		assert('overflow socket closes cleanly', true);

		// Disconnect ok1, then assert a new client can take its slot.
		ok1.end();
		await waitForClose(ok1);
		await new Promise(r => setTimeout(r, 200));

		const replacement = await openClient(bridge.port);
		replacement.write(JSON.stringify({ jsonrpc: '2.0', id: 'replacement', method: 'whoami' }) + '\n');
		const replacementResp = JSON.parse(await readOneFrame(replacement));
		assert('new client takes the freed slot once below cap',
			replacementResp.result && replacementResp.result.pid > 0,
			`got=${JSON.stringify(replacementResp)}`);

		ok2.end();
		replacement.end();

		// Tear down the cap-test bridge before booting the orphan test.
		bridge.proc.kill('SIGTERM');
		await new Promise(r => bridge.proc.once('exit', r));
		bridge = null;

		// --- Test 5: process-group cleanup catches sibling/grandchild
		// processes too, not just the direct child PID. This guards
		// against the npx-orphan failure mode where killing the bridge's
		// direct child leaves real-MCP grandchildren alive under PID 1.
		console.log('\n[4] disconnect kills the entire child process group (no orphans)');
		bridge = await bootBridge(stateDir, { maxClients: 2, withSibling: true });
		console.log(`bridge ready on port ${bridge.port} (with-sibling=true)`);

		const sibClient = await openClient(bridge.port);
		sibClient.write(JSON.stringify({ jsonrpc: '2.0', id: 'sib', method: 'whoami' }) + '\n');
		const sibResp = JSON.parse(await readOneFrame(sibClient));
		const childPid = sibResp.result.pid;
		const siblingPid = sibResp.result.sibling;

		assert(`fake server reported child PID ${childPid}`, typeof childPid === 'number');
		assert(`fake server reported sibling PID ${siblingPid}`, typeof siblingPid === 'number');
		assert('child and sibling are distinct PIDs', childPid !== siblingPid);
		assert(`child PID ${childPid} alive before disconnect`, isAlive(childPid));
		assert(`sibling PID ${siblingPid} alive before disconnect`, isAlive(siblingPid));

		sibClient.end();
		await waitForClose(sibClient);
		// Allow time for SIGTERM (and hard-kill timer at 1000ms) to land.
		await new Promise(r => setTimeout(r, 1500));

		assert(`child PID ${childPid} dead after disconnect`, !isAlive(childPid));
		assert(`sibling PID ${siblingPid} dead after disconnect (process-group cleanup)`, !isAlive(siblingPid));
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
