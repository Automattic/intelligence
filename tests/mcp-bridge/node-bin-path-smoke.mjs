#!/usr/bin/env node
/**
 * Smoke test for MCP bridge child PATH normalization.
 *
 * Reproduces the Studio failure where the bridge itself runs under an absolute
 * Node binary but PATH does not include that Node install's bin directory. In
 * that environment, bare upstream commands like `npx` fail with ENOENT unless
 * the bridge prepends dirname(process.execPath) to childEnv.PATH.
 *
 *   node tests/mcp-bridge/node-bin-path-smoke.mjs
 */
import { spawn } from 'child_process';
import net from 'net';
import { existsSync, mkdtempSync, rmSync } from 'fs';
import os from 'os';
import { delimiter, dirname, join } from 'path';
import { fileURLToPath } from 'url';
import { connectBridge, trackBridgeState } from './bridge-client.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const BRIDGE = join(__dirname, '..', '..', 'bin', 'mcp-bridge.mjs');
const NODE_BIN = dirname(process.execPath);
const NPX = join(NODE_BIN, process.platform === 'win32' ? 'npx.cmd' : 'npx');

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

function pathWithoutNodeBin() {
	return (process.env.PATH || '')
		.split(delimiter)
		.filter(Boolean)
		.filter(part => part !== NODE_BIN)
		.join(delimiter);
}

function bootBridge(stateDir) {
	return new Promise((resolve, reject) => {
		const proc = spawn(process.execPath, [
			BRIDGE,
			'--command=npx',
			'--args=--version',
			'--server-key=path-test',
			`--state-dir=${stateDir}`,
		], {
			env: {
				...process.env,
				PATH: pathWithoutNodeBin(),
			},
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

function readOneChunk(port) {
	return new Promise((resolve, reject) => {
		const sock = connectBridge(port);
		let buf = '';
		const timer = setTimeout(() => {
			sock.destroy();
			reject(new Error(`timeout waiting for npx output; got ${JSON.stringify(buf)}`));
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

async function run() {
	console.log('[1] Bridge prepends Node bin dir for upstream child spawns');
	if (!existsSync(NPX)) {
		console.log(`Skipping: npx not found next to node at ${NPX}`);
		return;
	}

	const stateDir = mkdtempSync(join(os.tmpdir(), 'mcp-bridge-path-'));
	trackBridgeState(stateDir);
	let bridge;

	try {
		bridge = await bootBridge(stateDir);
		const output = await readOneChunk(bridge.port);
		const stderr = bridge.stderr();

		assert('npx wrote a version string through the bridge', /^\d+\.\d+\.\d+\s*$/.test(output), `output=${JSON.stringify(output)}`);
		assert('bridge stderr does not contain spawn ENOENT', !stderr.includes('ENOENT'), stderr);
		assert('bridge stayed alive after child exit', bridge.proc.exitCode === null, `exitCode=${bridge.proc.exitCode}`);
	} finally {
		if (bridge) bridge.proc.kill('SIGTERM');
		rmSync(stateDir, { recursive: true, force: true });
	}

	if (fail > 0) {
		console.error(`\n${fail} assertion(s) failed; ${pass} passed.`);
		process.exit(1);
	}

	console.log(`\nAll node-bin-path smoke assertions passed (${pass}).`);
}

run().catch(error => {
	console.error(error);
	process.exit(1);
});
