// What the keyboard and the mouse of the administrator mean on the other computer.

/**
 * Events for one key. Characters are sent as text, so it does not matter that the two computers
 * have different keyboard layouts. Shortcuts and other keys are sent as keys.
 *
 * mac: the browser runs on a Mac. remoteMac: the other computer is a Mac.
 */
export function keyEvents(event, down, { mac, remoteMac }) {
    let { code } = event;
    const { key } = event;
    if (key === 'Dead' || key === 'Process' || key === 'Unidentified' && !code) return [];
    // Command is what Control is elsewhere.
    if (mac && !remoteMac) code = { MetaLeft: 'ControlLeft', MetaRight: 'ControlRight' }[code] ?? code;

    const altGraph = event.getModifierState('AltGraph') || (mac && event.altKey);
    const shortcut = event.metaKey || (!altGraph && (event.ctrlKey || event.altKey));
    if ([...key].length === 1 && !shortcut && key !== ' ') {
        return down ? [{ t: 'type', text: key }] : [{ t: 'key', code, key, down: false }]; // if it was pressed as a shortcut
    }
    // With Command held, a Mac does not tell when the other key is let go.
    if (down && mac && event.metaKey && !/^(Meta|Shift|Control|Alt)/.test(event.code)) {
        return [{ t: 'key', code, key, down }, { t: 'key', code, key, down: false }];
    }
    return [{ t: 'key', code, key, down }];
}

/** Collects the movements of a wheel or touchpad, and gives whole steps. */
export class Wheel {
    #rest = { x: 0, y: 0 };

    steps({ deltaX, deltaY, deltaMode }) {
        const size = [100, 3, 1][deltaMode] ?? 100; // pixels, lines, pages
        const take = (axis, delta) => {
            const total = this.#rest[axis] + delta / size;
            const whole = Math.trunc(total);
            this.#rest[axis] = total - whole;
            return whole;
        };
        return { dx: take('x', deltaX), dy: take('y', deltaY) };
    }
}

/** A message with a part of the picture: { last, x, y, width, height, data }. See agent/spherealm/remote/helper.py. */
export function readPart(buffer) {
    const view = new DataView(buffer);
    const [x, y, width, height] = [2, 4, 6, 8].map((offset) => view.getUint16(offset));
    return { last: view.getUint8(1) === 1, x, y, width, height, data: new Uint8Array(buffer, 10) };
}

/** Blue, green, red, unused => red, green, blue, opaque. In place. */
export function toRgba(bytes) {
    const pixels = new Uint32Array(bytes.buffer, bytes.byteOffset, bytes.byteLength >> 2); // every system here is little-endian
    for (let index = 0; index < pixels.length; index++) {
        const pixel = pixels[index];
        pixels[index] = 0xff000000 | (pixel & 0xff) << 16 | (pixel & 0xff00) | (pixel >>> 16 & 0xff);
    }
    return bytes;
}
