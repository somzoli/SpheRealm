export function bytes(value) {
    if (value === null || value === undefined) return '';
    const units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB'];
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${unit && value < 10 ? value.toFixed(1) : Math.round(value)} ${units[unit]}`;
}

export function duration(seconds) {
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    return days ? `${days} d ${hours} h` : hours ? `${hours} h ${minutes} min` : `${minutes} min`;
}

const pad = (number) => String(number).padStart(2, '0');

export function date(value) {
    const day = new Date(value);
    return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())} ${pad(day.getHours())}:${pad(day.getMinutes())}`;
}

/** Rows in the order of a column: numbers by value, the rest as text. Empty values come last. */
export function sorted(rows, key, descending) {
    const empty = (value) => value === null || value === undefined || value === '';
    return [...rows].sort((a, b) => {
        const [one, two] = [a[key], b[key]];
        if (empty(one) || empty(two)) return empty(one) - empty(two);
        const order = typeof one === 'number' && typeof two === 'number'
            ? one - two
            : String(one).localeCompare(String(two), undefined, { numeric: true, sensitivity: 'base' });
        return descending ? -order : order;
    });
}

/** The folders that lead to a path: [label, path]. */
export function crumbs(path) {
    const windows = /^[A-Za-z]:/.test(path);
    const sign = windows ? '\\' : '/';
    const parts = path.split(sign).filter(Boolean);
    const result = windows ? [] : [['/', '/']];
    parts.forEach((part, index) => {
        const whole = parts.slice(0, index + 1).join(sign);
        result.push([part, windows ? (index ? whole : `${whole}\\`) : `/${whole}`]);
    });
    return result;
}
