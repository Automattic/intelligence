#!/usr/bin/env node
/**
 * MCP Bridge — runs one upstream MCP server per active TCP client.
 *
 * Listens on a local TCP port, writes its PID and port to a state
 * file for PHP to discover. When a client connects, the bridge
 * spawns a fresh upstream MCP server scoped to that connection's
 * lifecycle, plumbs stdio in both directions, and tears the server
 * down when the client disconnects.
 *
 * This per-client model removes the single-client bottleneck the
 * bridge had originally — concurrent PHP processes (chat orchestrator,
 * pipeline AS actions, ad-hoc CLI, REST handlers) can use the bridge
 * simultaneously without contending for a shared upstream session.
 * The bridge enforces a per-bridge concurrency cap to keep one
 * misbehaving caller from spawning unbounded MCP servers. When the
 * cap is hit, new connections are rejected with a JSON-RPC 2.0 error
 * frame matching the client's request id.
 *
 * Usage:
 *   node mcp-bridge.mjs --command=node --args=server.js
 *   node mcp-bridge.mjs --command=node --args=server.js --port=3691
 *
 * Optional flags:
 *   --max-clients=N         Concurrent connection ceiling (default 8).
 *   --admission-wait=MS     Queue clients at capacity for up to this long
 *                           (default 30000); then return the busy frame.
 *   --idle-timeout=SECONDS  Per-connection inactivity timeout (default 90).
 *                           Sliding window: silence in BOTH directions for
 *                           N seconds force-closes the connection. Set to 0
 *                           to disable.
 *   --exit-idle=SECONDS     Exit the bridge after this long with no client
 *                           (default 900). A bridge whose key no caller
 *                           resolves any more (e.g. after a credential
 *                           rotation) would otherwise live forever. Set to 0
 *                           to disable.
 *   --warm=N                Upstream servers kept initialized ahead of
 *                           demand (default 3). Starting an MCP server and
 *                           completing its handshake costs seconds (npx
 *                           resolution, remote initialization); a warm
 *                           server answers a new client's `initialize`
 *                           immediately. Set to 0 to spawn on demand only.
 *   --warm-max-age=SECONDS  Lifetime of a warm server (default 600). An
 *                           aged-out server is replaced in the background,
 *                           so the pool stays ready through quiet spells.
 *   --port=N                Listener port. 0 / unset = OS-assigned.
 *   --state-dir=PATH        Where to write the state file. Default ~/.intelligence.
 *   --server-key=NAME       State-file basename suffix. Default 'default'.
 *   --instance-token=TOKEN  Unique manager-issued ownership token.
 *   --max-frame-bytes=N     Largest single upstream message forwarded to a
 *                           client (default 16 MiB). A child that writes a
 *                           longer line is torn down with its connection.
 *
 * Client authentication: the bridge generates a random per-instance auth
 * token and records it in its owner-only (0600) state file. Every client must
 * send `{"intelligence_bridge_auth":"<token>"}` as its first line; any other
 * client is disconnected before an upstream server is attached.
 *
 * Upstream env: with --child-env-stdin the bridge reads one JSON line from
 * stdin at startup, `{"env":{NAME:value},"proxy":{"HTTPS_PROXY":url}}`, and
 * then stops reading stdin. Credentials therefore never appear in the
 * bridge's argv or its own environment. `env` values are set only in each
 * upstream MCP server's spawn environment, not in helper processes such as
 * npx resolution; `proxy` values reach both.
 *   --child-env-stdin       Read the startup payload described above.
 *   --https-proxy=URL       Forwarded to the spawned MCP server.
 *   --http-proxy=URL        Forwarded to the spawned MCP server.
 *
 * npx-launched servers: when --command's basename is `npx` (or
 * `npx.cmd`), the bridge resolves the package to its executable JS file once
 * per bridge process, by running the configured npx a single time in a
 * resolution mode, and then spawns every upstream as
 * `<this node> <resolved file> <server args>`. Concurrent npx invocations
 * serialize on npm cache and registry resolution — a dozen upstreams started
 * at once through npx took tens of seconds, against a few seconds via node.
 * Connections that arrive while resolution runs wait for it, and the warm
 * pool starts only after it, so no upstream spawns through a stale path. If
 * resolution fails or exceeds NPX_RESOLVE_TIMEOUT_MS, the bridge logs once
 * and spawns through npx as before; resolution never fails the bridge.
 * Because resolution happens once per bridge lifetime and bridges exit after
 * --exit-idle, a package update reaches upstreams on the next bridge start.
 */
import { spawn } from 'child_process';
import { randomBytes, timingSafeEqual } from 'crypto';
import net from 'net';
import { writeFileSync, readFileSync, readSync, unlinkSync, existsSync, mkdirSync, chmodSync, statSync, renameSync } from 'fs';
import { basename, delimiter, dirname, join } from 'path';

const args = Object.fromEntries(
	process.argv.slice(2).map(a => {
		const [k, ...v] = a.replace(/^--/, '').split('=');
		return [k, v.join('=')];
	})
);

const command = args.command || 'node';
const commandArgs = args.args ? args.args.split(',') : [];

// What upstreams are actually spawned with. Starts as the configured command;
// npx resolution (see header) may replace it with node + the resolved file.
let upstreamCommand = command;
let upstreamArgs = commandArgs;
const port = parseInt(args.port || '0', 10); // 0 = OS-assigned.
const stateDir = args['state-dir'] || join(process.env.HOME, '.intelligence');
const serverKey = args['server-key'] || 'default';
const instanceToken = args['instance-token'] || '';
const stateFile = join(stateDir, `mcp-bridge-${serverKey}.json`);

// Per-instance client auth token. Only the owner-only state file carries it.
const authToken = randomBytes(32).toString('hex');
const AUTH_FRAME_TIMEOUT_MS = 5000;
const AUTH_FRAME_MAX_BYTES = 1024;

// Upper bound on one upstream (child → client) message. Matches the PHP
// transports' `intelligence_mcp_max_response_bytes` default.
const MAX_FRAME_BYTES = (() => {
	const raw = parseInt(args['max-frame-bytes'] || '', 10);
	return Number.isNaN(raw) || raw < 1024 ? 16 * 1024 * 1024 : raw;
})();

/**
 * Track the length of the unterminated trailing line across stdout chunks.
 * Returns the new pending length, or -1 once any line exceeds MAX_FRAME_BYTES.
 */
function pendingFrameBytes(pending, chunk) {
	const first = chunk.indexOf(0x0a);
	if (first === -1) {
		const total = pending + chunk.length;
		return total > MAX_FRAME_BYTES ? -1 : total;
	}
	if (pending + first > MAX_FRAME_BYTES) return -1;
	return chunk.length - chunk.lastIndexOf(0x0a) - 1;
}

