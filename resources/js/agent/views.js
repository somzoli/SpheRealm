import { bytes, crumbs, date, duration } from './format.js';
import { ask, badge, button, card, h, icon, iconButton, Table, tile, usage } from './ui.js';

// Every view gets { call, run, say, computer } and returns { element, load(), stop() }.
// device, apps and overview also get known: the time of the stored data they show, or null when it is live.
// run(work) shows what went wrong; say(text) tells that something is done.

const yes = (value) => (value === null || value === undefined ? null : value ? 'Yes' : 'No');
const known = (value) => value !== null && value !== undefined;
const list = (values) => values?.join(', ') || null;
const flag = (value, good, bad, kind = 'warn') => (value === null || value === undefined ? null : value ? badge(good, 'good') : badge(bad, kind));

/** A phone or tablet. Older versions of the app only send a part of it. */
export function device({ call, run, known: at }) {
    const tiles = h('div', { className: 'sa-tiles' });
    const cards = h('div', { className: 'sa-cards' });
    const load = async () => {
        const info = await call('system.info');
        const { battery, hardware = {}, software = {}, display, connection, sim, security = {} } = info;
        tiles.replaceChildren(
            battery.level === null ? tile('battery', 'Battery', 'Unknown') : tile('battery', 'Battery', `${battery.level}%`, {
                part: battery.level / 100, warning: battery.level <= 15 && !battery.charging ? 'Low' : null,
                note: [battery.charging ? `Charging${battery.source ? ` (${battery.source})` : ''}` : 'On battery', battery.saver && 'saver on'].filter(Boolean).join(', '),
            }),
            usage('memory', 'Memory', info.memory_used, info.memory_total),
            ...info.disks.map((disk) => usage('disk', disk.path, disk.used, disk.total)),
            tile('clock', 'Running', duration(info.uptime), { note: `since ${date((at ?? Date.now()) - info.uptime * 1000)}` }));
        const patch = info.security_patch && (Date.now() - new Date(info.security_patch)) / 86400_000;
        cards.replaceChildren(...[
            card('phone', 'Device', {
                Name: info.hostname, Maker: info.manufacturer, Model: info.model, 'Code name': hardware.device, Chip: hardware.chip,
                Processors: `${info.cpus} (${info.arch})`, Cameras: hardware.cameras, 'Built in': list(hardware.features),
            }),
            card('software', 'System', {
                Version: software.sdk ? `${info.os} (API ${software.sdk})` : info.os, Build: software.build, Kernel: software.kernel, Baseband: software.baseband,
                Bootloader: software.bootloader, Language: software.language, 'Time zone': software.timezone, Agent: info.agent,
            }),
            card('security', 'Security', {
                'Screen lock': flag(info.secure_lock, 'On', 'Off', 'bad'),
                'Security update': info.security_patch ? h('span', {}, info.security_patch, ' ', patch > 180 && badge('Old', 'warn')) : 'Unknown',
                Encrypted: flag(security.encrypted, 'Yes', 'No', 'bad'),
                Rooted: security.rooted === undefined ? null : security.rooted ? badge('Signs found', 'bad') : badge('No signs', 'good'),
                'Developer options': security.developer === undefined ? null : security.developer ? badge('On', 'warn') : 'Off',
                'USB debugging': security.adb === undefined ? null : security.adb ? badge('On', 'warn') : 'Off',
                'Agent in the background': flag(security.background, 'Allowed', 'May be stopped'),
            }),
            card('wifi', 'Network', {
                Connection: info.network, Internet: connection && flag(connection.internet, 'Works', 'Not checked'), 'IP address': list(info.addresses) ?? 'None',
                Gateway: connection?.gateway, DNS: list(connection?.dns), 'Private DNS': connection?.private_dns,
                Speed: connection?.speed && `${connection.speed} Mbit/s`, Band: connection?.frequency && `${connection.frequency >= 5925 ? 6 : connection.frequency >= 4900 ? 5 : 2.4} GHz`,
                Signal: connection?.signal && `${connection.signal} dBm`, Metered: yes(connection?.metered),
            }),
            sim && card('sim', 'Mobile', {
                SIM: sim.ready ? 'Ready' : 'None or locked', Operator: sim.operator, Network: sim.network === sim.operator ? null : sim.network, Country: sim.country, Roaming: yes(sim.roaming),
            }),
            card('battery', 'Battery', {
                Health: battery.health, Temperature: battery.temperature && `${battery.temperature} °C`, Voltage: battery.voltage && `${battery.voltage} V`,
                Technology: battery.technology, 'Charge cycles': battery.cycles,
            }),
            display && card('display', 'Display', {
                Resolution: `${display.width} × ${display.height}`, Density: `${display.density} dpi`, 'Refresh rate': `${display.rate} Hz`, 'Dark mode': display.dark ? 'On' : 'Off',
            }),
        ].filter(Boolean));
    };
    return { element: h('div', {}, !at && h('div', { className: 'sa-bar' }, button('Refresh', () => run(load), '', 'refresh')), tiles, cards), load };
}

