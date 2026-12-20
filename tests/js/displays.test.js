import assert from 'node:assert/strict';
import { test } from 'node:test';
import { areaBetween, findDisplays } from '../../resources/js/displays.js';

function picture(width, height, ...areas) {
    const data = new Uint8ClampedArray(width * height * 4);
    for (const area of areas) {
        for (let y = area.y; y < area.y + area.height; y++) {
            data.fill(120, 4 * (y * width + area.x), 4 * (y * width + area.x + area.width));
        }
    }
    return { data, width, height };
}
const area = (x, y, width, height) => ({ x, y, width, height });

test('displays of different sizes are found by the empty strip', () => {
    for (const [width, height, ...areas] of [
        [448, 144, area(0, 0, 256, 144), area(256, 0, 192, 108)], // smaller on the right, top
        [448, 144, area(0, 36, 192, 108), area(192, 0, 256, 144)], // smaller on the left, bottom
        [448, 144, area(0, 0, 256, 144), area(256, 20, 192, 108)], // strips above and below
        [384, 138, area(0, 0, 192, 108), area(192, 30, 192, 108)], // same size, shifted
        [256, 252, area(0, 0, 256, 144), area(32, 144, 192, 108)], // below each other
    ]) {
        assert.deepEqual(findDisplays(picture(width, height, ...areas)), areas);
    }
});

test('displays of the same size are halves', () => {
    assert.deepEqual(findDisplays(picture(384, 108, area(0, 0, 384, 108))), [area(0, 0, 192, 108), area(192, 0, 192, 108)]);
    assert.deepEqual(findDisplays(picture(192, 216, area(0, 0, 192, 216))), [area(0, 0, 192, 108), area(0, 108, 192, 108)]);
});

test('a single display is not split', () => {
    assert.equal(findDisplays(picture(192, 108, area(0, 0, 192, 108))), null);
    assert.equal(findDisplays(picture(344, 144, area(0, 0, 344, 144))), null);
    assert.equal(findDisplays(picture(192, 108)), null); // black screen
});

test('a drawn area works in any direction and snaps to the edges', () => {
    assert.deepEqual(areaBetween({ x: 1000, y: 590 }, { x: -5, y: 8 }, 2000, 600), area(0, 0, 1000, 600));
    assert.equal(areaBetween({ x: 10, y: 10 }, { x: 12, y: 300 }, 2000, 600), null);
});
