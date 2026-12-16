#!/usr/bin/env node
/**
 * Smoke test for npx package resolution in the MCP bridge.
 *
 * Concurrent `npx -y <pkg>` invocations serialize on npm cache and registry
 * resolution, so a bridge configured with `--command=npx` resolves the
 * package to its JS bin once and spawns upstreams as `node <file>`. A fake
 * `npx` below logs every invocation, supports the `-p <spec> <cmd...>`
 * resolution mode by putting a fake node_modules/.bin on PATH, and otherwise
 * runs the fake server itself (marking it as launched via npx).
 *
 * Asserts:
 *
 *  1. After N concurrent clients, npx ran exactly once (for resolution), and
 *     every upstream — client and warm — ran via node with the resolved file
 *     and the configured server args.
 *  2. When resolution fails, the bridge stays up and clients still get a
 *     working upstream through the npx fallback.
 *
 *   node tests/mcp-bridge/npx-resolution-smoke.mjs
 */
import { spawn } from 'child_process';
import net from 'net';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, symlinkSync, writeFileSync } from 'fs';
import os from 'os';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');
const CLIENTS = 6;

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

// Fake MCP server: logs each start, answers `initialize`, and reports how it
// was launched via tools/call.
const FAKE_SERVER = `
import { appendFileSync } from 'fs';
const info = { pid: process.pid, script: process.argv[1], args: process.argv.slice(2), viaNpx: process.env.FAKE_VIA_NPX === '1' };
appendFileSync(process.env.FAKE_SERVER_LOG, JSON.stringify(info) + '\\n');
let buf = '';
process.stdin.on('data', chunk => {
  buf += chunk.toString('utf8');
  let nl;
  while ((nl = buf.indexOf('\\n')) !== -1) {
    const line = buf.slice(0, nl);
    buf = buf.slice(nl + 1);
    let msg;
    try { msg = JSON.parse(line); } catch { continue; }
    if (msg.id === undefined || msg.id === null) continue;
    const result = msg.method === 'initialize'
      ? { protocolVersion: '2024-11-05', capabilities: {}, serverInfo: { name: 'fake-mcp', version: '1.0.0' } }
      : info;
    process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: msg.id, result }) + '\\n');
  }
});
setInterval(() => {}, 1 << 30);
`;

// Fake npx: logs argv, then either resolves (-p <spec> <cmd...>) with a fake
// node_modules/.bin on PATH, or runs the fake server as npx would.
function fakeNpx(root) {
	return `#!${process.execPath}
const { spawn } = require('child_process');
const { appendFileSync } = require('fs');
const path = require('path');
const argv = process.argv.slice(2);
appendFileSync(${JSON.stringify(join(root, 'npx.log'))}, JSON.stringify(argv) + '\\n');
let i = 0;
while (argv[i] === '-y' || argv[i] === '--yes') i++;
const run = (cmd, args, env) => {
  const child = spawn(cmd, args, { env, stdio: 'inherit' });
  child.on('exit', code => process.exit(code ?? 1));
};
if (argv[i] === '-p') {
  if (process.env.FAKE_NPX_RESOLVE_FAIL === '1') {
    process.stderr.write('fake npx: resolution disabled\\n');
    process.exit(1);
  }
  const bin = ${JSON.stringify(join(root, 'cache', 'node_modules', '.bin'))};
  // A little latency so clients connect while resolution is pending.
  setTimeout(() => run(argv[i + 2], argv.slice(i + 3), { ...process.env, PATH: bin + path.delimiter + process.env.PATH }), 300);
} else {
  const server = ${JSON.stringify(join(root, 'cache', 'node_modules', 'fake-mcp', 'dist', 'server.mjs'))};
  run(process.execPath, [server, ...argv.slice(i + 1)], { ...process.env, FAKE_VIA_NPX: '1' });
}
`;
}

function makeFixture() {
	// Real path: macOS tmpdir is a /var -> /private/var symlink.
	const root = realpathSync(mkdtempSync(join(os.tmpdir(), 'mcp-bridge-npx-')));
	trackBridgeState(join(root, 'state'));
	const pkg = join(root, 'cache', 'node_modules', 'fake-mcp');
	mkdirSync(join(pkg, 'dist'), { recursive: true });
	mkdirSync(join(root, 'cache', 'node_modules', '.bin'), { recursive: true });
	mkdirSync(join(root, 'bin'));
	mkdirSync(join(root, 'state'));
	writeFileSync(join(pkg, 'package.json'), JSON.stringify({ name: 'fake-mcp', version: '1.0.0', bin: { 'fake-mcp': 'dist/server.mjs' } }));
	writeFileSync(join(pkg, 'dist', 'server.mjs'), FAKE_SERVER);
	symlinkSync(join('..', 'fake-mcp', 'dist', 'server.mjs'), join(root, 'cache', 'node_modules', '.bin', 'fake-mcp'));
	writeFileSync(join(root, 'bin', 'npx'), fakeNpx(root));
	chmodSync(join(root, 'bin', 'npx'), 0o755);
	return { root, serverFile: realpathSync(join(pkg, 'dist', 'server.mjs')) };
}