const STORES = { 'com.android.vending': 'Play Store', 'com.sec.android.app.samsungapps': 'Galaxy Store', 'com.huawei.appmarket': 'AppGallery', 'com.xiaomi.mipicks': 'GetApps', 'org.fdroid.fdroid': 'F-Droid' };

/** The installed apps of a phone. */
export function apps({ call, run, known: at }) {
    let all = [];
    const system = h('input', { type: 'checkbox', className: 'sa-switch', onchange: () => draw() });
    const table = new Table([
        { key: 'name', label: 'Name', show: (app) => h('div', {}, h('div', { className: 'sa-strong sa-break' }, app.name, ' ', !app.enabled && badge('Off')), h('div', { className: 'sa-sub' }, app.package)) },
        { key: 'version', label: 'Version', show: (app) => h('span', { className: 'sa-break' }, app.version) },
        { key: 'from', label: 'Installed from', show: (app) => (app.outside ? badge(app.from, 'warn') : h('span', { className: 'sa-nowrap' }, app.from)) },
        { key: 'updated', label: 'Updated', number: true, show: (app) => date(app.updated) },
        { key: 'size', label: 'Size', number: true, show: (app) => bytes(app.size) },
    ], { sort: 'name', empty: 'No apps.' });
    const draw = () => table.set(system.checked ? all : all.filter((app) => !app.system));
    const load = async () => {
        let found;
        try {
            found = await call('app.list');
        } catch (error) {
            if (!/cannot do this/.test(error.message)) throw error;
            throw new Error('This version of the app does not send the list of apps. Install the new version on the device.');
        }
        all = found.map((app) => ({
            ...app, outside: !app.system && !STORES[app.source],
            from: app.system ? 'Part of the system' : STORES[app.source] ?? (!app.source || /packageinstaller$/.test(app.source) ? 'A file' : app.source),
        }));
        draw();
    };
    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, table.search('Search apps'), !at && button('Refresh', () => run(load), '', 'refresh'), h('label', { className: 'sa-check' }, system, 'Show system apps')), table.element),
        load,
    };
}

