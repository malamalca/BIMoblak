import test from 'node:test';
import assert from 'node:assert/strict';
import {alignment, difference, rectangle} from '../webroot/js/pdf/difference.mjs';

test('registration maps both reference points by translation, rotation and uniform scaling', () => {
    const earlier = [{x: 4, y: 1}, {x: 10, y: 1}];
    const current = [{x: 8, y: 8}, {x: 8, y: 20}];
    const [a, b, c, d, e, f] = alignment(earlier, current);
    const map = ({x, y}) => ({x: a * x + c * y + e, y: b * x + d * y + f});
    assert.deepEqual(earlier.map(map), current);
    assert.deepEqual(map({x: 7, y: 2}), {x: 6, y: 14});
    assert.equal(alignment([earlier[0], earlier[0]], current), null);
    assert.equal(alignment(earlier, [current[1], current[1]]), null);
});

function sample() {
    const width = 90, height = 50;
    const before = new Uint8ClampedArray(width * height * 4).fill(255);
    const after = before.slice();
    for (let x = 5; x < 20; x++) {
        const pos = (x + 5 * width) * 4;
        before.fill(0, pos, pos + 3);
        after.fill(0, pos + 200, pos + 203);
        after.fill(239, pos + 280, pos + 283);
    }
    return {before, after, width, height, scale: 2, overview: true};
}

test('removals and additions have distinct colours, soft edges are ignored and boxes use page units', () => {
    const {boxes, pixels} = difference(sample());
    assert.deepEqual(boxes, [
        {x: 2.5, y: 2.5, w: 7.5, h: .5, kind: 'removed'},
        {x: 27.5, y: 2.5, w: 7.5, h: .5, kind: 'added'},
    ]);
    const pos = (5 + 5 * 90) * 4;
    assert.ok(pixels[pos] > pixels[pos + 1]);
    assert.ok(pixels[pos + 200] < pixels[pos + 201]);
    assert.equal(pixels[pos + 280], pixels[pos + 281]);
});

test('reverse drag clips both change detection and highlighting, identical pages have no changes', () => {
    const area = rectangle({x: 22, y: 10}, {x: 2, y: 1});
    const {boxes, pixels} = difference({...sample(), area});
    assert.equal(boxes.length, 1);
    const pos = (55 + 5 * 90) * 4;
    assert.equal(pixels[pos], pixels[pos + 1]);
    const pair = sample();
    assert.deepEqual(difference({...pair, after: pair.before.slice()}).boxes, []);
    assert.equal(difference({...sample(), overview: false}).boxes, null);
});
