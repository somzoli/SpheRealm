import { bytes, sorted } from './format.js';
import { ICONS } from './icons.js';

/** An element. Text is never read as HTML, so names of files or processes cannot become markup. */
export function h(tag, attributes = {}, ...children) {
    const element = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
        if (name.startsWith('on')) element.addEventListener(name.slice(2), value);
        else if (name in element && name !== 'list') element[name] = value;
        else if (value !== null && value !== undefined && value !== false) element.setAttribute(name, value);
    }
    element.append(...children.flat().filter((child) => child !== null && child !== undefined && child !== false));
    return element;
}

export function icon(name) {
    const make = (tag, attributes) => {
        const element = document.createElementNS('http://www.w3.org/2000/svg', tag);
        for (const [key, value] of Object.entries(attributes)) element.setAttribute(key, value);
        return element;
    };
    const svg = make('svg', { viewBox: '0 0 24 24', class: 'sa-icon', 'aria-hidden': 'true' });
    svg.append(...ICONS[name].map((d) => make('path', { d })));
    return svg;
}

export const button = (label, onclick, kind = '', picture = null) => h('button', { type: 'button', className: `sa-button ${kind}`, onclick }, picture && icon(picture), label);

/** A small button in a row of a table: only its icon is visible. */
export const iconButton = (label, onclick, picture, kind = '') => h('button', { type: 'button', className: `sa-button sa-only ${kind}`, title: label, 'aria-label': label, onclick }, icon(picture));

/** kind: good, warn, bad or nothing. The text says the same as the color. */
export const badge = (text, kind = '') => h('span', { className: `sa-badge ${kind && `sa-is-${kind}`}` }, text);

/** A headline number. With part (0-1) there is a bar below it, and a warning when it is almost full. */
export function tile(picture, label, value, { note = '', part = null, warning = null } = {}) {
    return h('div', { className: 'sa-tile' },
        h('div', { className: 'sa-tile-label' }, icon(picture), label),
        h('div', { className: 'sa-tile-value' }, value),
        part !== null && h('div', { className: `sa-meter ${warning ? 'sa-is-warn' : ''}`, 'aria-hidden': 'true' }, h('span', { style: `width: ${Math.round(Math.min(1, Math.max(0, part)) * 100)}%` })),
        (note || warning) && h('div', { className: 'sa-tile-note' }, warning ? h('span', { className: 'sa-warn' }, icon('warning'), warning) : null, warning && note ? ' · ' : '', note));
}

/** Memory or a disk. */
export function usage(picture, label, used, total) {
    const part = total ? used / total : 0;
    return tile(picture, label, `${Math.round(part * 100)}%`, { part, note: `${bytes(used)} of ${bytes(total)}`, warning: part >= 0.9 ? 'Almost full' : null });
}

/** A group of facts: { name: value }. Empty ones are left out, and so is a group without any. */
export function card(picture, title, facts) {
    const known = Object.entries(facts).filter(([, value]) => value !== null && value !== undefined && value !== '');
    return known.length ? h('section', { className: 'sa-card' }, h('h3', {}, icon(picture), title),
        h('dl', { className: 'sa-facts' }, known.flatMap(([name, value]) => [h('dt', {}, name), h('dd', {}, value)]))) : null;
}

/** Ask before something that cannot be undone. Resolves to true, or to the text with an input. */
export function ask(title, text, { confirm = 'OK', danger = false, input = null, type = 'text' } = {}) {
    return new Promise((resolve) => {
        const field = input === null ? null : h('input', { className: 'sa-input', type, value: input, 'aria-label': title, autocomplete: 'off' });
        const dialog = h('dialog', { className: 'sa-dialog', onclose: () => {
            dialog.remove();
            resolve(dialog.returnValue === 'ok' ? (field ? field.value : true) : null);
        } },
        h('form', { method: 'dialog' },
            h('h3', {}, title), h('p', {}, text), field,
            h('div', { className: 'sa-bar sa-end' },
                button('Cancel', () => dialog.close('')),
                h('button', { className: `sa-button ${danger ? 'sa-danger' : 'sa-primary'}`, value: 'ok' }, confirm))));
        document.body.append(dialog);
        dialog.showModal();
        field?.select();
    });
}

/**
 * A table that can be sorted and searched.
 * columns: [{ key, label, show(row), number }], actions(row): elements
 */
export class Table {
    constructor(columns, { actions = null, sort = columns[0].key, descending = false, empty = 'Nothing to show.', limit = 1000 } = {}) {
        Object.assign(this, { columns, actions, sort, descending, empty, limit, rows: [], text: '' });
        this.body = h('tbody');
        this.head = h('tr');
        this.note = h('p', { className: 'sa-note' });
        this.element = h('div', {}, h('div', { className: 'sa-scroll' }, h('table', { className: 'sa-table' }, h('thead', {}, this.head), this.body)), this.note);
    }

    search(placeholder) {
        return h('span', { className: 'sa-search' }, icon('search'), h('input', { className: 'sa-input', type: 'search', placeholder, 'aria-label': placeholder, oninput: ({ target }) => {
            this.text = target.value.toLowerCase();
            this.draw();
        } }));
    }

    set(rows) {
        this.rows = rows;
        this.draw();
    }

    draw() {
        this.head.replaceChildren(...this.columns.map(({ key, label, number }) => h('th', {
            className: number ? 'sa-number' : '', scope: 'col', 'aria-sort': this.sort === key ? (this.descending ? 'descending' : 'ascending') : null,
        }, h('button', { type: 'button', onclick: () => {
            this.descending = this.sort === key ? !this.descending : Boolean(number);
            this.sort = key;
            this.draw();
        } }, label, this.sort === key ? (this.descending ? ' ↓' : ' ↑') : ''))), ...(this.actions ? [h('th', { 'aria-label': 'Actions' })] : []));

        const found = this.text
            ? this.rows.filter((row) => Object.values(row).some((value) => typeof value === 'string' && value.toLowerCase().includes(this.text)))
            : this.rows;
        const shown = sorted(found, this.sort, this.descending).slice(0, this.limit);
        this.body.replaceChildren(...shown.map((row) => h('tr', {},
            this.columns.map(({ key, show, number }) => h('td', { className: number ? 'sa-number' : '' }, show ? show(row) : row[key] ?? '')),
            this.actions && h('td', { className: 'sa-actions' }, this.actions(row)))));
        this.note.textContent = !found.length ? this.empty : shown.length < found.length ? `${shown.length} of ${found.length}. Search to see the others.` : `${found.length} in total`;
    }
}
