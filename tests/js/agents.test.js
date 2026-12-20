import assert from 'node:assert/strict';
import { once } from 'node:events';
import { connect } from 'node:net';
import { after, test } from 'node:test';
import { WebSocket, WebSocketServer } from 'ws';
import { Agents } from '../../gateway/agents.js';
import { bytes, crumbs, sorted } from '../../resources/js/agent/format.js';

// The agents here are plain WebSockets of the test: nothing is carried out.
const records = [];
const agents = new Agents({ log: (line) => records.push(JSON.parse(line)) });
const server = new WebSocketServer({ port: 0, host: '127.0.0.1' });
server.on('connection', (socket, { url }) => {
    const [kind, name] = url.slice(1).split('-');
    kind === 'agent' ? agents.addAgent(socket, { agent: name, name }) : agents.addBrowser(socket, { agent: name, user: 'Admin' });
});
await once(server, 'listening');
after(() => {
    server.clients.forEach((client) => client.terminate());
    server.close();
});

/** A WebSocket that keeps its messages: next() waits for one. */
async function open(path) {
    const socket = new WebSocket(`ws://127.0.0.1:${server.address().port}/${path}`);
    const messages = [];
    const waiting = [];
    socket.on('message', (data, binary) => {
        const message = binary ? data : JSON.parse(data);
        waiting.length ? waiting.shift()(message) : messages.push(message);
    });
    socket.next = () => (messages.length ? Promise.resolve(messages.shift()) : new Promise((resolve) => waiting.push(resolve)));
    socket.say = (message) => socket.send(JSON.stringify(message));
    socket.closed = once(socket, 'close');
    await once(socket, 'open');
    return socket;
}

test('answers only reach the session that asked', async () => {
    const agent = await open('agent-a');
    const one = await open('browser-a');
    const { s: first, user } = await agent.next();
    const two = await open('browser-a');
    const { s: second } = await agent.next();
    assert.equal(user, 'Admin');
    assert.notEqual(first, second);

    two.say({ id: 7, op: 'certificate.add', args: { store: 'own', password: 'titok' }, s: first, t: 'close' });
    const request = await agent.next();
    assert.deepEqual([request.t, request.s, request.id], ['req', second, 7]);
    agent.say({ t: 'res', s: second, id: 7, ok: true, data: 'done' });
    assert.equal((await two.next()).data, 'done');

    const entry = records.find(({ event }) => event === 'operation');
    assert.deepEqual([entry.user, entry.op], ['Admin', 'certificate.add']);
    assert.ok(!JSON.stringify(records).includes('titok'));

    one.close();
    assert.deepEqual(await agent.next(), { t: 'close', s: first });
    agent.close();
    const [code] = await two.closed;
    assert.equal(code, 4001);
    assert.deepEqual(agents.online(), {});
});

test('a computer without an agent is refused', async () => {
    const browser = await open('browser-nobody');
    const [code] = await browser.closed;
    assert.equal(code, 4001);
    await assert.rejects(agents.openTunnel({ agent: 'nobody', user: 'Admin', port: 22 }));
});

test('a tunnel carries the data of one connection', async () => {
    const agent = await open('agent-t');
    const opening = agents.openTunnel({ agent: 't', user: 'Admin', port: 5900 });
    assert.equal((await agent.next()).kind, 'desktop'); // the notice is shown for desktops too
    const { n, port } = await agent.next();
    assert.equal(port, 5900);
    const frame = (text) => Buffer.concat([Buffer.from([0, 0, 0, n]), Buffer.from(text)]);
    agent.say({ t: 'tunnel-open', n, ok: true });
    agent.send(frame('RFB ')); // before guacd has connected

    const address = await opening;
    const guacd = connect(address.port, address.host);
    let received = '';
    guacd.on('data', (data) => (received += data));
    await once(guacd, 'connect');
    guacd.write('hello');
    assert.deepEqual(await agent.next(), frame('hello'));
    agent.send(frame('003.008'));
    while (received !== 'RFB 003.008') await once(guacd, 'data');

    const other = connect(address.port, address.host);
    const refused = await Promise.race([once(other, 'error').then(() => true), once(other, 'data').then(() => false)]);
    assert.ok(refused);

    guacd.end();
    assert.deepEqual(await agent.next(), { t: 'tunnel-end', n });
    assert.equal((await agent.next()).t, 'close');
    agent.close();
});

test('a closed port of the computer is told', async () => {
    const agent = await open('agent-p');
    const opening = agents.openTunnel({ agent: 'p', user: 'Admin', port: 1 });
    await agent.next();
    const { n } = await agent.next();
    agent.say({ t: 'tunnel-open', n, ok: false, error: 'Nothing answers' });
    await assert.rejects(opening, /Nothing answers/);
    agent.close();
});

test('values are shown in a readable form', () => {
    assert.deepEqual([bytes(0), bytes(1536), bytes(null)], ['0 B', '1.5 kB', '']);
    assert.deepEqual(crumbs('C:\\Users\\a').map(([, path]) => path), ['C:\\', 'C:\\Users', 'C:\\Users\\a']);
    assert.deepEqual(crumbs('/var/log').map(([, path]) => path), ['/', '/var', '/var/log']);
    assert.deepEqual(sorted([{ a: 10 }, { a: null }, { a: 9 }], 'a', true).map(({ a }) => a), [10, 9, null]);
});
