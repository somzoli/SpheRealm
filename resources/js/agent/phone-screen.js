// The screen of a phone. Its user is asked every time and can stop it, and it can only be looked at:
// apps that control Android are blocked by Google when they are not installed from a store.
import { button, h } from './ui.js';

const QUALITIES = { fast: 'Fast', balanced: 'Balanced', sharp: 'Sharp' };
const REMEMBER = 'spherealm-agent-quality';

export function mirror({ call, input, run, say, computer }) {
    let stopped = false; // another tab is open
    let state = 'idle'; // idle, asked, shown
    let queue = Promise.resolve();

    const canvas = h('canvas', { className: 'sa-screen', width: 9, height: 16, role: 'img', 'aria-label': `Screen of ${computer}` });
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
        note.textContent = {
            idle: 'The user gets a notification and has to allow it on the device. The screen can be seen, but not controlled.',
            asked: 'Waiting for the user to allow it on the device…',
            shown: 'The user can stop it at any time. Apps can hide their content, for example a bank or a password: that stays black.',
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
    show('idle');

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, start, end, quality, full), problem, frame, note),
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
                    const { error } = JSON.parse(new TextDecoder().decode(new Uint8Array(buffer, 1)));
                    if (stopped || !error || state === 'idle') return;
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