// Concurrent-client ceiling. 8 is a generous default for a personal-agent
// install (chat-orchestrator + pipeline AS workers + CLI + REST), low
// enough that a runaway caller can't fork-bomb the host. Override with
// --max-clients / --admission-wait on the bridge invocation.
const MAX_CLIENTS = Math.max(1, parseInt(args['max-clients'] || '8', 10));
const ADMISSION_WAIT_MS = Math.max(0, parseInt(args['admission-wait'] || '30000', 10));
const admissionQueue = [];

// Per-connection inactivity timeout, in milliseconds. When a connection
// sees no traffic in EITHER direction for this long, the bridge force-
// closes it and tears down the upstream MCP server. 90 seconds
// is well above the McpClient's 60s default request timeout — a healthy
// long-running tool call won't trip it — and well below macOS TCP keep-
// alive defaults (~2 hours), so dead PHP processes that never close
// their socket clear quickly. Set --idle-timeout=0 to disable entirely.
const IDLE_TIMEOUT_MS = (() => {
	const raw = parseInt(args['idle-timeout'] || '90', 10);
	if (Number.isNaN(raw) || raw < 0) return 90_000;
	return raw * 1000;
})();

// Bridge-process inactivity limit, in milliseconds. Callers find a bridge by
// a key that includes the credential fingerprint, so a rotated credential
// leaves the previous bridge unreachable. Exiting after a quiet period
// retires every such bridge without the manager having to enumerate them;
// the next caller simply starts a fresh one.
const EXIT_IDLE_MS = (() => {
	const raw = parseInt(args['exit-idle'] || '900', 10);
	if (Number.isNaN(raw) || raw < 0) return 900_000;
	return raw * 1000;
})();

// Upstream servers kept initialized ahead of demand. See --warm above.
const WARM_TARGET = (() => {
	const raw = parseInt(args.warm ?? '3', 10);
	if (Number.isNaN(raw) || raw < 0) return 3;
	return Math.min(raw, MAX_CLIENTS);
})();

// A warm server older than this is replaced rather than handed out, so a
// session that has sat idle cannot carry stale upstream state.
const WARM_MAX_AGE_MS = (() => {
	const raw = parseInt(args['warm-max-age'] ?? '600', 10);
	return (Number.isNaN(raw) || raw <= 0 ? 600 : raw) * 1000;
})();

// Bound on a warm server's handshake. A server that cannot initialize within
// this window (for example one waiting on an interactive login) is discarded;
// clients keep the on-demand path.
const WARM_INIT_TIMEOUT_MS = 60 * 1000;

if (!existsSync(stateDir)) {
	mkdirSync(stateDir, { recursive: true, mode: 0o700 });
}
// Keep the state directory owner-only when this user owns it.
try {
	if (typeof process.getuid === 'function' && statSync(stateDir).uid === process.getuid()) {
		chmodSync(stateDir, 0o700);
	}
} catch {
	// Leave an unreadable or foreign directory as it is; the state file is still 0600.
}

function prependPathSegment(pathValue, segment) {
	const parts = (pathValue || '').split(delimiter).filter(Boolean);
	return [segment, ...parts.filter(part => part !== segment)].join(delimiter);
}

const STARTUP_PAYLOAD_MAX_BYTES = 256 * 1024;

/**
 * Read the startup payload line from stdin, synchronously and before any
 * other work. The manager writes it and closes the pipe, so EOF always
 * follows; a missing or malformed payload yields an empty object.
 */
function readStartupPayload() {
	const chunks = [];
	let total = 0;
	const buffer = Buffer.alloc(16 * 1024);
	for (;;) {
		let read;
		try {
			read = readSync(0, buffer, 0, buffer.length, null);
		} catch (error) {
			if (error.code === 'EAGAIN') {
				Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 10);
				continue;
			}
			if (error.code === 'EOF') break;
			console.error(`Ignoring unreadable startup payload: ${error.code || error.message}`);
			return {};
		}
		if (read === 0) break;
		chunks.push(Buffer.from(buffer.subarray(0, read)));
		total += read;
		if (buffer.subarray(0, read).includes(0x0a) || total > STARTUP_PAYLOAD_MAX_BYTES) break;
	}
	const line = Buffer.concat(chunks).toString('utf8').split('\n')[0];
	if (line.trim() === '') return {};
	try {
		const decoded = JSON.parse(line);
		if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) return decoded;
	} catch (error) {
		console.error(`Ignoring invalid startup payload: ${error.message}`);
		return {};
	}
	console.error('Ignoring invalid startup payload: expected object');
	return {};
}

/** Keep POSIX-safe names with scalar values, stringified. */
function filterEnvMap(map) {
	const env = {};
	if (!map || typeof map !== 'object' || Array.isArray(map)) return env;
	for (const [key, value] of Object.entries(map)) {
		if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) continue;
		if (value === null || value === undefined || typeof value === 'object') continue;
		env[key] = String(value);
	}
	return env;
}

// Build env once at boot. The MCP server inherits this for every spawn —
// proxy settings and the upstream-only env (JWT_TOKEN, etc.) propagate to all
// upstream instances without per-spawn rebuilds. Helper processes get
// `baseEnv`, which carries no upstream-only values.
//
// Detached bridge processes can run under an absolute Node binary while PATH
// lacks that binary's directory. Prepending dirname(process.execPath) lets
// sibling tools installed with Node (npx, npm, pnpm, etc.) resolve when server
// config uses bare commands like `npx`.
const startupPayload = Object.prototype.hasOwnProperty.call(args, 'child-env-stdin') ? readStartupPayload() : {};
const upstreamEnv = filterEnvMap(startupPayload.env);
const proxyEnv = filterEnvMap(startupPayload.proxy);
const baseEnv = { ...process.env };
// A legacy encoded child-env channel is never honoured or forwarded.
delete baseEnv.INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON;
baseEnv.PATH = prependPathSegment(baseEnv.PATH, dirname(process.execPath));
if (args['https-proxy']) baseEnv.HTTPS_PROXY = args['https-proxy'];
if (args['http-proxy']) baseEnv.HTTP_PROXY = args['http-proxy'];
for (const key of ['HTTPS_PROXY', 'HTTP_PROXY']) {
	if (proxyEnv[key]) baseEnv[key] = proxyEnv[key];
}
// Set only in each upstream's spawn options, never in process.env.
const childEnv = { ...baseEnv, ...upstreamEnv };

