/**
 * Test helper: connect to a bridge and present its per-instance auth token.
 *
 * The bridge disconnects any client whose first line is not
 * `{"intelligence_bridge_auth":"<token>"}`; the token lives only in the
 * bridge's owner-only state file. Smokes register the state directories they
 * boot bridges into, and `connectBridge()` finds the token by port.
 */
import net from 'net';
import { readdirSync, readFileSync } from 'fs';
import { join } from 'path';

const stateDirs = new Set();

/** Register a directory a smoke passes to the bridge as --state-dir. */
export function trackBridgeState(stateDir) {
	stateDirs.add(stateDir);
}

/** Return the auth line for the bridge listening on `port`. */
export function bridgeAuthLine(port) {
	for (const dir of stateDirs) {
		let files = [];
		try {
			files = readdirSync(dir).filter(name => /^mcp-bridge-.*\.json$/.test(name));
		} catch {
			continue;
		}
		for (const name of files) {
			try {
				const state = JSON.parse(readFileSync(join(dir, name), 'utf8'));
				if (state.port === port && typeof state.authToken === 'string') {
					return JSON.stringify({ intelligence_bridge_auth: state.authToken }) + '\n';
				}
			} catch {
				// Ignore partial or foreign files.
			}
		}
	}
	throw new Error(`no bridge state with an auth token for port ${port}`);
}

/** net.createConnection() to the bridge, with the auth line queued first. */
export function connectBridge(port, onConnect) {
	const sock = net.createConnection({ host: '127.0.0.1', port }, onConnect);
	sock.write(bridgeAuthLine(port));
	return sock;
}