export function overview({ call, run, say, computer, known: at }) {
    const tiles = h('div', { className: 'sa-tiles' });
    const cards = h('div', { className: 'sa-cards' });
    const power = async (action, label) => {
        if (await ask(`${label} ${computer}?`, 'Unsaved work of its users is lost.', { confirm: label, danger: true })) {
            await run(async () => {
                await call('system.power', { action });
                say(action === 'restart' ? 'The computer restarts.' : 'The computer shuts down.');
            });
        }
    };
    const load = async () => {
        // Older versions of the agent only send a part of it, and no computer knows everything.
        const info = await call('system.info');
        const { battery, load: busy, cpu, displays } = info;
        const [hardware, software, security, connection] = [info.hardware, info.software, info.security, info.connection].map((part) => part ?? {});
        tiles.replaceChildren(...[
            // Windows tells how busy the processors are, the others how many processes want one.
            known(cpu) && tile('processes', 'Processors', `${cpu}%`, { part: cpu / 100, note: `${info.cpus} processors`, warning: cpu >= 90 ? 'Busy' : null }),
            known(busy) && tile('processes', 'Load', busy.toFixed(2), { part: busy / info.cpus, note: `on ${info.cpus} processors`, warning: busy > info.cpus ? 'Busy' : null }),
            usage('memory', 'Memory', info.memory_used, info.memory_total),
            ...info.disks.map((disk) => usage('disk', disk.path, disk.used, disk.total)),
            battery && tile('battery', 'Battery', `${battery.level}%`, {
                part: battery.level / 100, warning: battery.level <= 15 && !battery.charging ? 'Low' : null, note: battery.charging ? 'Plugged in' : 'On battery',
            }),
            tile('clock', 'Running', duration(info.uptime), { note: `since ${date((at ?? Date.now()) - info.uptime * 1000)}` }),
        ].filter(Boolean));
        cards.replaceChildren(...[
            card('screen', 'Computer', {
                'Host name': info.hostname, Maker: hardware.manufacturer, Model: hardware.model, 'Serial number': hardware.serial, Chip: hardware.chip,
                Cores: hardware.cores, Processors: `${info.cpus} (${info.arch})`, Graphics: list(hardware.graphics), Firmware: hardware.firmware,
                'Virtual machine': hardware.virtual,
            }),
            card('software', 'System', {
                System: software.edition ?? info.os, Release: software.release, Build: software.build, Kernel: info.kernel, Installed: software.installed,
                'Last update': software.updated, Restart: software.restart ? badge('Needed', 'warn') : software.restart === false ? 'Not needed' : null,
                Domain: software.domain, Language: software.language, 'Time zone': software.timezone, Agent: info.agent,
            }),
            card('security', 'Security', {
                Firewall: flag(security.firewall, 'On', 'Off'), 'Disk encryption': flag(security.encrypted, 'On', 'Off'),
                'Secure Boot': flag(security.secure_boot, 'On', 'Off'), TPM: flag(security.tpm, 'Ready', 'Not ready'),
                Antivirus: list(security.antivirus), 'Defender real-time protection': flag(security.realtime, 'On', 'Off'),
                'System Integrity Protection': flag(security.integrity, 'On', 'Off', 'bad'), Gatekeeper: flag(security.gatekeeper, 'On', 'Off', 'bad'),
                'Access control': security.protection,
            }),
            card('wifi', 'Network', {
                Connection: connection.kind, Interface: connection.interface, 'IP address': list(info.addresses) ?? 'None', Gateway: connection.gateway,
                DNS: list(connection.dns), 'MAC address': connection.mac, Speed: connection.speed && `${connection.speed} Mbit/s`,
            }),
            battery && card('battery', 'Battery', {
                Health: battery.health, 'Capacity left': battery.capacity && `${battery.capacity}% of the original`, 'Charge cycles': battery.cycles, Technology: battery.technology,
            }),
            displays && card('display', 'Displays', Object.fromEntries(displays.map(({ name, mode }, index) => [`Display ${index + 1}`, [name, mode].filter(Boolean).join(', ')]))),
            card('users', 'Logged in', { Users: list(info.users) ?? 'Nobody' }),
        ].filter(Boolean));
    };

    return {
        element: h('div', {}, !at && h('div', { className: 'sa-bar' }, button('Refresh', () => run(load), '', 'refresh'), h('span', { className: 'sa-space' }),
            button('Restart', () => power('restart', 'Restart'), '', 'refresh'), button('Shut down', () => power('shutdown', 'Shut down'), 'sa-danger', 'power')), tiles, cards),
        load,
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
    const automatic = h('input', { type: 'checkbox', className: 'sa-switch' });

    return {
        element: h('div', {}, h('div', { className: 'sa-bar' }, table.search('Search processes'), button('Refresh', () => run(load), '', 'refresh'),
            h('label', { className: 'sa-check' }, automatic, 'Refresh every 5 seconds')), table.element),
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
        { key: 'state', label: 'State', show: (row) => badge(row.state, row.running ? 'good' : '') }, { key: 'start', label: 'Start' },
    ], { actions: (row) => [
        row.running ? iconButton('Stop', () => control(row, 'stop', 'Stop'), 'stop') : iconButton('Start', () => control(row, 'start', 'Start'), 'play'),
        row.running && iconButton('Restart', () => control(row, 'restart', 'Restart'), 'refresh'),
        /^(disabled|Disabled)$/.test(row.start) ? button('Enable', () => control(row, 'enable', 'Enable')) : button('Disable', () => control(row, 'disable', 'Disable')),
    ] });

    return { element: h('div', {}, h('div', { className: 'sa-bar' }, table.search('Search services'), button('Refresh', () => run(load), '', 'refresh')), table.element), load };
}

