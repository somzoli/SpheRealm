import Guacamole from 'guacamole-common-js';

const root = document.getElementById('console');
const screen = document.getElementById('screen');
const status = document.getElementById('status');
const message = document.getElementById('message');
const { url, query, protocol } = root.dataset;

const ratio = window.devicePixelRatio || 1;
const size = () => [Math.floor(screen.clientWidth * ratio), Math.floor(screen.clientHeight * ratio)];

const tunnel = new Guacamole.WebSocketTunnel(url);
const client = new Guacamole.Client(tunnel);
const display = client.getDisplay();
const element = display.getElement();
screen.appendChild(element);

let failed = false;
function finish(text) {
    if (failed) return;
    failed = true;
    status.textContent = 'Disconnected';
    message.querySelector('p').textContent = text;
    message.hidden = false;
}

// https://guacamole.apache.org/doc/gug/protocol-reference.html#status-codes
const errors = {
    0x0201: 'The remote access gateway is busy.',
    0x0202: 'The computer did not answer in time.',
    0x0203: 'The computer reported an error and closed the connection.',
    0x0207: 'The computer cannot be reached from the gateway.',
    0x0208: 'The computer is not available.',
    0x0209: 'The session was replaced by another login.',
    0x020a: 'The session was closed after being idle.',
    0x020b: 'The session was closed by the computer.',
    0x0301: 'Login failed: wrong username, password or key.',
    0x0303: 'The computer refused this login.',
};
client.onerror = (error) => finish(errors[error.code] ?? error.message ?? 'The connection failed.');

// The client does not report problems of the tunnel itself: without this the page would wait forever.
let tunnelFailed = false;
tunnel.onerror = async () => {
    tunnelFailed = true;
    finish(tunnel.state === Guacamole.Tunnel.State.CONNECTING
        ? await gatewayProblem()
        : 'The connection to the remote access gateway was lost.');
};
tunnel.onstatechange = (state) => {
    if (state === Guacamole.Tunnel.State.CLOSED && !tunnelFailed) finish('The session has ended.');
};

/** Browsers hide why a WebSocket was refused, but a plain request to the same address shows it. */
async function gatewayProblem() {
    let code;
    try {
        code = (await fetch(url.replace(/^ws/, 'http'), { cache: 'no-store', signal: AbortSignal.timeout(5000) })).status;
    } catch {
        return 'The remote access gateway cannot be reached.';
    }
    if (code === 426) { // the answer of the gateway to anything but a WebSocket
        return 'The remote access gateway refused the connection: its REMOTE_GATEWAY_KEY differs from the key of the panel, or the login has expired.';
    }
    return [502, 503, 504].includes(code)
        ? `The remote access gateway is not running on the server (HTTP ${code}).`
        : `The web server does not forward /remote-gateway to the remote access gateway (HTTP ${code}).`;
}

client.onstatechange = (state) => {
    if (state === Guacamole.Client.State.CONNECTED) {
        status.textContent = 'Connected';
        resize();
    } else if (state === Guacamole.Client.State.DISCONNECTED) {
        finish('The session has ended.');
    }
};

function fit() {
    const width = display.getWidth();
    const height = display.getHeight();
    if (width && height) {
        display.scale(Math.min(screen.clientWidth / width, screen.clientHeight / height, protocol === 'vnc' ? 1 : 1 / ratio));
    }
}
display.onresize = fit;

let timer;
function resize() {
    clearTimeout(timer);
    timer = setTimeout(() => {
        client.sendSize(...size());
        fit();
    }, 200);
}
new ResizeObserver(resize).observe(screen);

const mouse = new Guacamole.Mouse(element);
mouse.onEach(['mousedown', 'mousemove', 'mouseup'], (event) => client.sendMouseState(event.state, true));
const touch = new Guacamole.Mouse.Touchscreen(element);
touch.onEach(['mousedown', 'mousemove', 'mouseup'], (event) => client.sendMouseState(event.state, true));

const keyboard = new Guacamole.Keyboard(document);
keyboard.onkeydown = (keysym) => {
    if (failed) return true;
    client.sendKeyEvent(1, keysym);
    return false;
};
keyboard.onkeyup = (keysym) => client.sendKeyEvent(0, keysym);
// Receives composed text (dead keys, input methods, mobile keyboards), which has no key events.
const sink = new Guacamole.InputSink();
document.body.appendChild(sink.getElement());
keyboard.listenTo(sink.getElement());
sink.focus();
window.addEventListener('blur', () => keyboard.reset());

// Clipboard access needs HTTPS (or localhost) and the permission of the user.
client.onclipboard = (stream, mimetype) => {
    if (!mimetype.startsWith('text/')) return;
    const reader = new Guacamole.StringReader(stream);
    let text = '';
    reader.ontext = (part) => (text += part);
    reader.onend = () => navigator.clipboard?.writeText(text).catch(() => {});
};
let lastClipboard = null;
async function sendClipboard() {
    const text = await navigator.clipboard?.readText().catch(() => null);
    if (!text || text === lastClipboard || failed) return;
    lastClipboard = text;
    const writer = new Guacamole.StringWriter(client.createClipboardStream('text/plain'));
    writer.sendText(text);
    writer.sendEnd();
}
window.addEventListener('focus', sendClipboard);

document.getElementById('fullscreen').addEventListener('click', () => {
    document.fullscreenElement ? document.exitFullscreen() : root.requestFullscreen();
});
document.getElementById('ctrl-alt-del').addEventListener('click', () => {
    const keys = [0xffe3, 0xffe9, 0xffff];
    keys.forEach((key) => client.sendKeyEvent(1, key));
    keys.reverse().forEach((key) => client.sendKeyEvent(0, key));
});
// Buttons must not keep the focus, or Enter and Space would press them again.
document.querySelectorAll('header button').forEach((button) => button.addEventListener('click', () => button.blur()));
window.addEventListener('pagehide', () => client.disconnect());

const [width, height] = size();
client.connect(`${query}&${new URLSearchParams({
    width,
    height,
    dpi: Math.round(96 * ratio),
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
})}`);
