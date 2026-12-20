// A Mac sends all of its displays as one picture and does not tell where one ends and the next
// begins, so the two displays are looked for in the picture.

const plausible = ({ width, height }) => {
    const ratio = Math.max(width, height) / Math.min(width, height);
    return ratio >= 1.2 && ratio <= 3.7;
};

/** Black pixels at the start and at the end of every line; a line is a column, or a row if `rows` is set. */
function margins({ data, width, height }, rows) {
    const [lines, length] = rows ? [height, width] : [width, height];
    const black = (line, position) => {
        const i = 4 * (rows ? line * width + position : position * width + line);
        return data[i] < 8 && data[i + 1] < 8 && data[i + 2] < 8;
    };
    return Array.from({ length: lines }, (_, line) => {
        let start = 0;
        while (start < length && black(line, start)) start++;
        let end = 0;
        while (end < length - start && black(line, length - 1 - end)) end++;
        return [start, end];
    });
}

/** Displays of different sizes leave an empty black strip next to the smaller one: it ends where the other display begins. */
function splitAtStrip(image, rows) {
    const lines = margins(image, rows);
    const length = rows ? image.width : image.height;
    const least = length * 0.02;

    const strip = (list) => {
        let [start, end] = [Infinity, Infinity];
        const stop = list.findIndex((line) => {
            start = Math.min(start, line[0]);
            end = Math.min(end, line[1]);
            return start < least && end < least;
        });
        return stop === -1 ? 0 : stop;
    };
    const area = (from, to) => {
        const part = lines.slice(from, to);
        const trim = (side) => {
            const size = part.reduce((min, line) => Math.min(min, line[side]), Infinity);
            return size < least ? 0 : size;
        };
        const start = trim(0);
        const size = length - start - trim(1);
        return rows
            ? { x: start, y: from, width: size, height: to - from }
            : { x: from, y: start, width: to - from, height: size };
    };

    for (const split of [lines.length - strip([...lines].reverse()), strip(lines)]) {
        if (split > 0 && split < lines.length) {
            const areas = [area(0, split), area(split, lines.length)];
            if (areas.every(plausible)) return areas;
        }
    }
    return null;
}

/** The areas of the two displays (left or top first) in an ImageData, or null if they cannot be told apart. */
export function findDisplays(image) {
    const areas = splitAtStrip(image, false) ?? splitAtStrip(image, true);
    if (areas) return areas;

    // Displays of the same size fill the picture: only its shape shows that there are two.
    const { width, height } = image;
    const ratio = width / height;
    if (ratio > 2.41) { // wider than a single 21:9 display
        const half = Math.round(width / 2);
        return [{ x: 0, y: 0, width: half, height }, { x: half, y: 0, width: width - half, height }];
    }
    if (ratio >= 0.62 && ratio < 1) {
        const half = Math.round(height / 2);
        return [{ x: 0, y: 0, width, height: half }, { x: 0, y: half, width, height: height - half }];
    }
    return null;
}

/** The area between two corners, inside the picture. Edges close to the edge of the picture are moved there. */
export function areaBetween(a, b, width, height) {
    const snap = (value, size) => {
        const near = size * 0.02;
        return value < near ? 0 : value > size - near ? size : Math.round(value);
    };
    const [left, right] = [a.x, b.x].map((x) => snap(x, width)).sort((p, q) => p - q);
    const [top, bottom] = [a.y, b.y].map((y) => snap(y, height)).sort((p, q) => p - q);
    const area = { x: left, y: top, width: right - left, height: bottom - top };
    return area.width < width * 0.05 || area.height < height * 0.05 ? null : area;
}
