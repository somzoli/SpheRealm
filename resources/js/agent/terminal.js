// A terminal of the computer, for Linux without a desktop that can be shown. Only loaded when it is needed.
import { FitAddon } from '@xterm/addon-fit';
import { Terminal } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';
import { h } from './ui.js';

const PART = 16 * 1024; // characters in one message

/** @param events { input(events), ended() } */
export function terminal({ computer, input, ended }) {
    const term = new Terminal({ cursorBlink: true, fontSize: 14, fontFamily: 'ui-monospace, Menlo, Consolas, monospace', scrollback: 5000, theme: { background: '#0b0f19' } });
    const fit = new FitAddon();
    term.loadAddon(fit);
    const element = h('div', { className: 'sa-terminal', role: 'application', 'aria-label': `Terminal of ${computer}` });
    // Shortcuts of the panel must not react to what is typed here.
    element.addEventListener('keydown', (event) => event.stopPropagation());
    const watcher = new ResizeObserver(() => element.clientWidth && fit.fit());
    let open = false;

    term.onData((data) => {
        for (let start = 0; start < data.length && open; start += PART) input([{ t: 'data', data: data.slice(start, start + PART) }]);
    });
    term.onResize(({ cols, rows }) => open && input([{ t: 'size', cols, rows }]));

    return {
        element,
        /** It has to be visible by now, because its size decides how many letters fit. */
        show() {
            if (!term.element) {
                term.open(element);
                watcher.observe(element);
            }
            term.reset();
            fit.fit();
            open = true;
            term.focus();
            return { cols: term.cols, rows: term.rows };
        },
        write(data) {
            if (data.length) {
                term.write(data);
            } else if (open) {
                open = false;
                ended();
            }
        },
        paste: (text) => {
            term.paste(text);
            term.focus();
        },
        focus: () => term.focus(),
        stop() {
            open = false;
            watcher.disconnect();
            term.dispose();
        },
    };
}