// JSON-RPC 2.0 server-error range is -32000 to -32099. -32000 is the
// conventional "server error" slot for transport-level conditions.
const BUSY_ERROR_CODE = -32000;
const BUSY_ERROR_MESSAGE = `MCP bridge at concurrency limit (${MAX_CLIENTS} active clients)`;

// How long to wait for a rejected client's first frame before giving up
// and closing with a null-id error. Generous enough to absorb network
// jitter on localhost, short enough that a silent client cannot pin a
// rejection slot open.
const REJECT_FIRST_FRAME_TIMEOUT_MS = 2000;

/**
 * Active per-client state, keyed by socket. Each entry tracks the child
 * MCP process and the listener bound to its stdout so we can detach
 * cleanly without leaking listeners on shared streams. (Streams aren't
 * shared in the per-client model, but the explicit cleanup pattern is
 * cheap and matches the listener removal we already do for the socket.)
 */
const clients = new Set();

/** Every live upstream process — attached, warm, or still warming. */
const upstreams = new Set();

/**
 * Build a JSON-RPC 2.0 error response with a known id, or a notification-
 * shaped error when the inbound id couldn't be determined.
 */
function buildBusyErrorFrame(id) {
	return JSON.stringify({
		jsonrpc: '2.0',
		id: id === undefined ? null : id,
		error: {
			code: BUSY_ERROR_CODE,
			message: BUSY_ERROR_MESSAGE,
		},
	}) + '\n';
}

/**
 * Try to extract the `id` from the first newline-delimited JSON-RPC
 * frame on `buffer`. Returns `undefined` when no complete frame is
 * available yet, `null` when the frame parses but has no id, or the
 * id value otherwise.
 */
function peekRequestId(buffer) {
	const newline = buffer.indexOf('\n');
	if (newline === -1) return undefined;

	const line = buffer.slice(0, newline);
	try {
		const frame = JSON.parse(line);
		return Object.prototype.hasOwnProperty.call(frame, 'id') ? frame.id : null;
	} catch {
		return null;
	}
}

/**
 * Reject a connection that arrived above the concurrency cap.
 * Waits briefly for the client's first JSON-RPC request so we can
 * echo its `id` in the error response, then closes.
 */
function rejectBusy(socket) {
	let buffer = '';
	let settled = false;

	const finish = (id) => {
		if (settled) return;
		settled = true;
		clearTimeout(timer);
		socket.removeListener('data', onData);
		socket.removeListener('error', onError);
		try {
			socket.end(buildBusyErrorFrame(id));
		} catch {
			// Socket may already be torn down.
		}
	};

	const onData = chunk => {
		buffer += chunk.toString('utf8');
		const id = peekRequestId(buffer);
		if (id !== undefined) finish(id);
	};

	const onError = () => finish(undefined);

	const timer = setTimeout(() => finish(undefined), REJECT_FIRST_FRAME_TIMEOUT_MS);

	socket.on('data', onData);
	socket.on('error', onError);
	// Authentication pauses the socket; reading resumes once a handler is attached.
	socket.resume();
}

/**
 * Kill an entire process group, swallowing errors. Used to tear down
 * an upstream MCP server and its descendants when a client disconnects.
 *
 * The bridge spawns children with `detached: true` so each lives in its
 * own process group (its PID is also its PGID). Signalling the negative
 * PID delivers the signal to every process in that group, which is the
 * only reliable way to clean up `npx` / `npm exec` chains where the
 * intermediate `npm` process can exit before the final mcp-server node
 * process and leave it orphaned under PID 1.
 */
function killGroup(pid, signal) {
	try {
		process.kill(-pid, signal);
	} catch {
		// Process group may already be gone; nothing to do.
	}
}

/**
 * Spawn an upstream MCP server scoped to a single client connection.
 * Returns once the child is created; stdio is wired straight through to
 * the socket. The child dies with the socket and vice versa.
 */
function spawnUpstream() {
	// `detached: true` puts the child in its own process group, which is
	// what lets us reliably tear down `npx -y <pkg>` chains where the
	// real MCP server lives a couple `node` processes deep. Without it,
	// killing the npx PID leaves the grandchild orphaned under PID 1.
	const child = spawn(upstreamCommand, upstreamArgs, {
		env: childEnv,
		stdio: ['pipe', 'pipe', 'pipe'],
		detached: true,
	});
	upstreams.add(child);
	child.once('exit', () => upstreams.delete(child));
	child.once('error', () => upstreams.delete(child));
	return child;
}

/**
 * Wire a client socket to an upstream MCP server.
 *
 * `warm` is an already-initialized server from the warm pool; its cached
 * `initialize` result answers the client's handshake. `firstFrame` is the
 * client's first JSON-RPC line, already read off the socket.
 */