export function logs({ call, run }) {
    const source = h('select', { className: 'sa-input sa-wide', 'aria-label': 'Log' });
    const text = h('input', { className: 'sa-input', type: 'search', placeholder: 'Only with this text', 'aria-label': 'Only with this text' });
    const lines = h('select', { className: 'sa-input', 'aria-label': 'Number of entries' }, [200, 500, 2000, 5000].map((count) => h('option', { value: count }, `Last ${count}`)));
    const errors = h('input', { type: 'checkbox', className: 'sa-switch' });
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
                { key: 'level', label: 'Level', show: (row) => badge(row.level, row.severity === 1 || row.severity === 2 ? 'bad' : '') },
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
        element: h('div', {}, h('div', { className: 'sa-bar' }, source, text, lines, h('label', { className: 'sa-check' }, errors, 'Errors only'), button('Read', () => run(read), '', 'refresh')), result),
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
            ? button(entry.name, () => run(() => open(entry.path)), 'sa-link sa-entry', 'folder')
            : h('span', { className: 'sa-entry' }, icon('file'), entry.name, entry.link && ' (link)') },
        { key: 'size', label: 'Size', number: true, show: (entry) => bytes(entry.size) },
        { key: 'modified', label: 'Changed', number: true, show: (entry) => date(entry.modified * 1000) },
        { key: 'owner', label: 'Owner' }, { key: 'mode', label: 'Permissions' },
    ], { empty: 'The folder is empty.', actions: (entry) => [
        !entry.folder && iconButton('Download', () => run(() => download(entry)), 'download'),
        iconButton('Rename', () => rename(entry), 'rename'), iconButton('Delete', () => remove(entry), 'delete', 'sa-risky'),
    ] });

    const element = h('div', {
        ondragover: (event) => event.preventDefault(),
        ondrop: (event) => {
            event.preventDefault();
            if (event.dataTransfer.files.length) run(() => upload([...event.dataTransfer.files]));
        },
    }, places, h('div', { className: 'sa-bar' }, table.search('Search in this folder'), button('Upload', () => picker.click(), 'sa-primary', 'upload'),
        button('New folder', create, '', 'newfolder'), button('Refresh', () => run(reload), '', 'refresh'), picker), progress, table.element);

    return { element, load: () => open('') };
}

export function certificates({ call, run, say }) {
    const store = h('select', { className: 'sa-input', 'aria-label': 'Store', onchange: () => run(list) });
    let stores = [];
    const editable = () => stores.find(({ id }) => id === store.value)?.editable;
    const add = button('Add', () => picker.click(), 'sa-primary', 'plus');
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
        { key: 'name', label: 'Name', show: (item) => h('details', {}, h('summary', {}, item.name, ' ', item.key && badge('Private key')),
            h('dl', { className: 'sa-facts' }, Object.entries({ Subject: item.subject, Issuer: item.issuer, Serial: item.serial, 'Valid from': date(item.from), 'SHA-1': item.id, 'SHA-256': item.sha256 })
                .flatMap(([label, value]) => [h('dt', {}, label), h('dd', {}, value)]))) },
        { key: 'issuer', label: 'Issuer' }, { key: 'until', label: 'Valid until', show: until },
    ], { empty: 'No certificates.', actions: (item) => [iconButton('Download', () => save(item), 'download'), editable() && iconButton('Delete', () => remove(item), 'delete', 'sa-risky')] });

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
    const element = h('div', { className: 'sa-cards' });
    const load = async () => {
        const groups = {};
        (await call('setting.list')).forEach((item) => (groups[item.group] ??= []).push(item));
        element.replaceChildren(...Object.entries(groups).map(([name, items]) => h('section', { className: 'sa-card sa-settings' }, h('h3', {}, icon('settings'), name), items.map(row))));
    };
    const row = (item) => {
        const id = `setting-${item.key}`;
        const field = item.type === 'toggle' ? h('input', { id, type: 'checkbox', className: 'sa-switch', checked: item.value })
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