function bootBridge(root, env = {}) {
	return new Promise((resolve, reject) => {
		const proc = spawn(process.execPath, [
			BRIDGE,
			`--command=${join(root, 'bin', 'npx')}`,
			'--args=-y,fake-mcp@1.0.0,--mode=test',
			'--server-key=npx-test',
			`--state-dir=${join(root, 'state')}`,
		], {
			env: { ...process.env, FAKE_SERVER_LOG: join(root, 'server.log'), ...env },
			stdio: ['ignore', 'ignore', 'pipe'],
		});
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

/** Initialize, then ask the upstream how it was launched. */
function session(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port);
		let buf = '';
		const timer = setTimeout(() => { sock.destroy(); reject(new Error(`session timed out; got ${JSON.stringify(buf)}`)); }, 15000);
		sock.on('connect', () => {
			sock.write(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2024-11-05', capabilities: {}, clientInfo: { name: 't', version: '1' } } }) + '\n');
		});
		sock.on('data', chunk => {
			buf += chunk.toString('utf8');
			let nl;
			while ((nl = buf.indexOf('\n')) !== -1) {
				const frame = JSON.parse(buf.slice(0, nl));
				buf = buf.slice(nl + 1);
				if (frame.id === 1) {
					sock.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');
					sock.write(JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'whoami' } }) + '\n');
				} else if (frame.id === 2) {
					clearTimeout(timer);
					sock.end();
					resolve(frame.result);
				}
			}
		});
		sock.on('error', error => { clearTimeout(timer); reject(error); });
	});
}

const readLines = file => existsSync(file)
	? readFileSync(file, 'utf8').split('\n').filter(Boolean).map(line => JSON.parse(line))
	: [];

async function run() {
	console.log(`[1] ${CLIENTS} concurrent clients share one npx resolution`);
	{
		const { root, serverFile } = makeFixture();
		let bridge;
		try {
			bridge = await bootBridge(root);
			const results = await Promise.all(Array.from({ length: CLIENTS }, () => session(bridge.port)));
			await sleep(500); // Let warm servers finish starting.

			const npxCalls = readLines(join(root, 'npx.log'));
			assert('npx invoked exactly once', npxCalls.length === 1, JSON.stringify(npxCalls));
			assert('the one npx call is the resolution mode', npxCalls[0]?.includes('-p') && npxCalls[0]?.includes('fake-mcp@1.0.0'), JSON.stringify(npxCalls[0]));
			assert('every client got an upstream', results.length === CLIENTS && results.every(r => r && r.pid));
			assert('client upstreams ran via node with the resolved file',
				results.every(r => !r.viaNpx && r.script === serverFile), JSON.stringify(results));
			assert('server args after the package spec are kept',
				results.every(r => JSON.stringify(r.args) === '["--mode=test"]'), JSON.stringify(results.map(r => r.args)));
			const starts = readLines(join(root, 'server.log'));
			assert('every upstream start, warm ones included, used the resolved file',
				starts.length >= CLIENTS && starts.every(s => !s.viaNpx && s.script === serverFile), JSON.stringify(starts));
			assert('bridge logged the resolved path', bridge.stderr().includes(`resolved npx package to ${serverFile}`), bridge.stderr());
		} finally {
			if (bridge) bridge.proc.kill('SIGTERM');
			await sleep(200);
			rmSync(root, { recursive: true, force: true });
		}
	}

	console.log('[2] Failed resolution falls back to npx');
	{
		const { root, serverFile } = makeFixture();
		let bridge;
		try {
			bridge = await bootBridge(root, { FAKE_NPX_RESOLVE_FAIL: '1' });
			const results = await Promise.all([session(bridge.port), session(bridge.port)]);

			assert('clients got working upstreams', results.every(r => r && r.pid), JSON.stringify(results));
			assert('upstreams ran through npx', results.every(r => r.viaNpx && r.script === serverFile), JSON.stringify(results));
			assert('server args still reach the upstream', results.every(r => JSON.stringify(r.args) === '["--mode=test"]'));
			const npxCalls = readLines(join(root, 'npx.log'));
			assert('one resolution attempt, then npx spawns',
				npxCalls.filter(c => c.includes('-p')).length === 1 && npxCalls.filter(c => !c.includes('-p')).length >= 2,
				JSON.stringify(npxCalls));
			const failures = bridge.stderr().match(/npx package resolution failed/g) || [];
			assert('failure logged once', failures.length === 1, bridge.stderr());
			assert('bridge still running', bridge.proc.exitCode === null);
		} finally {
			if (bridge) bridge.proc.kill('SIGTERM');
			await sleep(200);
			rmSync(root, { recursive: true, force: true });
		}
	}

	if (fail > 0) {
		console.error(`\n${fail} assertion(s) failed; ${pass} passed.`);
		process.exit(1);
	}
	console.log(`\nAll npx-resolution smoke assertions passed (${pass}).`);
}

run().catch(error => {
	console.error(error);
	process.exit(1);
});
