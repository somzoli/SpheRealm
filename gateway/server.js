// WebSocket gateway between the browser and guacd, and between the browser and the agents
// (agents.js). Start with: npm run gateway
//
// Everything is below one address, so the web server has to forward only /remote-gateway:
//   /remote-gateway          a desktop or terminal, through guacd
//   /remote-gateway/agent    an agent
//   /remote-gateway/session  the browser of an administrator who manages a computer with an agent
//   /remote-gateway/api      the panel itself, plain HTTP
//
// The panel signs and encrypts the connection, so the gateway opens nothing on its own:
// a query is accepted once, until it expires, and only with a valid signature.
import { execFileSync } from 'node:child_process';
import { createDecipheriv, createHmac, timingSafeEqual } from 'node:crypto';
import { existsSync } from 'node:fs';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import GuacamoleLite from 'guacamole-lite';
import { WebSocketServer } from 'ws';
import { Agents } from './agents.js';

const root = fileURLToPath(new URL('..', import.meta.url));

/** The panel knows its settings: the ones saved on the Settings page, or the ones in .env. */
function readConfig() {
    try {
        const output = execFileSync(process.env.PHP_BINARY || 'php', ['artisan', 'remote:config'], { cwd: root, encoding: 'utf8' });
        return JSON.parse(output.slice(output.indexOf('{')));
    } catch (error) {
        console.error(`The settings of the panel cannot be read, using .env: ${error.message}`);
    }
    if (existsSync(`${root}.env`)) {
        process.loadEnvFile(`${root}.env`); // does not override variables that are already set
    }
    const env = process.env;
    return {
        key: env.REMOTE_GATEWAY_KEY,
        gateway_host: env.REMOTE_GATEWAY_HOST,
        gateway_port: env.REMOTE_GATEWAY_PORT,
        guacd_host: env.GUACD_HOST,
        guacd_port: env.GUACD_PORT,
        tunnel_host: env.REMOTE_TUNNEL_HOST,
    };
}

const config = readConfig();
if (!/^[0-9a-f]{64}$/i.test(config.key ?? '')) {
    console.error('The gateway key is missing or wrong: generate one in the panel (Settings, Remote access) and start the gateway again.');
    process.exit(1);
}
const key = Buffer.from(config.key, 'hex');
const used = new Map();

/**
 * The token of a signed query, if it is valid and was not used yet. The purpose is part of the
 * signature, so a query for one thing does not open another.
 */
function redeem(url, purpose) {
    const query = url.searchParams;
    const [token, expires, signature] = ['token', 'expires', 'signature'].map((name) => query.get(name) ?? '');
    const now = Date.now() / 1000;

    const expected = createHmac('sha256', key).update(`${purpose && `${purpose}.`}${expires}.${token}`).digest();
    const given = Buffer.from(signature, 'hex');
    if (given.length !== expected.length || !timingSafeEqual(given, expected) || !(Number(expires) >= now)) {
        return null;
    }

    for (const [old, until] of used) {
        if (until < now) used.delete(old);
    }
    // Compare decoded bytes: the hex signature can be spelled in more than one way.
    const id = given.toString('hex');
    if (used.has(id)) {
        return null;
    }
    used.set(id, Number(expires));
    return token;
}

const decode = (token) => JSON.parse(Buffer.from(token, 'base64').toString());

/** The connection the panel encrypted for guacamole-lite. */
function decrypt(token) {
    const { iv, value } = decode(token);
    const decipher = createDecipheriv('aes-256-cbc', key, Buffer.from(iv, 'base64'));
    return JSON.parse(Buffer.concat([decipher.update(Buffer.from(value, 'base64')), decipher.final()]).toString());
}

const host = config.gateway_host || '127.0.0.1';
const port = Number(config.gateway_port || 8090);
const agents = new Agents({ tunnelHost: config.tunnel_host });
const tunnels = new Map(); // id of a connection => address of its tunnel

const guacamole = new GuacamoleLite(
    { server: undefined, noServer: true },
    { host: config.guacd_host || '127.0.0.1', port: Number(config.guacd_port || 4822) },
    { crypt: { cypher: 'AES-256-CBC', key }, log: { level: 'ERRORS' } },
    {
        processConnectionSettings(settings, callback) {
            if (!settings.agent) return callback(undefined, settings);
            const tunnel = tunnels.get(settings.agent.id);
            tunnels.delete(settings.agent.id);
            if (!tunnel) return callback(new Error('The tunnel is missing'));
            Object.assign(settings.connection, { hostname: tunnel.host, port: String(tunnel.port) });
            callback(undefined, settings);
        },
    },
).webSocketServer;
const sockets = new WebSocketServer({ noServer: true, maxPayload: 4 * 1024 * 1024 });

const accept = (server, request, socket, head) => new Promise((resolve) => {
    server.handleUpgrade(request, socket, head, resolve);
});

async function upgrade(request, socket, head) {
    const url = new URL(request.url, 'http://gateway');
    const purpose = url.pathname.match(/\/(agent|session)$/)?.[1] ?? '';
    const token = redeem(url, purpose);
    if (token === null) {
        socket.end('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
        return;
    }
    if (purpose) {
        const browser = await accept(sockets, request, socket, head);
        purpose === 'agent' ? agents.addAgent(browser, decode(token)) : agents.addBrowser(browser, decode(token));
        return;
    }

    const { agent } = decrypt(token);
    if (agent) {
        try {
            tunnels.set(agent.id, await agents.openTunnel(agent));
        } catch (error) {
            // As an error of guacd, so the page shows the text.
            const browser = await accept(sockets, request, socket, head);
            browser.send(`5.error,${error.message.length}.${error.message},3.512;`, () => browser.close());
            return;
        }
    }
    const browser = await accept(guacamole, request, socket, head);
    guacamole.emit('connection', browser, request);
}

/** Requests of the panel. */
function answer(url) {
    const token = redeem(url, 'api');
    if (token === null) return [401, {}];
    const { action, agent } = decode(token);
    if (action === 'online') return [200, agents.online()];
    if (action === 'check') return [200, { done: agents.check(agent) }];
    if (action === 'disconnect') return [200, { done: agents.disconnect(agent) }];
    return [404, {}];
}

const server = createServer((request, response) => {
    const url = new URL(request.url, 'http://gateway');
    if (url.pathname.endsWith('/api')) {
        const [status, body] = answer(url);
        response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(body));
        return;
    }
    response.writeHead(426, { 'Content-Type': 'text/plain' }).end('Upgrade Required');
});
server.on('upgrade', (request, socket, head) => {
    socket.on('error', () => socket.destroy());
    upgrade(request, socket, head).catch((error) => {
        console.error(`A connection was refused: ${error.message}`);
        socket.destroy();
    });
});
server.on('error', (error) => {
    console.error(`The gateway cannot listen on ${host}:${port}: ${error.message}`);
    process.exit(1);
});
server.listen(port, host, () => console.log(`Remote access gateway listening on ${host}:${port}`));
for (const signal of ['SIGTERM', 'SIGINT']) {
    process.on(signal, () => process.exit(0));
}
