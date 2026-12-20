import { bytes, crumbs, date, duration } from './format.js';
import { ask, button, h, Table } from './ui.js';

// Every view gets { call, run, say, computer } and returns { element, load(), stop() }.
// run(work) shows what went wrong; say(text) tells that something is done.

const meter = (used, total) => h('span', {}, `${bytes(used)} of ${bytes(total)} `, h('meter', { min: 0, max: total, high: total * 0.9, value: used }));
const show = (list, facts) => list.replaceChildren(...Object.entries(facts).flatMap(([name, value]) => [h('dt', {}, name), h('dd', {}, value)]));

/** A phone or tablet. */
export function device({ call, run }) {
    const list = h('dl', { className: 'sa-facts' });
    const load = async () => {
        const info = await call('system.info');
        const { level, charging } = info.battery;
        show(list, {
            Name: info.hostname, Device: `${info.manufacturer} ${info.model}`, System: info.os,
            'Security update': info.security_patch || 'Unknown', Network: info.network, 'IP address': info.addresses.join(', ') || 'None',
            Battery: level === null ? 'Unknown' : `${level} %${charging ? ', charging' : ''}`,
            Processors: `${info.cpus} (${info.arch})`, Memory: meter(info.memory_used, info.memory_total),
            ...Object.fromEntries(info.disks.map((disk) => [disk.path, meter(disk.used, disk.total)])),
            Running: duration(info.uptime), 'Screen lock': info.secure_lock ? 'On' : 'Off', Agent: info.agent,
        });
    };
    return { element: h('div', {}, list, h('div', { className: 'sa-bar' }, button('Refresh', () => run(load)))), load };
}

export function overview({ call, run, say, computer }) {
    const list = h('dl', { className: 'sa-facts' });
    const power = async (action, label) => {
        if (await ask(`${label} ${computer}?`, 'Unsaved work of its users is lost.', { confirm: label, danger: true })) {
            await run(async () => {
                await call('system.power', { action });
                say(action === 'restart' ? 'The computer restarts.' : 'The computer shuts down.');
            });
        }
    };

    return {
        element: h('div', {}, list, h('div', { className: 'sa-bar' },
            button('Restart', () => power('restart', 'Restart')), button('Shut down', () => power('shutdown', 'Shut down'), 'sa-danger'))),
        async load() {
            const info = await call('system.info');
            const facts = {
                'Host name': info.hostname, System: info.os, Kernel: `${info.kernel} (${info.arch})`, 'IP address': info.addresses.join(', '),
                Processors: info.cpus, Memory: meter(info.memory_used, info.memory_total), Running: duration(info.uptime),
                'Logged in': info.users.join(', ') || 'Nobody',
                ...Object.fromEntries(info.disks.map((disk) => [disk.path, meter(disk.used, disk.total)])),
            };
            show(list, facts);
        },
    };
}

