// WebSocket gateway between the browser and guacd. Start with: npm run gateway
//
// The panel signs and encrypts the connection, so the gateway opens nothing on its own:
// a query is accepted once, until it expires, and only with a valid signature.
import { execFileSync } from 'node:child_process';
import { createHmac, timingSafeEqual } from 'node:crypto';
import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import GuacamoleLite from 'guacamole-lite';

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
    };
}

const config = readConfig();
if (!/^[0-9a-f]{64}$/i.test(config.key ?? '')) {
    console.error('The gateway key is missing or wrong: generate one in the panel (Settings, Remote access) and start the gateway again.');
    process.exit(1);
}
const key = Buffer.from(config.key, 'hex');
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

const host = config.gateway_host || '127.0.0.1';
const port = Number(config.gateway_port || 8090);

new GuacamoleLite(
    { host, port, verifyClient: isAllowed },
    { host: config.guacd_host || '127.0.0.1', port: Number(config.guacd_port || 4822) },
    { crypt: { cypher: 'AES-256-CBC', key }, log: { level: 'ERRORS' } },
);
console.log(`Remote access gateway listening on ${host}:${port}`);
