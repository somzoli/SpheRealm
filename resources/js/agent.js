// <spherealm-agent>: manages a computer through its agent.
import { Connection } from './agent/connection.js';
import { date } from './agent/format.js';
import { mirror } from './agent/phone-screen.js';
import { screen } from './agent/screen.js';
import { button, h, icon } from './agent/ui.js';
import * as others from './agent/views.js';

const views = { ...others, mirror, screen };
const TABS = {
    overview: 'Overview', screen: 'Remote control', processes: 'Processes', services: 'Services', logs: 'Logs',
    files: 'Files', certificates: 'Certificates', settings: 'Settings',
};

// The app on a phone tells about the device and shows its screen, but controls nothing.
const MOBILE_TABS = { device: 'Overview', mirror: 'Screen', apps: 'Apps' };
// Tabs that also work with what the agent told last, while it is not connected.
const KEPT = { overview: 'system.info', device: 'system.info', apps: 'app.list' };
const NOT_CONNECTED = 4001; // gateway/agents.js
const LOOK_EVERY = 15_000;
const ICONS = { device: 'phone', mirror: 'screen' }; // of the tabs with another name

class SpheRealmAgent extends HTMLElement {
    connectedCallback() {
        this.names = this.dataset.mobile === '1' ? MOBILE_TABS : TABS;
        this.status = h('div', { className: 'sa-status', role: 'status' });
        this.message = h('div', { className: 'sa-message', role: 'alert', hidden: true });
        this.tabs = h('div', { className: 'sa-tabs', role: 'tablist', onkeydown: (event) => this.#arrows(event) }, Object.entries(this.names).map(([name, label]) => h('button', {
            type: 'button', role: 'tab', id: `sa-tab-${name}`, 'aria-controls': 'sa-panel', onclick: () => this.#show(name),
        }, icon(ICONS[name] ?? name), label)));
        this.stored = h('div', { className: 'sa-stored', role: 'status', hidden: true });
        this.panel = h('div', { id: 'sa-panel', className: 'sa-panel', role: 'tabpanel' });
        this.replaceChildren(h('div', { className: 'sa-head' }, this.tabs, this.status), this.stored, this.message, this.panel);
        this.#open();
    }

    disconnectedCallback() {
        this.gone = true;
        clearTimeout(this.looking);
        this.view?.stop?.();
        this.connection?.close();
    }

    #state(kind, text, ...more) {
        this.status.replaceChildren(h('span', { className: `sa-state ${kind && `sa-is-${kind}`}` }, text), ...more);
    }

    /** What the user of the computer knows about it. Only files, remote control and terminals are told to them. */
    #told(notice) {
        const told = {
            '': '',
            shown: 'The user sees a notice about it.',
            terminal: 'The users logged in on a terminal were told about it.',
            nobody: 'Nobody is logged in on the computer, so there is no notice.',
        }[notice ?? ''];
        this.#state('good', 'Connected', told ?? h('span', { className: 'sa-bad' }, notice));
    }

    async #open() {
        this.gone = false;
        clearTimeout(this.looking);
        this.message.hidden = true;
        this.#state('', 'Connecting…');
        this.connection = new Connection({
            opened: (notice) => {
                this.#live(true);
                this.#told(notice);
                this.#show(this.names[location.hash.slice(1)] ? location.hash.slice(1) : Object.keys(this.names)[0]);
            },
            notice: (notice) => this.#told(notice),
            picture: (data) => this.view?.picture?.(data),
            closed: (reason, code) => {
                this.view?.stop?.();
                this.#state('bad', 'Disconnected', reason || 'The connection was lost.', button('Connect again', () => this.#open(), '', 'refresh'));
                this.#showStored(code === NOT_CONNECTED);
            },
        });
        try {
            const url = await (await this.#page()).call('connection');
            if (!this.gone) this.connection.open(url);
        } catch {
            this.#state('bad', 'Disconnected', 'The panel does not answer.', button('Try again', () => this.#open(), '', 'refresh'));
        }
    }

    /** The other tabs need the agent, so they are off without it. */
    #live(live) {
        this.offline = !live;
        if (live) this.stored.hidden = true;
        for (const tab of this.tabs.children) tab.disabled = !live && !KEPT[tab.id.slice('sa-tab-'.length)];
    }

    /** Without a connection: what the agent told last. A tab that is not stored stays as it was. */
    async #showStored(wait) {
        const connection = this.connection;
        const current = () => !this.gone && this.connection === connection; // not connected again meanwhile
        this.#live(false);
        try {
            this.known = await (await this.#page()).call('lastKnown');
        } catch {
            return; // the panel does not answer either
        }
        if (!current()) return;
        const [open, asked] = [this.#selected(), location.hash.slice(1)];
        if (!open || KEPT[open]) await this.#show(open ?? (this.names[asked] && KEPT[asked] ? asked : Object.keys(this.names)[0]));
        if (wait && current()) this.#look(current);
    }

    #selected() {
        return [...this.tabs.children].find((tab) => tab.getAttribute('aria-selected') === 'true')?.id.slice('sa-tab-'.length);
    }

    /** Connect again when the agent is back, but not under a tab that is not stored: it would lose what it shows. */
    #look(current) {
        this.looking = setTimeout(async () => {
            let online = false;
            try {
                online = !document.hidden && KEPT[this.#selected()] && await (await this.#page()).call('isOnline');
            } catch {
                // the panel is not available: later
            }
            if (current()) online ? this.#open() : this.#look(current);
        }, LOOK_EVERY);
    }

    /** Ask the agent, and keep the answer for the time when it is not connected. */
    async #call(op, args) {
        const data = await this.connection.call(op, args);
        if (Object.values(KEPT).includes(op)) {
            this.#page().then((page) => page.call('keep', op, JSON.stringify(data))).catch(() => {}); // the agent also sends it
        }
        return data;
    }

    /** The Livewire component of the page. This script may run before Livewire has started. */
    async #page() {
        for (let tries = 0; tries < 100; tries++) {
            const page = window.Livewire?.find(this.closest('[wire\\:id]')?.getAttribute('wire:id'));
            if (page) return page;
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        throw new Error('Livewire did not start.');
    }

    async #show(name) {
        this.view?.stop?.();
        this.message.hidden = true;
        for (const tab of this.tabs.children) {
            const active = tab.id === `sa-tab-${name}`;
            tab.setAttribute('aria-selected', active);
            tab.tabIndex = active ? 0 : -1;
        }
        this.panel.setAttribute('aria-labelledby', `sa-tab-${name}`);
        history.replaceState(history.state, '', `#${name}`);

        const known = this.offline ? this.known?.[KEPT[name]] : null;
        this.stored.hidden = !this.offline;
        if (this.offline) {
            this.stored.replaceChildren(icon('clock'), known ? `The device is not connected. Last known data, from ${date(known.at)}.` : 'The device is not connected, and nothing is stored about it yet.');
            if (!known) {
                this.view = null;
                this.panel.replaceChildren();
                return;
            }
        }
        const view = this.view = views[name]({
            known: known?.at ?? null,
            computer: this.dataset.computer,
            unix: this.dataset.unix === '1',
            call: (op, args) => (known ? Promise.resolve(known.data) : this.#call(op, args)),
            input: (events) => this.connection.input(events),
            run: (work) => this.#run(work),
            say: (text, problem) => this.#say(text, problem),
        });
        view.element.hidden = true;
        const waiting = h('div', { className: 'sa-loading', role: 'status', 'aria-label': 'Loading' }, h('span'), h('span'), h('span'));
        this.panel.replaceChildren(waiting, view.element);
        await this.#run(() => view.load());
        if (this.view === view) {
            waiting.remove();
            view.element.hidden = false;
        } else {
            view.stop?.(); // another tab was opened meanwhile
        }
    }

    async #run(work) {
        try {
            await work();
        } catch (error) {
            this.#say(error.message, true);
        }
    }

    #say(text, problem = false) {
        clearTimeout(this.timer);
        this.message.textContent = text;
        this.message.classList.toggle('sa-problem', problem);
        this.message.hidden = false;
        if (!problem) this.timer = setTimeout(() => (this.message.hidden = true), 5000);
    }

    #arrows({ key }) {
        const step = { ArrowLeft: -1, ArrowRight: 1 }[key];
        const tabs = [...this.tabs.children].filter((tab) => !tab.disabled);
        if (step) {
            const next = tabs.at((tabs.indexOf(document.activeElement) + step) % tabs.length);
            next.focus();
            next.click();
        }
    }
}

if (!customElements.get('spherealm-agent')) customElements.define('spherealm-agent', SpheRealmAgent);