export function processes({ call, run, say }) {
    let timer;
    const change = (op, args, text) => run(async () => {
        await call(op, args);
        say(text);
        setTimeout(() => run(load), 500);
    });
    const end = async (row) => {
        if (await ask(`End ${row.name}?`, `Process ${row.pid} of ${row.user || 'the system'}. Its unsaved work may be lost.`, { confirm: 'End', danger: true })) {
            change('process.end', { pid: row.pid }, `${row.name} was asked to end.`);
        }
    };
    const more = (row) => h('select', { className: 'sa-input', 'aria-label': `More for ${row.name}`, onchange: async ({ target }) => {
        const action = target.value;
        target.value = '';
        if (action === 'kill' && await ask(`Force ${row.name} to end?`, `Process ${row.pid} gets no chance to save anything.`, { confirm: 'Force', danger: true })) {
            change('process.end', { pid: row.pid, force: true }, `${row.name} was ended.`);
        } else if (action === 'pause') change('process.pause', { pid: row.pid }, `${row.name} is paused.`);
        else if (action === 'resume') change('process.pause', { pid: row.pid, resume: true }, `${row.name} goes on.`);
        else if (['low', 'normal', 'high'].includes(action)) change('process.priority', { pid: row.pid, level: action }, `The priority of ${row.name} was changed.`);
    } }, [['', 'More'], ['kill', 'Force to end'], ['pause', 'Pause'], ['resume', 'Continue'], ['low', 'Low priority'], ['normal', 'Normal priority'], ['high', 'High priority']]
        .map(([value, label]) => h('option', { value }, label)));

    const table = new Table([
        { key: 'name', label: 'Name', show: (row) => h('span', { title: row.command }, row.name) },
        { key: 'pid', label: 'PID', number: true }, { key: 'user', label: 'User' },
        { key: 'cpu', label: 'CPU', number: true, show: (row) => `${row.cpu} %` },
        { key: 'memory', label: 'Memory', number: true, show: (row) => bytes(row.memory) },
        { key: 'state', label: 'State' }, { key: 'priority', label: 'Priority' },
    ], { sort: 'cpu', descending: true, limit: 300, actions: (row) => [button('End', () => end(row)), more(row)] });
    const load = async () => table.set(await call('process.list'));
    const automatic = h('input', { type: 'checkbox' });

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, table.search('Search processes'), button('Refresh', () => run(load)),
            h('label', {}, automatic, ' Refresh every 5 seconds')), table.element),
        async load() {
            await load();
            let busy = false;
            timer = setInterval(async () => {
                // Rows are not replaced under an open menu.
                if (!automatic.checked || busy || table.element.contains(document.activeElement)) return;
                busy = true;
                await run(load);
                busy = false;
            }, 5000);
        },
        stop: () => clearInterval(timer),
    };
}

export function services({ call, run, say }) {
    const load = async () => table.set(await call('service.list'));
    const control = async (row, action, label) => {
        if (['stop', 'disable', 'restart'].includes(action)
            && !await ask(`${label} ${row.name}?`, row.description || 'Programs that need it stop working.', { confirm: label, danger: action !== 'restart' })) return;
        await run(async () => {
            await call('service.control', { name: row.name, action });
            say(`${label}: ${row.name}`);
            await load();
        });
    };
    const table = new Table([
        { key: 'name', label: 'Name' }, { key: 'description', label: 'Description' },
        { key: 'state', label: 'State', show: (row) => h('span', { className: row.running ? 'sa-good' : '' }, row.state) }, { key: 'start', label: 'Start' },
    ], { actions: (row) => [
        row.running ? button('Stop', () => control(row, 'stop', 'Stop')) : button('Start', () => control(row, 'start', 'Start')),
        row.running && button('Restart', () => control(row, 'restart', 'Restart')),
        /^(disabled|Disabled)$/.test(row.start) ? button('Enable', () => control(row, 'enable', 'Enable')) : button('Disable', () => control(row, 'disable', 'Disable')),
    ] });

    return { element: h('div', {}, h('div', { className: 'sa-bar' }, table.search('Search services'), button('Refresh', () => run(load))), table.element), load };
}