function attachClient(socket, firstFrame, warm = null) {
	const mcp = warm ? warm.mcp : spawnUpstream();
	if (warm) {
		clearTimeout(warm.renewal);
		clearTimeout(warm.expiry);
		mcp.stdout.removeListener('data', warm.hold);
		mcp.stderr.removeListener('data', warm.forwardStderr);
		mcp.removeListener('exit', warm.onExit);
	}

	const entry = { socket, mcp };
	clients.add(entry);

	// Session ledger for recycling. A clean disconnect hands the upstream
	// back to the warm pool only when no request is outstanding in either
	// direction, nothing was cancelled, and both streams end on a frame
	// boundary — so the next client can never receive this one's traffic.
	const session = {
		startedAt: warm ? warm.startedAt : Date.now(),
		initResult: warm ? warm.result : null,
		initId: undefined,
		initKey: warm ? initTemplate.key : null,
		clientCalls: new Set(),
		serverCalls: new Set(),
		cancelled: false,
		inbound: '',
		outbound: '',
	};
	const ledgerInbound = data => {
		session.inbound += data.toString('utf8');
		let newline;
		while ((newline = session.inbound.indexOf('\n')) !== -1) {
			const frame = parseFrame(session.inbound.slice(0, newline));
			session.inbound = session.inbound.slice(newline + 1);
			if (!frame) continue;
			const hasId = frame.id !== undefined && frame.id !== null;
			if (typeof frame.method === 'string') {
				if (frame.method === 'notifications/cancelled') session.cancelled = true;
				if (frame.method === 'initialize' && hasId && session.initKey === null) {
					session.initId = frame.id;
					session.initKey = JSON.stringify(frame.params ?? null);
				}
				if (hasId) session.clientCalls.add(JSON.stringify(frame.id));
			} else if (hasId) {
				session.serverCalls.delete(JSON.stringify(frame.id));
			}
		}
	};
	const ledgerOutbound = data => {
		session.outbound += data.toString('utf8');
		if (!data.includes(0x0a)) return;
		let newline;
		while ((newline = session.outbound.indexOf('\n')) !== -1) {
			const frame = parseFrame(session.outbound.slice(0, newline));
			session.outbound = session.outbound.slice(newline + 1);
			if (!frame || frame.id === undefined || frame.id === null) continue;
			const key = JSON.stringify(frame.id);
			if (typeof frame.method === 'string') {
				session.serverCalls.add(key);
			} else {
				session.clientCalls.delete(key);
				if (session.initId !== undefined && frame.id === session.initId && frame.result) {
					session.initResult = frame.result;
				}
			}
		}
	};
	const recyclable = reason => reason === 'socket-close'
		&& !session.cancelled
		&& session.clientCalls.size === 0
		&& session.serverCalls.size === 0
		&& session.inbound === ''
		&& session.outbound === ''
		&& session.initResult !== null
		&& initTemplate !== null
		&& session.initKey === initTemplate.key
		&& mcp.exitCode === null
		&& Date.now() - session.startedAt <= WARM_MAX_AGE_MS
		&& !shuttingDown
		&& warmPoolSize() + clients.size < MAX_CLIENTS;

	// Startup-failure reporting. Until the child writes its first
	// stdout byte, remember the ids of client requests and a bounded tail of
	// the child's stderr. If the child dies before answering, each pending
	// request gets a JSON-RPC error carrying that stderr, instead of a bare
	// socket close the client would misread as a stale session. Tracking
	// stops at the first stdout byte, so the steady-state path is unchanged.
	let childResponded = false;
	let stderrTail = '';
	let inboundBuffer = '';
	const pendingIds = [];
	const STDERR_TAIL_BYTES = 2048;
	const trackRequestIds = data => {
		inboundBuffer += data.toString('utf8');
		let newline;
		while ((newline = inboundBuffer.indexOf('\n')) !== -1) {
			const line = inboundBuffer.slice(0, newline).trim();
			inboundBuffer = inboundBuffer.slice(newline + 1);
			if (line === '') continue;
			try {
				const message = JSON.parse(line);
				if (message && typeof message.method === 'string' && message.id !== undefined && message.id !== null) {
					pendingIds.push(message.id);
				}
			} catch {
				// Not a JSON-RPC line; nothing to report against.
			}
		}
		if (inboundBuffer.length > 65536) inboundBuffer = '';
	};
	const reportStartupFailure = message => {
		if (childResponded || pendingIds.length === 0 || socket.destroyed) return;
		for (const id of pendingIds) {
			try {
				socket.write(JSON.stringify({ jsonrpc: '2.0', id, error: { code: -32001, message } }) + '\n');
			} catch {
				return;
			}
		}
		pendingIds.length = 0;
	};

	// Forward child stderr to bridge stderr untouched, keeping a bounded
	// tail for startup-failure reporting.
	const onChildStderr = d => {
		if (!warm) process.stderr.write(d);
		if (!childResponded) {
			stderrTail = (stderrTail + d.toString('utf8')).slice(-STDERR_TAIL_BYTES);
		}
	};
	mcp.stderr.on('data', onChildStderr);

	// Per-connection inactivity watchdog. Reset on any traffic in
	// either direction; fires `detach('idle-timeout')` after IDLE_TIMEOUT_MS
	// of silence. Closed-over by the data handlers and detach below.
	let idleTimer = null;
	const armIdleTimer = () => {
		if (IDLE_TIMEOUT_MS === 0) return;
		if (idleTimer) clearTimeout(idleTimer);
		idleTimer = setTimeout(() => {
			console.error(
				`MCP bridge: idle timeout (${IDLE_TIMEOUT_MS / 1000}s) — closing wedged connection.`
			);
			detach('idle-timeout');
		}, IDLE_TIMEOUT_MS);
	};
	const clearIdleTimer = () => {
		if (idleTimer) {
			clearTimeout(idleTimer);
			idleTimer = null;
		}
	};

	let cleanedUp = false;
	const detach = (reason) => {
		if (cleanedUp) return;
		cleanedUp = true;
		clearIdleTimer();
		clients.delete(entry);
		drainAdmissionQueue();
		armExitIdleTimer();

		if (recyclable(reason)) {
			mcp.stdout.removeListener('data', onChildData);
			mcp.stderr.removeListener('data', onChildStderr);
			mcp.removeListener('exit', onChildExit);
			mcp.removeListener('error', onChildError);
			mcp.stdin.removeListener('error', onStdinError);
			returnToWarmPool(mcp, session.initResult, session.startedAt);
			return;
		}
		refillWarmPool();

		// Tear down the child process group. SIGTERM gives well-behaved
		// servers a chance to flush; followed by SIGKILL on the whole
		// group if anything lingers. Always signal the group, never the
		// bare PID — the PID may be the npx wrapper that has already
		// exited, leaving the real MCP server descendant alive.
		killGroup(mcp.pid, 'SIGTERM');
		const hardKillTimer = setTimeout(() => killGroup(mcp.pid, 'SIGKILL'), 1000);
		mcp.once('exit', () => clearTimeout(hardKillTimer));

		// End the socket if it's still open — the child being gone means
		// further client traffic has nowhere to go.
		try {
			if (!socket.destroyed) socket.end();
		} catch {}
	};

	// Client → MCP server (stdin). Resets the idle watchdog.
	const forward = data => {
		armIdleTimer();
		ledgerInbound(data);
		if (!childResponded) trackRequestIds(data);
		try {
			mcp.stdin.write(data);
		} catch {
			// Child has exited or stdin closed; ignore — the exit
			// handler below will tear down the connection.
		}
	};

	// A warm server already received `notifications/initialized` during its
	// own handshake; drop the client's copy, then pass bytes straight through.
	let awaitingInitialized = Boolean(warm);
	let lineBuffer = '';
	socket.on('data', data => {
		if (!awaitingInitialized) {
			forward(data);
			return;
		}
		lineBuffer += data.toString('utf8');
		let newline;
		const passed = [];
		while (awaitingInitialized && (newline = lineBuffer.indexOf('\n')) !== -1) {
			const line = lineBuffer.slice(0, newline + 1);
			lineBuffer = lineBuffer.slice(newline + 1);
			if (frameMethod(line) === 'notifications/initialized') {
				awaitingInitialized = false;
				continue;
			}
			passed.push(line);
		}
		if (!awaitingInitialized) {
			passed.push(lineBuffer);
			lineBuffer = '';
		}
		const out = passed.join('');
		if (out !== '') forward(Buffer.from(out, 'utf8'));
	});

	// MCP server (stdout) → Client. Also resets the idle watchdog so a
	// long-running tool call that streams output back over many seconds
	// keeps the connection alive even if the client sends no further
	// requests in the meantime.
	let outboundPending = 0;
	let oversized = false;
	const onChildData = data => {
		if (oversized) return;
		outboundPending = pendingFrameBytes(outboundPending, data);
		if (outboundPending === -1) {
			// Forward this chunk so the client sees the limit was exceeded and
			// reports it, then drop the connection: framing cannot recover.
			oversized = true;
			console.error(`MCP bridge: upstream message exceeded ${MAX_FRAME_BYTES} bytes; closing connection.`);
			session.cancelled = true;
			session.outbound = '';
			try {
				socket.write(data);
			} catch {}
			detach('frame-too-large');
			return;
		}
		ledgerOutbound(data);
		if (!childResponded) {
			childResponded = true;
			pendingIds.length = 0;
			inboundBuffer = '';
			stderrTail = '';
		}
		armIdleTimer();
		try {
			socket.write(data);
		} catch {
			// Socket gone; cleanup will fire on socket close.
		}
	};
	mcp.stdout.on('data', onChildData);

	if (warm) {
		childResponded = true;
		if (warm.leftover.length > 0) onChildData(warm.leftover);
		const id = frameId(firstFrame);
		onChildData(Buffer.from(JSON.stringify({ jsonrpc: '2.0', id, result: warm.result }) + '\n', 'utf8'));
	} else if (firstFrame !== '') {
		forward(Buffer.from(firstFrame, 'utf8'));
	}

	// Arm the watchdog now that stdio is wired. Done last so any spawn-
	// time work (e.g. listener registration above) can't be cancelled by
	// a too-early timer fire.
	armIdleTimer();

	// Lifecycle: any of (socket close, socket error, child exit, child
	// stdin error) tears down both sides. detach() is idempotent.
	socket.on('close', () => detach('socket-close'));
	socket.on('error', () => detach('socket-error'));
	const onChildExit = code => {
		// Surface the exit so a debugging operator can see it; stays out
		// of the JSON-RPC stream so we don't confuse the client.
		console.error(`MCP server exited (code=${code}) for client; tearing down connection.`);
		if (childResponded || pendingIds.length === 0) {
			detach('child-exit');
			return;
		}
		// 'exit' can precede the last stderr chunk; report once stderr has
		// ended, bounded so a stuck pipe cannot hold the socket open.
		let reported = false;
		const finish = () => {
			if (reported) return;
			reported = true;
			const detail = stderrTail.trim().replace(/\s+/g, ' ');
			reportStartupFailure(`MCP server exited during startup (code=${code})${detail ? `: ${detail}` : ''}`);
			detach('child-exit');
		};
		if (mcp.stderr.readableEnded) {
			finish();
		} else {
			mcp.stderr.once('end', finish);
			setTimeout(finish, 250);
		}
	};
	const onChildError = error => {
		console.error(`MCP server spawn failed (${error.code || 'unknown'}): ${error.message}`);
		reportStartupFailure(`MCP server failed to start (${error.code || 'unknown'}): ${error.message}`);
		detach('child-error');
	};
	const onStdinError = () => detach('stdin-error');
	mcp.on('exit', onChildExit);
	mcp.on('error', onChildError);
	mcp.stdin.on('error', onStdinError);
}

