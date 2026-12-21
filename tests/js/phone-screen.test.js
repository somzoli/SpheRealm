import assert from 'node:assert/strict';
import { test } from 'node:test';
import { thin } from '../../resources/js/agent/phone-screen.js';

test('a long stroke keeps its ends and gets fewer points', () => {
    const points = Array.from({ length: 1001 }, (_, index) => [index / 1000, 0.5, index]);
    const fewer = thin(points, 200);
    assert.equal(fewer.length, 200);
    assert.deepEqual(fewer[0], points[0]);
    assert.deepEqual(fewer.at(-1), points.at(-1));
    assert.ok(fewer.every((point, index) => index === 0 || point[2] > fewer[index - 1][2]));
});

test('a short stroke stays as it is', () => {
    const points = [[0.1, 0.1, 0], [0.2, 0.2, 40]];
    assert.equal(thin(points), points);
});