export function logs({ call, run }) {
    const source = h('select', { className: 'sa-input sa-wide', 'aria-label': 'Log' });
    const text = h('input', { className: 'sa-input', type: 'search', placeholder: 'Only with this text', 'aria-label': 'Only with this text' });
    const lines = h('select', { className: 'sa-input', 'aria-label': 'Number of entries' }, [200, 500, 2000, 5000].map((count) => h('option', { value: count }, `Last ${count}`)));
    const errors = h('input', { type: 'checkbox' });
    const result = h('div');
    const read = async () => {
        result.replaceChildren(h('p', { className: 'sa-note' }, 'Reading…'));
        let log;
        try {
            log = await call('log.read', { source: source.value, lines: Number(lines.value), text: text.value, errors: errors.checked });
        } catch (error) {
            result.replaceChildren();
            throw error;
        }
        if (log.entries) {
            const table = new Table([
                { key: 'time', label: 'Time' },
                { key: 'level', label: 'Level', show: (row) => h('span', { className: row.severity === 1 || row.severity === 2 ? 'sa-bad' : '' }, row.level) },
                { key: 'source', label: 'Source' }, { key: 'id', label: 'Event', number: true },
                { key: 'message', label: 'Message', show: (row) => h('details', {}, h('summary', {}, row.message.split('\n')[0] || '(no text)'), h('pre', {}, row.message)) },
            ], { sort: 'time', descending: true, empty: 'No events.', limit: 2000 });
            table.set(log.entries);
            result.replaceChildren(table.element);
        } else {
            const pre = h('pre', { className: 'sa-log', tabIndex: 0 }, log.lines.join('\n') || 'No lines.');
            result.replaceChildren(pre, h('p', { className: 'sa-note' }, `${log.lines.length} lines`));
            // The newest are at the end. The view is shown only after its first log was read.
            setTimeout(() => (pre.scrollTop = pre.scrollHeight), 50);
        }
    };
    source.onchange = lines.onchange = errors.onchange = () => run(read);
    text.onkeydown = ({ key }) => key === 'Enter' && run(read);

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, source, text, lines, h('label', {}, errors, ' Errors only'), button('Read', () => run(read))), result),
        async load() {
            const groups = Map.groupBy ? Map.groupBy(await call('log.sources'), (item) => item.group) : new Map([['Logs', await call('log.sources')]]);
            source.replaceChildren(...[...groups].map(([label, items]) => h('optgroup', { label }, items.map((item) => h('option', { value: item.id }, item.label)))));
            if (source.value) await read();
        },
    };
}