let exitIdleTimer = null;
const armExitIdleTimer = () => {
	if (EXIT_IDLE_MS === 0 || clients.size > 0) return;
	if (exitIdleTimer) clearTimeout(exitIdleTimer);
	exitIdleTimer = setTimeout(() => {
		if (clients.size > 0) return;
		console.error(`MCP bridge: no client for ${EXIT_IDLE_MS / 1000}s — exiting.`);
		process.exit(0);
	}, EXIT_IDLE_MS);
};
const clearExitIdleTimer = () => {
	if (exitIdleTimer) {
		clearTimeout(exitIdleTimer);
		exitIdleTimer = null;
	}
};

function parseFrame(line) {
	try {
		const frame = JSON.parse(line);
		return frame && typeof frame === 'object' ? frame : null;
	} catch {
		return null;
	}
}

function frameMethod(line) {
	const frame = parseFrame(line);
	return frame && typeof frame.method === 'string' ? frame.method : '';
}

function frameId(line) {
	const frame = parseFrame(line);
	return frame && Object.prototype.hasOwnProperty.call(frame, 'id') ? frame.id : null;
}

/**
 * Warm pool. The first client's `initialize` params become the template; the
 * bridge then keeps WARM_TARGET servers that have completed that exact
 * handshake. A client whose `initialize` matches the template takes one and
 * gets the cached result back at once; any other client spawns on demand.
 */
const warmPool = [];
let warming = 0;
let initTemplate = null;
let warmFailures = 0;
let warmSequence = 0;

function warmPoolSize() {
	return warmPool.length + warming;
}

function refillWarmPool() {
	if (WARM_TARGET === 0 || initTemplate === null || shuttingDown || !upstreamResolved) return;
	// Stop after repeated handshake failures; on-demand spawning still works.
	if (warmFailures >= 3) return;
	while (warmPoolSize() < WARM_TARGET && warmPoolSize() + clients.size < MAX_CLIENTS) {
		startWarmServer();
	}
}

function startWarmServer() {
	warming++;
	const mcp = spawnUpstream();
	const id = `bridge-warm-${process.pid}-${++warmSequence}`;
	const startedAt = Date.now();
	let stdoutBuffer = Buffer.alloc(0);
	let settled = false;
	let pending = 0;

	mcp.stderr.on('data', forwardStderr);

	const settle = (warm) => {
		if (settled) return;
		settled = true;
		warming--;
		clearTimeout(timer);
		mcp.stdout.removeListener('data', onData);
		if (warm) {
			warmFailures = 0;
			return;
		}
		warmFailures++;
		killGroup(mcp.pid, 'SIGKILL');
		refillWarmPool();
	};

	const onData = chunk => {
		pending = pendingFrameBytes(pending, chunk);
		if (pending === -1) {
			settle(null);
			return;
		}
		stdoutBuffer = Buffer.concat([stdoutBuffer, chunk]);
		let newline;
		while ((newline = stdoutBuffer.indexOf(0x0a)) !== -1) {
			const line = stdoutBuffer.subarray(0, newline).toString('utf8');
			stdoutBuffer = stdoutBuffer.subarray(newline + 1);
			const frame = parseFrame(line);
			if (!frame || frame.id !== id) continue;
			if (!frame.result) {
				settle(null);
				return;
			}
			try {
				mcp.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');
			} catch {
				settle(null);
				return;
			}
			settle(makeWarm(mcp, frame.result, stdoutBuffer, startedAt, Date.now() - startedAt));
			return;
		}
	};

	mcp.stdout.on('data', onData);
	mcp.on('error', () => settle(null));
	mcp.on('exit', () => settle(null));
	mcp.stdin.on('error', () => settle(null));
	const timer = setTimeout(() => settle(null), WARM_INIT_TIMEOUT_MS);

	try {
		mcp.stdin.write(JSON.stringify({ jsonrpc: '2.0', id, method: 'initialize', params: initTemplate.params }) + '\n');
	} catch {
		settle(null);
	}
}

