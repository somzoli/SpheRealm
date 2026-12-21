// The screen of a phone. Its user is asked every time and can stop it. Where the user has turned on
// remote control in the app, it can also be touched: a finger is sent when it is lifted.
import { Wheel } from './input.js';
import { button, h } from './ui.js';

const QUALITIES = { fast: 'Fast', balanced: 'Balanced', sharp: 'Sharp' };
const REMEMBER = 'spherealm-agent-quality';
const MOST_POINTS = 200; // of one stroke of the finger
const ACTIONS = { back: 'Back', home: 'Home', recents: 'Recent apps', notifications: 'Notifications', lock: 'Lock' };

/** Fewer points of a long stroke, the first and the last are kept. */
export function thin(points, most = MOST_POINTS) {
    if (points.length <= most) return points;
    const step = (points.length - 1) / (most - 1);
    return Array.from({ length: most }, (_, index) => points[Math.round(index * step)]);
}

export function mirror({ call, input, run, say, computer }) {
    let stopped = false; // another tab is open
    let state = 'idle'; // idle, asked, shown
    let queue = Promise.resolve();
    let control = false; // allowed by the user and turned on in the app
    let stroke = null; // points of the finger that is down
    const wheel = new Wheel();

    const canvas = h('canvas', { className: 'sa-screen', width: 9, height: 16, tabIndex: 0, role: 'img', 'aria-label': `Screen of ${computer}` });
    const context = canvas.getContext('2d', { alpha: false });
    const problem = h('div', { className: 'sa-message sa-problem', role: 'alert', hidden: true });
    const note = h('p', { className: 'sa-note', role: 'status' });
    const frame = h('div', { className: 'sa-frame' }, canvas);
    const quality = h('select', { className: 'sa-input', 'aria-label': 'Quality', onchange: () => {
        localStorage.setItem(REMEMBER, quality.value);
        if (state !== 'idle') run(ask);
    } }, Object.entries(QUALITIES).map(([value, label]) => h('option', { value }, label)));
    quality.value = QUALITIES[localStorage.getItem(REMEMBER)] ? localStorage.getItem(REMEMBER) : 'balanced';

    const show = (next) => {
        state = next;
        start.hidden = state !== 'idle';
        end.hidden = state === 'idle';
        end.textContent = state === 'asked' ? 'Cancel' : 'Stop';
        full.hidden = frame.hidden = state !== 'shown';
        if (state !== 'shown') control = false;
        actions.hidden = paste.hidden = !control;
        canvas.classList.toggle('sa-touch', control);
        canvas.setAttribute('role', control ? 'application' : 'img');
        note.textContent = {
            idle: 'The user gets a notification and has to allow it on the device. The screen can be seen, but not controlled.',
            asked: 'Waiting for the user to allow it on the device…',
            shown: control
                ? 'Click or drag to touch, the wheel scrolls, right click is Back. Click the picture to type there. The user can stop it at any time.'
                : 'Only looking: to control it, its user has to turn on remote control in the app. The user can stop it at any time. Apps can hide their content, for example a bank or a password: that stays black.',
        }[state];
    };
    const ask = async () => {
        problem.hidden = true;
        if (state === 'idle') show('asked');
        try {
            await call('screen.start', { quality: quality.value });
        } catch (error) {
            show('idle');
            throw /cannot do this/.test(error.message) ? new Error('This version of the app cannot show the screen. Install the new version on the device.') : error;
        }
    };
    const finish = async () => {
        show('idle');
        await call('screen.stop');
    };
    const start = button('Ask to see the screen', () => run(ask), 'sa-primary', 'phone');
    const end = button('Stop', () => run(finish));
    const full = button('Full screen', () => run(() => frame.requestFullscreen()), '', 'fullscreen');
    const send = (event) => input([event]);
    const actions = h('div', { className: 'sa-bar' }, Object.entries(ACTIONS).map(([name, label]) => button(label, () => {
        send({ t: 'action', name });
        canvas.focus();
    })));
    const paste = button('Type the clipboard', () => run(async () => {
        const text = await navigator.clipboard?.readText().catch(() => null);
        if (!text) throw new Error('There is no text on the clipboard, or the browser does not allow reading it.');
        send({ t: 'type', text: text.slice(0, 1000) });
        canvas.focus();
    }), '', 'clipboard');
    show('idle');

    // ------------------------------------------------------------------ Touch

    const place = (event) => {
        // The picture keeps its shape, so there may be bars around it.
        const box = canvas.getBoundingClientRect();
        const scale = Math.min(box.width / canvas.width, box.height / canvas.height);
        const [width, height] = [canvas.width * scale, canvas.height * scale];
        const inside = (value) => Math.min(1, Math.max(0, value));
        return [inside((event.clientX - box.left - (box.width - width) / 2) / width), inside((event.clientY - box.top - (box.height - height) / 2) / height)];
    };
    canvas.addEventListener('pointerdown', (event) => {
        canvas.focus();
        if (!control || event.button !== 0) return;
        event.preventDefault();
        canvas.setPointerCapture(event.pointerId);
        stroke = { started: performance.now(), points: [[...place(event), 0]] };
    });
    canvas.addEventListener('pointermove', (event) => {
        if (!stroke) return;
        const point = [...place(event), Math.round(performance.now() - stroke.started)];
        const last = stroke.points.at(-1);
        if (Math.hypot(point[0] - last[0], point[1] - last[1]) > 0.003) stroke.points.push(point);
    });
    const lift = (event) => {
        if (!stroke) return;
        stroke.points.push([...place(event), Math.round(performance.now() - stroke.started)]);
        send({ t: 'swipe', points: thin(stroke.points) });
        stroke = null;
    };
    canvas.addEventListener('pointerup', lift);
    canvas.addEventListener('pointercancel', () => (stroke = null));
    canvas.addEventListener('contextmenu', (event) => event.preventDefault());
    canvas.addEventListener('mouseup', (event) => {
        if (control && event.button === 1) send({ t: 'action', name: 'home' });
        if (control && event.button === 2) send({ t: 'action', name: 'back' });
    });
    canvas.addEventListener('wheel', (event) => {
        if (!control) return;
        event.preventDefault();
        const { dy } = wheel.steps(event);
        const [x, y] = place(event);
        if (dy) send({ t: 'wheel', dy, x, y });
    }, { passive: false });
    canvas.addEventListener('keydown', (event) => {
        if (!control || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key.length === 1 || ['Backspace', 'Enter', 'Escape'].includes(event.key)) {
            event.preventDefault();
            event.stopPropagation(); // shortcuts of the panel
            send(event.key.length === 1 ? { t: 'type', text: event.key } : { t: 'key', key: event.key });
        }
    });

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, start, end, quality, full, paste), actions, problem, frame, note),
        load() {},
        stop() {
            if (stopped) return;
            stopped = true;
            if (document.fullscreenElement) document.exitFullscreen();
            if (state !== 'idle') call('screen.stop').catch(() => {}); // the connection may be gone already
            show('idle'); // after a lost connection this is still visible
        },
        picture(buffer) {
            const kind = new Uint8Array(buffer)[0];
            if (kind === 0) {
                queue = queue.then(() => {
                    const message = JSON.parse(new TextDecoder().decode(new Uint8Array(buffer, 1)));
                    if (stopped || state === 'idle') return;
                    if ('control' in message) {
                        control = message.control;
                        if (state === 'shown') show('shown');
                    }
                    const { error } = message;
                    if (!error) return;
                    if (document.fullscreenElement) document.exitFullscreen();
                    show('idle');
                    problem.textContent = error;
                    problem.hidden = false;
                });
                return;
            }
            if (kind !== 3) return;
            queue = queue.then(async () => {
                if (stopped || state === 'idle') return;
                const picture = await createImageBitmap(new Blob([new Uint8Array(buffer, 1)], { type: 'image/jpeg' }));
                if (canvas.width !== picture.width || canvas.height !== picture.height) {
                    canvas.width = picture.width;
                    canvas.height = picture.height;
                }
                context.drawImage(picture, 0, 0);
                picture.close();
                if (state === 'asked') show('shown');
            }).catch((error) => say(`The picture cannot be shown: ${error.message}`, true)).then(() => {
                if (!stopped) input([{ t: 'ack' }]);
            });
        },
    };
}