export function files({ call, run, say }) {
    let folder = { path: '', entries: [] };
    const places = h('nav', { className: 'sa-crumbs', 'aria-label': 'Folder' });
    const progress = h('div', { className: 'sa-progress', role: 'status' });
    const picker = h('input', { type: 'file', multiple: true, hidden: true, onchange: () => {
        run(() => upload([...picker.files]));
    } });

    const open = async (path) => {
        folder = await call('file.list', { path });
        table.set(folder.entries.map((entry) => ({ ...entry, order: `${entry.folder ? 0 : 1}${entry.name}` })));
        const drives = folder.roots.length > 1 ? folder.roots.map((root) => button(root, () => run(() => open(root)), 'sa-link')) : [];
        places.replaceChildren(...drives, drives.length ? ' | ' : '', ...crumbs(folder.path).flatMap(([label, target]) => [button(label, () => run(() => open(target)), 'sa-link'), ' › ']));
    };
    const reload = () => open(folder.path);

    const download = async (entry) => {
        const parts = [];
        let offset = 0;
        try {
            for (let end = false; !end;) {
                const part = await call('file.read', { path: entry.path, offset });
                const data = Uint8Array.from(atob(part.data), (sign) => sign.charCodeAt(0));
                parts.push(data);
                offset += data.length;
                end = part.end;
                progress.textContent = `Downloading ${entry.name}: ${bytes(offset)} of ${bytes(part.size)}`;
            }
        } finally {
            progress.textContent = '';
        }
        const url = URL.createObjectURL(new Blob(parts));
        h('a', { href: url, download: entry.name }).click();
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
    };

    const upload = async (chosen) => {
        const target = folder.path; // the user may look at something else meanwhile
        try {
            for (const file of chosen) {
                const start = (overwrite) => call('file.upload', { folder: target, name: file.name, overwrite });
                let state = await start(false);
                if (state.exists) {
                    if (!await ask(`Replace ${file.name}?`, 'There is a file with this name in the folder.', { confirm: 'Replace', danger: true })) continue;
                    state = await start(true);
                }
                try {
                    for (let offset = 0; offset < file.size; offset += state.chunk) {
                        await call('file.chunk', { upload: state.upload, data: await base64(file.slice(offset, offset + state.chunk)) });
                        progress.textContent = `Uploading ${file.name}: ${bytes(Math.min(offset + state.chunk, file.size))} of ${bytes(file.size)}`;
                    }
                    await call('file.finish', { upload: state.upload });
                } catch (error) {
                    call('file.cancel', { upload: state.upload }).catch(() => {});
                    throw error;
                }
                say(`${file.name} was uploaded.`);
            }
        } finally {
            progress.textContent = '';
            picker.value = '';
        }
        if (folder.path === target) await reload();
    };

    const rename = async (entry) => {
        const name = await ask(`Rename ${entry.name}`, 'New name, or a whole path to move it', { input: entry.name, confirm: 'Rename' });
        if (name && name !== entry.name) {
            await run(async () => {
                await call('file.rename', { path: entry.path, target: name });
                await reload();
            });
        }
    };
    const remove = async (entry) => {
        if (await ask(`Delete ${entry.name}?`, entry.folder && !entry.link ? 'Everything in the folder is deleted too. It does not go to the trash.' : 'It does not go to the trash.', { confirm: 'Delete', danger: true })) {
            await run(async () => {
                await call('file.delete', { paths: [entry.path] });
                say(`${entry.name} was deleted.`);
                await reload();
            });
        }
    };
    const create = async () => {
        const name = await ask('New folder', folder.path, { input: '', confirm: 'Create' });
        if (name) {
            await run(async () => {
                await call('file.folder', { folder: folder.path, name });
                await reload();
            });
        }
    };

    const table = new Table([
        { key: 'order', label: 'Name', show: (entry) => entry.folder
            ? button(`📁 ${entry.name}`, () => run(() => open(entry.path)), 'sa-link')
            : h('span', {}, `📄 ${entry.name}`, entry.link && ' (link)') },
        { key: 'size', label: 'Size', number: true, show: (entry) => bytes(entry.size) },
        { key: 'modified', label: 'Changed', number: true, show: (entry) => date(entry.modified * 1000) },
        { key: 'owner', label: 'Owner' }, { key: 'mode', label: 'Permissions' },
    ], { empty: 'The folder is empty.', actions: (entry) => [
        !entry.folder && button('Download', () => run(() => download(entry))),
        button('Rename', () => rename(entry)), button('Delete', () => remove(entry)),
    ] });

    const element = h('div', {
        ondragover: (event) => event.preventDefault(),
        ondrop: (event) => {
            event.preventDefault();
            if (event.dataTransfer.files.length) run(() => upload([...event.dataTransfer.files]));
        },
    }, places, h('div', { className: 'sa-bar' }, table.search('Search in this folder'), button('Upload', () => picker.click(), 'sa-primary'),
        button('New folder', create), button('Refresh', () => run(reload)), picker), progress, table.element);

    return { element, load: () => open('') };
}