const forwardStderr = d => process.stderr.write(d);

/**
 * Pool an initialized upstream. Anything it writes while idle is held for
 * the client that takes it; an exit removes it from the pool.
 */
function makeWarm(mcp, result, leftover, startedAt, initMs = 0) {
	const warm = { mcp, result, leftover, startedAt, forwardStderr };
	warm.hold = more => {
		warm.leftover = Buffer.concat([warm.leftover, more]);
		if (warm.leftover.length <= MAX_FRAME_BYTES) return;
		// An idle server holding more than one message's worth is not reusable.
		const index = warmPool.indexOf(warm);
		if (index !== -1) warmPool.splice(index, 1);
		mcp.stdout.removeListener('data', warm.hold);
		warm.leftover = Buffer.alloc(0);
		clearTimeout(warm.renewal);
		clearTimeout(warm.expiry);
		killGroup(mcp.pid, 'SIGKILL');
		refillWarmPool();
	};
	warm.onExit = () => {
		clearTimeout(warm.renewal);
		clearTimeout(warm.expiry);
		const index = warmPool.indexOf(warm);
		if (index !== -1) {
			warmPool.splice(index, 1);
			refillWarmPool();
		}
	};
	// Start a successor ahead of the server's max age, with lead time for its
	// handshake, so the pool never empties when an aged server retires.
	const lead = Math.min(WARM_MAX_AGE_MS / 2, Math.max(5000, 2 * initMs));
	const until = deadline => Math.max(0, startedAt + deadline - Date.now());
	warm.renewal = setTimeout(() => {
		if (warmPool.includes(warm) && !shuttingDown && warmPoolSize() + clients.size < MAX_CLIENTS) {
			startWarmServer();
		}
	}, until(WARM_MAX_AGE_MS - lead));
	warm.expiry = setTimeout(() => {
		const index = warmPool.indexOf(warm);
		if (index === -1) return;
		warmPool.splice(index, 1);
		mcp.removeListener('exit', warm.onExit);
		killGroup(mcp.pid, 'SIGKILL');
		refillWarmPool();
	}, until(WARM_MAX_AGE_MS));
	warm.renewal.unref();
	warm.expiry.unref();
	mcp.stdout.on('data', warm.hold);
	mcp.once('exit', warm.onExit);
	warmPool.push(warm);
	return warm;
}

/** Hand a cleanly released upstream back to the pool for the next client. */
function returnToWarmPool(mcp, result, startedAt) {
	if (mcp.stderr.listenerCount('data') === 0) mcp.stderr.on('data', forwardStderr);
	makeWarm(mcp, result, Buffer.alloc(0), startedAt);
}

/** Take a warm server for an `initialize` frame matching the template. */
function takeWarmServer(firstFrame) {
	if (initTemplate === null) return null;
	const frame = parseFrame(firstFrame);
	if (!frame || frame.method !== 'initialize' || JSON.stringify(frame.params ?? null) !== initTemplate.key) {
		return null;
	}
	while (warmPool.length > 0) {
		const warm = warmPool.shift();
		if (Date.now() - warm.startedAt <= WARM_MAX_AGE_MS && warm.mcp.exitCode === null) {
			return warm;
		}
		killGroup(warm.mcp.pid, 'SIGKILL');
	}
	return null;
}

function rememberInitTemplate(firstFrame) {
	if (initTemplate !== null) return;
	const frame = parseFrame(firstFrame);
	if (!frame || frame.method !== 'initialize') return;
	initTemplate = { params: frame.params ?? null, key: JSON.stringify(frame.params ?? null) };
}

/**
 * Wire a new connection. With no warm server to offer, spawn on demand at
 * once and learn the handshake template from the first frame. Otherwise read
 * the client's first JSON-RPC line to decide between a warm and a fresh
 * upstream.
 */
function acceptClient(socket) {
	if (warmPool.length === 0) {
		if (initTemplate === null && WARM_TARGET > 0) {
			let seen = '';
			const learn = chunk => {
				seen += chunk.toString('utf8');
				const newline = seen.indexOf('\n');
				if (newline === -1 && seen.length < 65536) return;
				socket.removeListener('data', learn);
				rememberInitTemplate(newline === -1 ? seen : seen.slice(0, newline + 1));
				refillWarmPool();
			};
			socket.on('data', learn);
		}
		attachClient(socket, '', null);
		socket.resume();
		refillWarmPool();
		return;
	}

	let buffer = '';
	let decided = false;
	// Hold a capacity slot while the first frame decides warm vs fresh, so
	// the admission queue cannot over-admit before attachClient counts it.
	admitting++;
	const decide = () => {
		if (decided) return;
		decided = true;
		admitting--;
		clearTimeout(timer);
		socket.removeListener('data', onData);
		socket.removeListener('close', onEarlyClose);
		if (socket.destroyed) {
			drainAdmissionQueue();
			return;
		}
		const newline = buffer.indexOf('\n');
		const firstFrame = newline === -1 ? buffer : buffer.slice(0, newline + 1);
		const rest = newline === -1 ? '' : buffer.slice(newline + 1);
		const warm = takeWarmServer(firstFrame);
		rememberInitTemplate(firstFrame);
		attachClient(socket, firstFrame, warm);
		if (rest !== '') socket.emit('data', Buffer.from(rest, 'utf8'));
		refillWarmPool();
	};
	const onData = chunk => {
		buffer += chunk.toString('utf8');
		if (buffer.includes('\n')) decide();
	};
	const onEarlyClose = () => {
		if (decided) return;
		decided = true;
		admitting--;
		clearTimeout(timer);
		drainAdmissionQueue();
	};
	// A client that sends nothing still gets an on-demand server.
	const timer = setTimeout(decide, REJECT_FIRST_FRAME_TIMEOUT_MS);
	socket.on('data', onData);
	socket.on('close', onEarlyClose);
	socket.resume();
}

