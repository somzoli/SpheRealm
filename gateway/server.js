// WebSocket gateway between the browser and guacd. Start with: npm run gateway
//
// The panel signs and encrypts the connection, so the gateway opens nothing on its own:
// a query is accepted once, until it expires, and only with a valid signature.
import { createHmac, timingSafeEqual } from 'node:crypto';
import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import GuacamoleLite from 'guacamole-lite';

const envFile = fileURLToPath(new URL('../.env', import.meta.url));
if (existsSync(envFile)) {
    process.loadEnvFile(envFile); // does not override variables that are already set
}

const env = process.env;
if (!/^[0-9a-f]{64}$/i.test(env.REMOTE_GATEWAY_KEY ?? '')) {
    console.error('REMOTE_GATEWAY_KEY has to be 64 hexadecimal characters (openssl rand -hex 32).');
    process.exit(1);
}
const key = Buffer.from(env.REMOTE_GATEWAY_KEY, 'hex');
const used = new Map();

function isAllowed({ req }) {
    const query = new URL(req.url, 'http://gateway').searchParams;
    const [token, expires, signature] = ['token', 'expires', 'signature'].map((name) => query.get(name) ?? '');
    const now = Date.now() / 1000;

    const expected = createHmac('sha256', key).update(`${expires}.${token}`).digest();
    const given = Buffer.from(signature, 'hex');
    if (given.length !== expected.length || !timingSafeEqual(given, expected) || !(Number(expires) >= now)) {
        return false;
    }

    for (const [old, until] of used) {
        if (until < now) used.delete(old);
    }
    // Compare decoded bytes: the hex signature can be spelled in more than one way.
    const id = given.toString('hex');
    if (used.has(id)) {
        return false;
    }
    used.set(id, Number(expires));
    return true;
}

const host = env.REMOTE_GATEWAY_HOST || '127.0.0.1';
const port = Number(env.REMOTE_GATEWAY_PORT || 8090);

new GuacamoleLite(
    { host, port, verifyClient: isAllowed },
    { host: env.GUACD_HOST || '127.0.0.1', port: Number(env.GUACD_PORT || 4822) },
    { crypt: { cypher: 'AES-256-CBC', key }, log: { level: 'ERRORS' } },
);
console.log(`Remote access gateway listening on ${host}:${port}`);