export function certificates({ call, run, say }) {
    const store = h('select', { className: 'sa-input', 'aria-label': 'Store', onchange: () => run(list) });
    let stores = [];
    const editable = () => stores.find(({ id }) => id === store.value)?.editable;
    const add = button('Add', () => picker.click(), 'sa-primary');
    const picker = h('input', { type: 'file', hidden: true, accept: '.pem,.crt,.cer,.der,.p12,.pfx', onchange: () => run(upload) });

    const list = async () => {
        add.hidden = !editable();
        table.set(await call('certificate.list', { store: store.value }));
    };
    const upload = async () => {
        const [file] = picker.files;
        picker.value = '';
        let password = null;
        if (/\.(p12|pfx)$/i.test(file.name)) {
            password = await ask(`Password of ${file.name}`, 'The file contains a private key.', { input: '', type: 'password', confirm: 'Add' });
            if (password === null) return;
        } else if (!await ask(`Add ${file.name}?`, 'The computer will trust what this certificate signs, if it is added to a trusted store.', { confirm: 'Add' })) return;
        const { added } = await call('certificate.add', { store: store.value, data: await base64(file), password });
        say(`${added} certificate was added.`);
        await list();
    };
    const remove = async (item) => {
        if (await ask(`Delete ${item.name}?`, 'Programs that need this certificate stop working. Download it first if you may need it again.', { confirm: 'Delete', danger: true })) {
            await run(async () => {
                await call('certificate.delete', { store: store.value, id: item.id });
                say(`${item.name} was deleted.`);
                await list();
            });
        }
    };
    const save = (item) => {
        const url = URL.createObjectURL(new Blob([item.pem], { type: 'application/x-pem-file' }));
        h('a', { href: url, download: `${item.name.replace(/[^\p{L}\p{N}.-]+/gu, '_')}.pem` }).click();
        URL.revokeObjectURL(url);
    };
    const until = (item) => {
        const days = (new Date(item.until) - Date.now()) / 86400_000;
        return h('span', { className: days < 0 ? 'sa-bad' : days < 30 ? 'sa-warn' : '' }, date(item.until), days < 0 ? ' (expired)' : '');
    };
    const table = new Table([
        { key: 'name', label: 'Name', show: (item) => h('details', {}, h('summary', {}, item.name, item.key ? ' 🔑' : ''),
            h('dl', { className: 'sa-facts' }, Object.entries({ Subject: item.subject, Issuer: item.issuer, Serial: item.serial, 'Valid from': date(item.from), 'SHA-1': item.id, 'SHA-256': item.sha256 })
                .flatMap(([label, value]) => [h('dt', {}, label), h('dd', {}, value)]))) },
        { key: 'issuer', label: 'Issuer' }, { key: 'until', label: 'Valid until', show: until },
    ], { empty: 'No certificates.', actions: (item) => [button('Download', () => save(item)), editable() && button('Delete', () => remove(item))] });

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, store, table.search('Search certificates'), add, picker), table.element),
        async load() {
            stores = await call('certificate.stores');
            store.replaceChildren(...stores.map(({ id, label }) => h('option', { value: id }, label)));
            await list();
        },
    };
}

export function settings({ call, run, say }) {
    const element = h('div');
    const load = async () => {
        const groups = {};
        (await call('setting.list')).forEach((item) => (groups[item.group] ??= []).push(item));
        element.replaceChildren(...Object.entries(groups).map(([name, items]) => h('fieldset', { className: 'sa-settings' }, h('legend', {}, name), items.map(row))));
    };
    const row = (item) => {
        const id = `setting-${item.key}`;
        const field = item.type === 'toggle' ? h('input', { id, type: 'checkbox', checked: item.value })
            : item.type === 'select' ? h('select', { id, className: 'sa-input' }, item.options.map(([value, label]) => h('option', { value, selected: String(value) === String(item.value) }, label)))
                : h('input', { id, className: 'sa-input', value: item.value });
        const value = () => (item.type === 'toggle' ? field.checked : field.value);
        const change = async () => {
            if (value() === item.value) return;
            // Firewall and remote access can also cut off other people.
            const text = item.type === 'toggle' ? `It will be turned ${value() ? 'on' : 'off'}.` : `It will be changed to ${item.type === 'select' ? field.selectedOptions[0].text : value()}.`;
            if (await ask(`Change "${item.label}"?`, text, { confirm: 'Change', danger: item.group === 'Security' && !value() })) {
                await run(async () => {
                    await call('setting.set', { key: item.key, value: value() });
                    say(`${item.label}: changed`);
                });
            }
            await run(load);
        };
        field.onchange = change;
        return h('div', { className: 'sa-setting' }, h('label', { htmlFor: id }, item.label, item.help && h('small', {}, item.help)), field);
    };
    return { element, load };
}

async function base64(blob) {
    const data = new Uint8Array(await blob.arrayBuffer());
    let text = '';
    for (let at = 0; at < data.length; at += 0x8000) text += String.fromCharCode(...data.subarray(at, at + 0x8000));
    return btoa(text);
}