/**
 * Require the per-instance auth token as the client's first line. A client
 * that sends anything else, too much, or nothing in time is destroyed before
 * it can reach an upstream server. On success the socket is left paused with
 * any bytes after the auth line unshifted for the connection handlers.
 */
function authenticateClient(socket, onAuthenticated) {
	let buffer = Buffer.alloc(0);
	let settled = false;
	const expected = Buffer.from(authToken, 'utf8');

	const settle = ok => {
		if (settled) return;
		settled = true;
		clearTimeout(timer);
		socket.pause();
		socket.removeListener('data', onData);
		socket.removeListener('error', onError);
		socket.removeListener('close', onClose);
		if (!ok) {
			socket.destroy();
			return;
		}
		if (socket.destroyed) return;
		onAuthenticated();
	};

	const onData = chunk => {
		buffer = Buffer.concat([buffer, chunk]);
		const newline = buffer.indexOf(0x0a);
		if (newline === -1) {
			if (buffer.length > AUTH_FRAME_MAX_BYTES) settle(false);
			return;
		}
		const frame = parseFrame(buffer.subarray(0, newline).toString('utf8'));
		const presented = frame && typeof frame.intelligence_bridge_auth === 'string'
			? Buffer.from(frame.intelligence_bridge_auth, 'utf8')
			: Buffer.alloc(0);
		if (presented.length !== expected.length || !timingSafeEqual(presented, expected)) {
			settle(false);
			return;
		}
		const rest = buffer.subarray(newline + 1);
		socket.pause();
		if (rest.length > 0) socket.unshift(rest);
		settle(true);
	};
	const onError = () => settle(false);
	const onClose = () => settle(false);
	const timer = setTimeout(() => settle(false), AUTH_FRAME_TIMEOUT_MS);

	socket.on('data', onData);
	socket.on('error', onError);
	socket.once('close', onClose);
}

let shuttingDown = false;

// Connections accepted but not yet attached (warm-path first-frame decision).
let admitting = 0;

function hasCapacity() {
	return clients.size + admitting < MAX_CLIENTS;
}

function drainAdmissionQueue() {
	while (admissionQueue.length && hasCapacity()) {
		const entry = admissionQueue.shift();
		clearTimeout(entry.timer);
		entry.socket.removeListener('error', entry.onError);
		if (!entry.socket.destroyed) acceptClient(entry.socket);
	}
}

/**
 * npx resolution. See the header comment for the rationale.
 */
const NPX_RESOLVE_TIMEOUT_MS = 60 * 1000;
const NPX_RESOLVE_MARKER = 'INTELLIGENCE_BRIDGE_NPX_RESOLVED:';

// npx flags that take no value and are safe to repeat on the resolution call.
const NPX_BOOLEAN_FLAGS = new Set([
	'-y', '--yes', '-q', '--quiet', '--prefer-offline', '--prefer-online', '--offline',
]);

/**
 * Split configured npx args into the leading npx flags, the package spec and
 * the server args. Returns null when the args do not have the plain
 * `[flags] <pkg-spec> [server args]` shape (e.g. `-p`, `-c`, `--version`).
 */
function parseNpxArgs(list) {
	const flags = [];
	for (let i = 0; i < list.length; i++) {
		const arg = list[i];
		if (arg === '--') {
			if (i + 1 >= list.length) return null;
			return { flags, spec: list[i + 1], rest: list.slice(i + 2) };
		}
		if (arg === '') continue;
		if (!arg.startsWith('-')) return { flags, spec: arg, rest: list.slice(i + 1) };
		if (NPX_BOOLEAN_FLAGS.has(arg)) {
			flags.push(arg);
			continue;
		}
		// `--key=value` config flags (e.g. --registry=URL) apply to resolution too.
		if (/^--[a-z][a-z0-9-]*=/.test(arg) && !/^--(package|call)=/.test(arg)) {
			flags.push(arg);
			continue;
		}
		return null;
	}
	return null;
}

/** Package name from a registry spec: `@scope/name@1.2` → `@scope/name`. */
function packageNameFromSpec(spec) {
	const match = /^(@[^/@\s]+\/[^/@\s]+|[^/@\s:]+)(@[^\s]*)?$/.exec(spec);
	return match ? match[1] : null;
}

// Runs inside `npx -p <spec> <node> -e ...`, where npm has put the package's
// node_modules/.bin on PATH. Finds the package beside that .bin directory,
// picks the bin npx would run (the one named after the package, or the only
// one), and prints its real path after a marker line.
const NPX_RESOLVER_SCRIPT = `
const fs = require('fs');
const path = require('path');
const name = process.env.INTELLIGENCE_BRIDGE_NPX_PACKAGE;
const unscoped = name.replace(/^@[^/]+\\//, '');
for (const entry of (process.env.PATH || '').split(path.delimiter)) {
	if (path.basename(entry) !== '.bin' || path.basename(path.dirname(entry)) !== 'node_modules') continue;
	const dir = path.join(path.dirname(entry), name);
	let pkg;
	try { pkg = JSON.parse(fs.readFileSync(path.join(dir, 'package.json'), 'utf8')); } catch { continue; }
	let bin = pkg.bin;
	if (bin && typeof bin === 'object') {
		const keys = Object.keys(bin);
		bin = bin[unscoped] || (keys.length === 1 ? bin[keys[0]] : undefined);
	}
	if (typeof bin !== 'string') continue;
	let file;
	try { file = fs.realpathSync(path.resolve(dir, bin)); } catch { continue; }
	process.stdout.write('\\n${NPX_RESOLVE_MARKER}' + file + '\\n');
	process.exit(0);
}
process.exit(3);
`;

/** True when `file` is something `node <file>` can run. */
function isNodeScript(file) {
	if (/\.(c|m)?js$/i.test(file)) return true;
	try {
		const head = readFileSync(file, { encoding: 'utf8' }).slice(0, 200);
		return /^#!.*\bnode\b/.test(head);
	} catch {
		return false;
	}
}

/**
 * Resolve the configured npx package to a JS file. Resolves to
 * `{ file, rest }` or to `{ error }`; never rejects.
 */
