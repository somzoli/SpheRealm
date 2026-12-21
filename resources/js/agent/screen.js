// Remote control: shows the screen of the computer and sends the mouse and the keyboard. A Linux
// computer without a desktop that can be shown gets a terminal instead.
import { keyEvents, readPart, toRgba, Wheel } from './input.js';
import { button, h } from './ui.js';

const MAC = /Mac|iPhone|iPad/.test(navigator.platform);
const QUALITIES = { fast: 'Fast', balanced: 'Balanced', sharp: 'Sharp' };
const REMEMBER = 'spherealm-agent-quality';

const inflate = async (data) => new Uint8ClampedArray(
    await new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate'))).arrayBuffer());

/** Resolves when an element has a size, or is not needed any more. */
const visible = async (element, over) => {
    while (!element.clientWidth && !over()) await new Promise((resolve) => setTimeout(resolve, 50));
};

export function screen({ call, input, run, say, computer }) {
    let about = {};
    let stopped = false;
    let queue = Promise.resolve();
    let shell = null; // the terminal, while there is one instead of the picture
    let moved = null; // newest place of the mouse that was not sent yet
    const wheel = new Wheel();

    const canvas = h('canvas', { className: 'sa-screen', tabIndex: 0, width: 16, height: 9, role: 'application',
        'aria-label': `Screen of ${computer}. Keys go to the computer while it has the focus.` });
    const context = canvas.getContext('2d', { alpha: false });
    const problem = h('div', { className: 'sa-message sa-problem', role: 'alert', hidden: true });
    const warning = h('p', { className: 'sa-warn', role: 'status', hidden: true });
    const displays = h('select', { className: 'sa-input', 'aria-label': 'Display', hidden: true, onchange: () => start() });
    const quality = h('select', { className: 'sa-input', 'aria-label': 'Quality', onchange: () => {
        localStorage.setItem(REMEMBER, quality.value);
        start();
    } }, Object.entries(QUALITIES).map(([value, label]) => h('option', { value }, label)));
    quality.value = QUALITIES[localStorage.getItem(REMEMBER)] ? localStorage.getItem(REMEMBER) : 'balanced';

    const desktop = button('Try the desktop', () => start(), '', 'screen');
    desktop.hidden = true;

    const press = (...codes) => {
        input([...codes.map((code) => ({ t: 'key', code, key: '', down: true })), ...codes.toReversed().map((code) => ({ t: 'key', code, key: '', down: false }))]);
        canvas.focus();
    };
    const combinations = {
        win32: {
            'Ctrl+Alt+Del': () => run(() => call('screen.secure')), 'Task Manager': () => press('ControlLeft', 'ShiftLeft', 'Escape'),
            'Windows key': () => press('MetaLeft'), 'Alt+Tab': () => press('AltLeft', 'Tab'), 'Alt+F4': () => press('AltLeft', 'F4'),
        },
        darwin: {
            'Spotlight': () => press('MetaLeft', 'Space'), 'Cmd+Tab': () => press('MetaLeft', 'Tab'), 'Cmd+Q': () => press('MetaLeft', 'KeyQ'),
            'Force quit': () => press('MetaLeft', 'AltLeft', 'Escape'), 'Lock': () => press('ControlLeft', 'MetaLeft', 'KeyQ'),
        },
        linux: {
            'Ctrl+Alt+Del': () => press('ControlLeft', 'AltLeft', 'Delete'), 'Super key': () => press('MetaLeft'),
            'Alt+Tab': () => press('AltLeft', 'Tab'), 'Alt+F4': () => press('AltLeft', 'F4'),
        },
    };
    const keys = h('select', { className: 'sa-input', 'aria-label': 'Send keys', onchange: () => {
        combinations[about.system]?.[keys.value]?.();
        keys.value = '';
    } });

    const paste = () => run(async () => {
        const text = await navigator.clipboard?.readText().catch(() => null);
        if (!text) throw new Error('There is no text on the clipboard, or the browser does not allow reading it.');
        if (shell) return shell.paste(text);
        for (let start = 0; start < text.length; start += 1000) input([{ t: 'type', text: text.slice(start, start + 1000) }]);
        canvas.focus();
    });
    const fullscreen = async () => {
        await frame.requestFullscreen();
        navigator.keyboard?.lock?.().catch(() => {}); // Chrome: also Alt+Tab, Esc and the like
        (shell ?? canvas).focus();
    };

    const bar = h('div', { className: 'sa-bar' }, displays, quality, keys, button('Type the clipboard', paste, '', 'clipboard'), button('Full screen', () => run(fullscreen), '', 'fullscreen'),
        button('Start again', () => (shell ? openTerminal() : start()), '', 'refresh'), desktop);
    const frame = h('div', { className: 'sa-frame' }, canvas);
    const note = h('p', { className: 'sa-note' }, 'Click the picture to use the keyboard there, and outside of it to get the keyboard back.');

    const start = () => run(async () => {
        problem.hidden = true;
        const answer = await call('screen.start', { display: Number(displays.value || 0), quality: quality.value });
        if (stopped) return;
        // An older agent answers nothing. Not awaited: this page is only shown when start() is done.
        if (answer?.terminal) openTerminal(answer.terminal);
        else closeTerminal();
    });

    /** @param reason why there is no picture. Without one it is only started again. */
    const openTerminal = (reason = null) => run(async () => {
        problem.hidden = true;
        if (reason) {
            warning.textContent = `${reason} This is a new terminal of the computer: log in with an account of the computer.`;
            warning.hidden = false;
        }
        if (!shell) {
            const { terminal } = await import('./terminal.js');
            if (stopped || shell) return;
            shell = terminal({ computer, input, ended() {
                problem.textContent = 'The terminal was closed. "Start again" opens a new one.';
                problem.hidden = false;
            } });
            for (const element of [displays, quality, keys]) element.hidden = true;
            desktop.hidden = false;
            if (document.fullscreenElement) await document.exitFullscreen();
            frame.replaceChildren(shell.element);
            note.textContent = 'Click outside of the terminal to get the keyboard back.';
        }
        await visible(shell.element, () => stopped || !shell);
        if (!stopped && shell) await call('terminal.start', shell.show());
    });

    function closeTerminal() {
        if (!shell) return;
        shell.stop();
        shell = null;
        frame.replaceChildren(canvas);
        quality.hidden = keys.hidden = false;
        desktop.hidden = warning.hidden = true;
        note.textContent = 'Click the picture to use the keyboard there, and outside of it to get the keyboard back.';
    }

    function tell(message) {
        if (message.error && message.terminal) {
            openTerminal(message.error);
            return;
        }
        if (message.error) {
            problem.textContent = message.error;
            problem.hidden = false;
            return;
        }
        if (message.system !== about.system) {
            keys.replaceChildren(h('option', { value: '' }, 'Send keys'), ...Object.keys(combinations[message.system] ?? {}).map((name) => h('option', { value: name }, name)));
        }
        about = message;
        problem.hidden = true;
        warning.hidden = !message.warning;
        warning.textContent = message.warning;
        displays.replaceChildren(...message.displays.map((name, index) => h('option', { value: index }, `Display ${name}`)));
        displays.value = message.display;
        displays.hidden = message.displays.length < 2;
        if (canvas.width !== message.width || canvas.height !== message.height) {
            canvas.width = message.width;
            canvas.height = message.height;
        }
    }

    // ------------------------------------------------------------------- Mouse

    const place = (event) => {
        // The picture keeps its shape, so in full screen there may be bars around it.
        const box = canvas.getBoundingClientRect();
        const scale = Math.min(box.width / canvas.width, box.height / canvas.height);
        const [width, height] = [canvas.width * scale, canvas.height * scale];
        const inside = (value) => Math.min(1, Math.max(0, value));
        return {
            x: inside((event.clientX - box.left - (box.width - width) / 2) / width),
            y: inside((event.clientY - box.top - (box.height - height) / 2) / height),
        };
    };
    const sendMove = () => {
        if (moved) input([{ t: 'move', ...moved }]);
        moved = null;
    };
    const click = (event, down) => {
        event.preventDefault();
        moved = null;
        if (down) canvas.focus();
        input([{ t: 'button', b: event.button, down, ...place(event) }]);
    };
    canvas.addEventListener('pointermove', (event) => {
        if (!moved) requestAnimationFrame(sendMove);
        moved = place(event);
    });
    // Further buttons, while one is held, are only told by the mouse events.
    canvas.addEventListener('pointerdown', (event) => canvas.setPointerCapture(event.pointerId));
    canvas.addEventListener('mousedown', (event) => click(event, true));
    canvas.addEventListener('mouseup', (event) => click(event, false));
    canvas.addEventListener('contextmenu', (event) => event.preventDefault());
    canvas.addEventListener('wheel', (event) => {
        event.preventDefault();
        const steps = wheel.steps(event);
        if (steps.dx || steps.dy) input([{ t: 'wheel', ...steps, ...place(event) }]);
    }, { passive: false });

    // ---------------------------------------------------------------- Keyboard

    const key = (event, down) => {
        event.preventDefault();
        event.stopPropagation(); // shortcuts of the panel
        const events = keyEvents(event, down, { mac: MAC, remoteMac: about.system === 'darwin' });
        if (events.length) input(events);
    };
    canvas.addEventListener('keydown', (event) => key(event, true));
    canvas.addEventListener('keyup', (event) => key(event, false));
    canvas.addEventListener('blur', () => input([{ t: 'release' }]));

    return {
        element: h('div', {}, bar, problem, warning, frame, note),
        load: start,
        stop() {
            if (stopped) return;
            stopped = true;
            if (document.fullscreenElement) document.exitFullscreen();
            call(shell ? 'terminal.stop' : 'screen.stop').catch(() => {}); // the connection may be gone already
            shell?.stop();
        },
        picture(buffer) {
            const kind = new Uint8Array(buffer)[0];
            if (kind === 2) {
                if (!stopped) shell?.write(new Uint8Array(buffer, 1));
                return;
            }
            if (kind === 0) {
                // In the same queue, so the size changes between the right pictures.
                queue = queue.then(() => !stopped && tell(JSON.parse(new TextDecoder().decode(new Uint8Array(buffer, 1)))));
                return;
            }
            const part = readPart(buffer);
            const pixels = inflate(part.data);
            pixels.catch(() => {}); // told below
            queue = queue.then(async () => {
                if (stopped) return;
                context.putImageData(new ImageData(toRgba(await pixels), part.width, part.height), part.x, part.y);
            }).catch((error) => say(`The picture cannot be shown: ${error.message}`, true)).then(() => {
                if (part.last && !stopped) input([{ t: 'ack' }]);
            });
        },
    };
}
