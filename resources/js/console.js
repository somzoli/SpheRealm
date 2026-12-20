import Guacamole from 'guacamole-common-js';
import { areaBetween, findDisplays } from './displays.js';

const root = document.getElementById('console');
const screen = document.getElementById('screen');
const status = document.getElementById('status');
const message = document.getElementById('message');
const { url, query, protocol, client: computer } = root.dataset;

const ratio = window.devicePixelRatio || 1;
const size = () => [Math.floor(screen.clientWidth * ratio), Math.floor(screen.clientHeight * ratio)];

const tunnel = new Guacamole.WebSocketTunnel(url);
const client = new Guacamole.Client(tunnel);
const display = client.getDisplay();
const element = display.getElement();
// Cuts the chosen display out of the picture.
const viewport = document.createElement('div');
viewport.id = 'viewport';
viewport.appendChild(element);
screen.appendChild(viewport);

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
        return 'The remote access gateway refused the connection: it has to be restarted after its key was changed, or the login has expired.';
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

/** The part of the picture to show: one display, or everything. */
function visibleArea() {
    const all = { x: 0, y: 0, width: display.getWidth(), height: display.getHeight() };
    // Areas belong to one arrangement of the displays: after a change everything is shown.
    return (!picking && displays.size === pictureSize() && displays.areas?.[displays.shown - 1]) || all;
}

function fit() {
    const area = visibleArea();
    if (area.width && area.height) {
        const scale = Math.min(screen.clientWidth / area.width, screen.clientHeight / area.height, protocol === 'vnc' ? 1 : 1 / ratio);
        display.scale(scale);
        viewport.style.width = `${area.width * scale}px`;
        viewport.style.height = `${area.height * scale}px`;
        // Guacamole.Mouse follows offsets but not transforms.
        element.style.left = `${-area.x * scale}px`;
        element.style.top = `${-area.y * scale}px`;
    }
    updateDisplayButtons();
}
display.onresize = fit;

// Displays of a Mac (VNC). The choice is remembered for each computer in the browser.
const displayButtons = [...document.querySelectorAll('#displays [data-display]')];
const adjustButton = document.getElementById('adjust-display');
const picker = document.getElementById('picker');
const pickerBox = document.getElementById('picker-box');
const storageKey = `console.displays.${computer}`;
let picking = false;
let displays = { shown: 0 }; // 0: all of them
if (protocol === 'vnc') {
    try {
        displays = JSON.parse(localStorage.getItem(storageKey)) ?? displays;
    } catch {
        // Storage is turned off or damaged: start with all displays.
    }
}

function pictureSize() {
    return `${display.getWidth()}x${display.getHeight()}`;
}

function saveDisplays() {
    try {
        localStorage.setItem(storageKey, JSON.stringify(displays));
    } catch {
        // Not remembered, but it works until the page is closed.
    }
}

function updateDisplayButtons() {
    const shown = displays.size === pictureSize() && displays.areas?.[displays.shown - 1] ? displays.shown : 0;
    displayButtons.forEach((button) => button.setAttribute('aria-pressed', String(Number(button.dataset.display) === shown)));
    adjustButton.hidden = !shown && !picking;
    adjustButton.textContent = picking ? 'Cancel' : 'Adjust';
}

function showDisplay(number) {
    if (!display.getWidth() || !display.getHeight()) return;
    picking = false;
    picker.hidden = true;
    if (number && (displays.size !== pictureSize() || !displays.adjusted)) {
        const canvas = display.flatten();
        const areas = findDisplays(canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height));
        displays = { size: pictureSize(), areas: areas ?? [] };
    }
    displays.shown = number;
    if (number && !displays.areas[number - 1]) {
        pick();
    } else {
        saveDisplays();
        fit();
    }
}

/** Show everything and let the user draw around the display. */
function pick() {
    picking = true;
    keyboard.reset();
    picker.querySelector('p').textContent = `Draw a rectangle around display ${displays.shown}. Esc: cancel`;
    pickerBox.hidden = true;
    picker.hidden = false;
    fit();
}

function cancelPick() {
    picking = false;
    picker.hidden = true;
    if (!displays.areas[displays.shown - 1]) displays.shown = 0;
    fit();
}

displayButtons.forEach((button) => button.addEventListener('click', () => showDisplay(Number(button.dataset.display))));
adjustButton.addEventListener('click', () => (picking ? cancelPick() : pick()));

let corner = null;
picker.addEventListener('pointerdown', (event) => {
    event.preventDefault(); // keeps the focus where the keyboard is read
    picker.setPointerCapture(event.pointerId);
    corner = { x: event.clientX, y: event.clientY };
});
picker.addEventListener('pointermove', (event) => {
    if (!corner) return;
    const bounds = picker.getBoundingClientRect();
    pickerBox.style.left = `${Math.min(corner.x, event.clientX) - bounds.left}px`;
    pickerBox.style.top = `${Math.min(corner.y, event.clientY) - bounds.top}px`;
    pickerBox.style.width = `${Math.abs(corner.x - event.clientX)}px`;
    pickerBox.style.height = `${Math.abs(corner.y - event.clientY)}px`;
    pickerBox.hidden = false;
});
picker.addEventListener('pointercancel', () => {
    corner = null;
    pickerBox.hidden = true;
});
picker.addEventListener('pointerup', (event) => {
    if (!corner) return;
    const bounds = viewport.getBoundingClientRect();
    const point = ({ x, y }) => ({ x: (x - bounds.left) / display.getScale(), y: (y - bounds.top) / display.getScale() });
    const area = areaBetween(point(corner), point({ x: event.clientX, y: event.clientY }), display.getWidth(), display.getHeight());
    corner = null;
    pickerBox.hidden = true;
    if (!area) return; // only a click: try again

    if (displays.size !== pictureSize()) {
        displays = { shown: displays.shown, size: pictureSize(), areas: [] };
    }
    displays.areas[displays.shown - 1] = area;
    displays.adjusted = true;
    picking = false;
    picker.hidden = true;
    saveDisplays();
    fit();
});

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
    if (picking) {
        if (keysym === 0xff1b) cancelPick();
        return false;
    }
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
