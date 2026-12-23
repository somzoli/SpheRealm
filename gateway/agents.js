// Agents keep a WebSocket open to the gateway. Sessions of administrators and tunnels of
// guacd go through it:
//
//   browser  --/session-->  gateway  <--/agent--  agent
//   guacd    --TCP------->  gateway  <--/agent--  agent  --> 127.0.0.1:3389 of the computer
//
// Text messages are JSON. Binary ones start with a number (4 bytes): of a tunnel, or of the session
// of a browser that looks at the screen of the computer. Then comes the data.
import { randomUUID } from 'node:crypto';
import { createServer, isIP } from 'node:net';

const PING_EVERY = 30_000;
const MAX_SESSION = 8 * 3600_000;
const TUNNEL_WAIT = 15_000; // for guacd to use the tunnel
const MAX_WAITING = 32 * 1024 * 1024; // bytes a slow reader may leave in memory
const MAX_INPUT = 256; // keys and movements in one message
const MAX_REQUESTS = 64; // answers one browser may wait for
// Reading says nothing about what was changed, and the parts of a file would fill the log.
const NOT_LOGGED = /^(file\.(list|read|chunk)|\w+\.(list|read|info|stores|sources))$/;

export class Agents {
    constructor({ tunnelHost, log = console.log }) {
        this.tunnelHost = tunnelHost || '127.0.0.1';
        this.log = log;
        this.agents = new Map(); // id => { socket, since, sessions, streams, tunnels, next }
    }

    online() {
        return Object.fromEntries([...this.agents].map(([id, agent]) => [id, agent.since]));
    }

    record(event, details) {
        this.log(JSON.stringify({ time: new Date().toISOString(), event, ...details }));
    }

    // --------------------------------------------------------------------- Agents

    addAgent(socket, { agent: id, name }) {
        this.disconnect(id, 'Replaced by a new connection'); // the old one may be dead without knowing it
        const agent = { id, name, socket, since: Math.floor(Date.now() / 1000), sessions: new Map(), streams: new Map(), tunnels: new Map(), next: 1 };
        this.agents.set(id, agent);
        this.record('agent connected', { computer: name });

        keepAlive(socket);
        socket.on('message', (data, isBinary) => {
            try {
                isBinary ? this.fromStream(agent, data) : this.fromAgent(agent, JSON.parse(data));
            } catch (error) {
                this.record('agent error', { computer: name, error: error.message });
                socket.close(1002);
            }
        });
        socket.on('error', () => socket.terminate());
        socket.on('close', () => {
            if (this.agents.get(id) === agent) this.agents.delete(id);
            for (const session of agent.sessions.values()) session.browser?.close(4001, 'The agent disconnected');
            for (const tunnel of [...agent.tunnels.values()]) tunnel.end('The agent disconnected');
            this.record('agent disconnected', { computer: name });
        });
    }

    disconnect(id, reason = 'Removed in the panel') {
        const agent = this.agents.get(id);
        this.agents.delete(id);
        agent?.socket.close(1000, reason);
        // Does not wait for the answer of a dead connection.
        if (agent) setTimeout(() => agent.socket.terminate(), 2000).unref();
        return Boolean(agent);
    }

    /** Tell an agent to ask the panel for news. */
    check(id) {
        const agent = this.agents.get(id);
        if (agent) send(agent.socket, { t: 'check' });
        return Boolean(agent);
    }

    fromAgent(agent, message) {
        if (message.t === 'tunnel-open' || message.t === 'tunnel-end') {
            const tunnel = agent.tunnels.get(message.n);
            message.t === 'tunnel-open' ? tunnel?.opened(message) : tunnel?.end('The computer closed the connection');
            return;
        }
        const session = agent.sessions.get(message.s);
        if (!session?.browser) return;
        if (message.t === 'opened') {
            send(session.browser, { event: 'opened', notice: message.notice });
        } else if (message.t === 'notice') {
            send(session.browser, { event: 'notice', notice: message.notice });
        } else if (message.t === 'res') {
            session.waiting.delete(message.id);
            if (session.browser.bufferedAmount > MAX_WAITING) {
                session.browser.terminate();
                return;
            }
            send(session.browser, { id: message.id, ok: message.ok, data: message.data, error: message.error });
        }
    }

    // ------------------------------------------------------------------- Sessions

    openSession(agent, user, kind, browser = null) {
        const id = randomUUID();
        const waiting = new Set(); // numbers of the requests without an answer
        const number = agent.next++;
        agent.sessions.set(id, { browser, waiting });
        if (browser) agent.streams.set(number, browser);
        send(agent.socket, { t: 'open', s: id, n: number, user, kind }); // the agent shows the notice
        this.record('session opened', { computer: agent.name, user, kind });
        const close = () => {
            if (!agent.sessions.delete(id)) return;
            agent.streams.delete(number);
            send(agent.socket, { t: 'close', s: id });
            this.record('session closed', { computer: agent.name, user, kind });
        };
        return { id, waiting, close };
    }

