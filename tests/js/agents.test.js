import assert from 'node:assert/strict';
import { once } from 'node:events';
import { connect } from 'node:net';
import { after, test } from 'node:test';
import { WebSocket, WebSocketServer } from 'ws';
import { Agents } from '../../gateway/agents.js';
import { bytes, crumbs, sorted } from '../../resources/js/agent/format.js';
import { ask } from '../../resources/js/agent/ui.js';
import { keyEvents, readPart, toRgba, Wheel } from '../../resources/js/agent/input.js';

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
    agent.say({ t: 'notice', s: second, notice: 'shown' });
    assert.deepEqual(await two.next(), { event: 'notice', notice: 'shown' });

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

test('the screen only reaches the browser that looks at it, and typing is not recorded', async () => {
    const agent = await open('agent-s');
    const one = await open('browser-s');
    const { n: first } = await agent.next();
    const two = await open('browser-s');
    const { s, n: second } = await agent.next();
    assert.notEqual(first, second);

    agent.send(Buffer.from([0, 0, 0, second, 1, 2, 3]));
    assert.deepEqual([...(await two.next())], [1, 2, 3]);
    two.say({ input: [{ t: 'type', text: 'jelszo123' }] });
    assert.deepEqual(await agent.next(), { t: 'input', s, e: [{ t: 'type', text: 'jelszo123' }] });
    assert.ok(!JSON.stringify(records).includes('jelszo123'));

    agent.send(Buffer.from([0, 0, 0, first, 9]));
    assert.deepEqual([...(await one.next())], [9]); // and nothing of the other one
    two.close();
    await agent.next();
    agent.send(Buffer.from([0, 0, 0, second, 1])); // nobody is there any more
    agent.send(Buffer.from([0, 0, 0, first, 8]));
    assert.deepEqual([...(await one.next())], [8]);
    agent.close();
});

test('characters are typed, shortcuts are pressed', () => {
    const event = (key, code, held = {}) => ({ key, code, getModifierState: (name) => name === 'AltGraph' && Boolean(held.altGraph), ...held });
    const pc = { mac: false, remoteMac: false };
    assert.deepEqual(keyEvents(event('ő', 'BracketLeft'), true, pc), [{ t: 'type', text: 'ő' }]);
    // Alt Gr arrives as Ctrl and Alt on Windows
    assert.deepEqual(keyEvents(event('@', 'KeyV', { ctrlKey: true, altKey: true, altGraph: true }), true, pc), [{ t: 'type', text: '@' }]);
    assert.deepEqual(keyEvents(event('z', 'KeyY', { ctrlKey: true }), true, pc), [{ t: 'key', code: 'KeyY', key: 'z', down: true }]);
    assert.equal(keyEvents(event('Enter', 'Enter'), true, pc)[0].t, 'key');
    // From a Mac: Command is Control, and the end of the key is never told
    const copy = keyEvents(event('c', 'KeyC', { metaKey: true }), true, { mac: true, remoteMac: false });
    assert.deepEqual(copy.map(({ down }) => down), [true, false]);
    assert.equal(keyEvents(event('Meta', 'MetaLeft', { metaKey: true }), true, { mac: true, remoteMac: false })[0].code, 'ControlLeft');
    assert.equal(keyEvents(event('Meta', 'MetaLeft', { metaKey: true }), true, { mac: true, remoteMac: true })[0].code, 'MetaLeft');
    assert.deepEqual(keyEvents(event('Dead', 'Quote'), true, pc), []);
});

test('parts of the picture are read', () => {
    const part = readPart(new Uint8Array([1, 1, 0, 64, 1, 0, 0, 2, 0, 1, 7, 8]).buffer);
    assert.deepEqual({ ...part, data: [...part.data] }, { last: true, x: 64, y: 256, width: 2, height: 1, data: [7, 8] });
    assert.deepEqual([...toRgba(new Uint8ClampedArray([1, 2, 3, 0, 250, 251, 252, 9]))], [3, 2, 1, 255, 252, 251, 250, 255]);
    const wheel = new Wheel();
    assert.equal(wheel.steps({ deltaX: 0, deltaY: 60, deltaMode: 0 }).dy, 0);
    assert.equal(wheel.steps({ deltaX: 0, deltaY: 60, deltaMode: 0 }).dy, 1);
});

test('values are shown in a readable form', () => {
    assert.deepEqual([bytes(0), bytes(1536), bytes(null)], ['0 B', '1.5 kB', '']);
    assert.deepEqual(crumbs('C:\\Users\\a').map(([, path]) => path), ['C:\\', 'C:\\Users', 'C:\\Users\\a']);
    assert.deepEqual(crumbs('/var/log').map(([, path]) => path), ['/', '/var', '/var/log']);
    assert.deepEqual(sorted([{ a: 10 }, { a: null }, { a: 9 }], 'a', true).map(({ a }) => a), [10, 9, null]);
});

test('a question without a field can be answered', async () => {
    // Only as much of a page as the dialog needs.
    let dialog;
    class Element extends EventTarget {
        append() {}
        remove() {}
        setAttribute() {}
        select() {}
        showModal() {}
    }
    globalThis.document = { createElement: (tag) => (tag === 'dialog' ? (dialog = new Element()) : new Element()), body: new Element() };
    try {
        for (const [options, value, expected] of [[{}, 'ok', true], [{}, '', null], [{ input: 'name' }, 'ok', 'name']]) {
            const answer = ask('Restart PC?', 'Work is lost.', options);
            if (options.input) Object.defineProperty(Element.prototype, 'value', { value: options.input, configurable: true });
            dialog.returnValue = value;
            dialog.dispatchEvent(new Event('close'));
            assert.equal(await answer, expected);
        }
    } finally {
        delete globalThis.document;
    }
});