function resolveNpxPackage() {
	const parsed = parseNpxArgs(commandArgs);
	if (!parsed) return Promise.resolve({ error: 'args are not `[flags] <package> [args]`' });
	const name = packageNameFromSpec(parsed.spec);
	if (!name) return Promise.resolve({ error: `cannot derive a package name from '${parsed.spec}'` });

	const flags = parsed.flags.filter(flag => flag !== '-y' && flag !== '--yes');
	const resolveArgs = ['-y', ...flags, '-p', parsed.spec, process.execPath, '-e', 'eval(process.env.INTELLIGENCE_BRIDGE_NPX_RESOLVER)'];

	return new Promise(resolve => {
		let stdout = '';
		let stderr = '';
		let done = false;
		let child;
		const finish = result => {
			if (done) return;
			done = true;
			clearTimeout(timer);
			if (child && child.exitCode === null && child.pid) killGroup(child.pid, 'SIGKILL');
			resolve(result);
		};
		const timer = setTimeout(
			() => finish({ error: `timed out after ${NPX_RESOLVE_TIMEOUT_MS / 1000}s` }),
			NPX_RESOLVE_TIMEOUT_MS
		);
		try {
			child = spawn(command, resolveArgs, {
				env: {
					...baseEnv,
					INTELLIGENCE_BRIDGE_NPX_PACKAGE: name,
					INTELLIGENCE_BRIDGE_NPX_RESOLVER: NPX_RESOLVER_SCRIPT,
				},
				stdio: ['ignore', 'pipe', 'pipe'],
				detached: true,
			});
		} catch (error) {
			finish({ error: error.message });
			return;
		}
		child.stdout.on('data', d => { stdout += d.toString('utf8'); });
		child.stderr.on('data', d => { stderr = (stderr + d.toString('utf8')).slice(-1024); });
		child.on('error', error => finish({ error: error.message }));
		child.on('close', code => {
			const line = stdout.split('\n').reverse().find(l => l.startsWith(NPX_RESOLVE_MARKER));
			const file = line ? line.slice(NPX_RESOLVE_MARKER.length).trim() : '';
			if (code !== 0 || file === '') {
				const detail = stderr.trim().replace(/\s+/g, ' ');
				finish({ error: `resolution exited (code=${code})${detail ? `: ${detail}` : ''}` });
				return;
			}
			if (!isNodeScript(file)) {
				finish({ error: `resolved bin is not a node script: ${file}` });
				return;
			}
			finish({ file, rest: parsed.rest });
		});
	});
}

const isNpxCommand = ['npx', 'npx.cmd'].includes(basename(command).toLowerCase());
let upstreamResolved = !isNpxCommand;

// Connections that arrive before resolution completes; replayed afterwards.
const pendingConnections = [];

if (isNpxCommand) {
	resolveNpxPackage().then(result => {
		if (result.file) {
			upstreamCommand = process.execPath;
			upstreamArgs = [result.file, ...result.rest];
			console.error(`MCP bridge: resolved npx package to ${result.file}; spawning upstreams with node.`);
		} else {
			console.error(`MCP bridge: npx package resolution failed (${result.error}); spawning upstreams through npx.`);
		}
		upstreamResolved = true;
		const queued = pendingConnections.splice(0);
		for (const entry of queued) {
			entry.socket.removeListener('error', entry.onError);
			entry.socket.removeListener('close', entry.onClose);
			if (!entry.socket.destroyed) handleConnection(entry.socket);
		}
		if (queued.length === 0) armExitIdleTimer();
		refillWarmPool();
	});
}

const server = net.createServer(socket => {
	authenticateClient(socket, () => acceptAuthenticated(socket));
});

function acceptAuthenticated(socket) {
	clearExitIdleTimer();
	if (upstreamResolved) {
		handleConnection(socket);
		return;
	}
	const entry = { socket, onError: () => {}, onClose: null };
	entry.onClose = () => {
		const index = pendingConnections.indexOf(entry);
		if (index !== -1) pendingConnections.splice(index, 1);
		if (pendingConnections.length === 0) armExitIdleTimer();
	};
	socket.on('error', entry.onError);
	socket.once('close', entry.onClose);
	pendingConnections.push(entry);
}

function handleConnection(socket) {
	clearExitIdleTimer();
	if (hasCapacity() && admissionQueue.length === 0) {
		acceptClient(socket);
		return;
	}
	// A queued client that resets must not crash the bridge with an
	// unhandled socket error; its 'close' handler dequeues it.
	const entry = { socket, timer: null, onError: () => {} };
	socket.on('error', entry.onError);
	entry.timer = setTimeout(() => {
		const index = admissionQueue.indexOf(entry);
		if (index !== -1) admissionQueue.splice(index, 1);
		socket.removeListener('error', entry.onError);
		if (!socket.destroyed) rejectBusy(socket);
	}, ADMISSION_WAIT_MS);
	socket.once('close', () => {
		clearTimeout(entry.timer);
		const index = admissionQueue.indexOf(entry);
		if (index !== -1) admissionQueue.splice(index, 1);
	});
	admissionQueue.push(entry);
	drainAdmissionQueue();
}

server.listen(port, '127.0.0.1', () => {
	const actualPort = server.address().port;
	const state = {
		pid: process.pid,
		port: actualPort,
		serverKey,
		instanceToken,
		authToken,
		command,
		args: commandArgs,
		startedAt: new Date().toISOString(),
	};

	writeStateFile(JSON.stringify(state, null, 2));
	armExitIdleTimer();
	const idleSummary = IDLE_TIMEOUT_MS === 0 ? 'disabled' : `${IDLE_TIMEOUT_MS / 1000}s`;
	console.error(
		`MCP bridge running on 127.0.0.1:${actualPort} ` +
		`(PID ${process.pid}, max-clients=${MAX_CLIENTS}, idle-timeout=${idleSummary}, ` +
		`exit-idle=${EXIT_IDLE_MS === 0 ? 'disabled' : `${EXIT_IDLE_MS / 1000}s`}, warm=${WARM_TARGET})`
	);
});

/**
 * Write the state file owner-only (0600) and atomically, so the auth token is
 * never readable by other users, even briefly.
 */
function writeStateFile(contents) {
	const tmp = `${stateFile}.${process.pid}.tmp`;
	try { unlinkSync(tmp); } catch {}
	writeFileSync(tmp, contents, { mode: 0o600, flag: 'wx' });
	chmodSync(tmp, 0o600);
	renameSync(tmp, stateFile);
}

function cleanup() {
	shuttingDown = true;
	try { unlinkSync(stateFile); } catch {}
	warmPool.length = 0;
	for (const entry of clients) {
		try { if (!entry.socket.destroyed) entry.socket.destroy(); } catch {}
	}
	clients.clear();
	// The bridge exits right after this, so there is no window for a graceful
	// SIGTERM-then-SIGKILL sequence; kill each upstream group outright.
	for (const child of upstreams) killGroup(child.pid, 'SIGKILL');
	upstreams.clear();
	try { server.close(); } catch {}
}

process.on('SIGTERM', () => { cleanup(); process.exit(0); });
process.on('SIGINT',  () => { cleanup(); process.exit(0); });
process.on('exit', cleanup);