    addBrowser(browser, { agent: id, user }) {
        const agent = this.agents.get(id);
        browser.on('error', () => browser.terminate());
        if (!agent) {
            browser.close(4001, 'The agent is not connected');
            return;
        }
        keepAlive(browser);
        const { id: session, waiting, close } = this.openSession(agent, user, 'management', browser);
        const limit = setTimeout(() => browser.close(4000, 'The session was open for too long'), MAX_SESSION);

        browser.on('message', (data) => {
            let request;
            try {
                request = JSON.parse(data);
            } catch {
                browser.close(1002);
                return;
            }
            const { id: number, op, args, input } = request ?? {};
            if (Array.isArray(input) && input.length <= MAX_INPUT) {
                // Not recorded: it contains what is typed, also passwords.
                send(agent.socket, { t: 'input', s: session, e: input });
                return;
            }
            if (!Number.isSafeInteger(number) || typeof op !== 'string' || waiting.size >= MAX_REQUESTS) {
                browser.close(1008);
                return;
            }
            waiting.add(number);
            if (!NOT_LOGGED.test(op)) {
                const { data: _, password: __, ...visible } = args ?? {};
                this.record('operation', { computer: agent.name, user, op, args: JSON.stringify(visible).slice(0, 500) });
            }
            send(agent.socket, { t: 'req', s: session, id: number, op, args });
        });
        browser.on('close', () => {
            clearTimeout(limit);
            close();
        });
    }

    // -------------------------------------------------------------------- Tunnels

    fromStream(agent, data) {
        const number = data.readUInt32BE(0);
        const browser = agent.streams.get(number);
        if (browser) {
            if (browser.bufferedAmount > MAX_WAITING) browser.terminate();
            else if (browser.readyState === browser.OPEN) browser.send(data.subarray(4), { binary: true });
            return;
        }
        const tunnel = agent.tunnels.get(number);
        if (!tunnel) return;
        tunnel.socket.write(data.subarray(4));
        if (tunnel.socket.writableLength > MAX_WAITING) tunnel.end('guacd is too slow');
    }

    /**
     * Open a port that leads to a service of the computer. It takes one connection, the one of
     * guacd, and only for a few seconds. Resolves to the address guacd has to use.
     */
    async openTunnel({ agent: id, user, port }) {
        const agent = this.agents.get(id);
        if (!agent) throw new Error('The agent is not connected.');

        const number = agent.next++;
        // Data of the computer (VNC and SSH speak first) has to wait for guacd.
        const early = [];
        const tunnel = { socket: { write: (data) => early.push(data), writableLength: 0, end() {} } };
        agent.tunnels.set(number, tunnel);
        const server = createServer({ pauseOnConnect: true });
        const { close: closeSession } = this.openSession(agent, user, 'desktop');
        let timer;
        tunnel.end = () => {
            if (!agent.tunnels.delete(number)) return;
            clearTimeout(timer);
            server.close();
            tunnel.socket.end();
            send(agent.socket, { t: 'tunnel-end', n: number });
            closeSession();
            tunnel.failed?.(new Error('The tunnel was closed.'));
        };

        try {
            await new Promise((resolve, reject) => {
                tunnel.failed = reject;
                tunnel.opened = ({ ok, error }) => (ok ? resolve() : reject(new Error(error)));
                timer = setTimeout(() => reject(new Error('The agent does not answer.')), TUNNEL_WAIT);
                send(agent.socket, { t: 'tunnel', n: number, port });
            });
            await new Promise((resolve, reject) => {
                server.once('error', reject);
                server.listen(0, isIP(this.tunnelHost) ? this.tunnelHost : '127.0.0.1', resolve);
            });
            const address = server.address();
            server.once('connection', (socket) => {
                server.close(); // nobody else
                clearTimeout(timer);
                socket.setNoDelay(true);
                early.forEach((data) => socket.write(data));
                tunnel.socket = socket;
                const head = Buffer.alloc(4);
                head.writeUInt32BE(number);
                socket.on('data', (data) => {
                    if (agent.socket.readyState !== agent.socket.OPEN) return;
                    socket.pause();
                    agent.socket.send(Buffer.concat([head, data]), () => socket.resume());
                });
                socket.on('error', () => tunnel.end());
                socket.on('close', () => tunnel.end());
                socket.resume();
            });
            clearTimeout(timer);
            timer = setTimeout(() => tunnel.end(), TUNNEL_WAIT);
            return { host: this.tunnelHost, port: address.port };
        } catch (error) {
            tunnel.failed = null;
            tunnel.end();
            throw error;
        }
    }
}

function send(socket, message) {
    if (socket.readyState === socket.OPEN) socket.send(JSON.stringify(message));
}

/** Also keeps proxies from closing a silent connection. */
function keepAlive(socket) {
    let alive = true;
    socket.on('pong', () => (alive = true));
    const timer = setInterval(() => {
        if (!alive) return socket.terminate();
        alive = false;
        socket.ping();
    }, PING_EVERY);
    socket.on('close', () => clearInterval(timer));
}
