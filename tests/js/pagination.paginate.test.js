import assert from 'node:assert/strict';
import test from 'node:test';

import { nearestOnLine, onOneLine } from '../../resources/js/editor/pagination/caret.js';
import { paginate } from '../../resources/js/editor/pagination/paginate.js';
import { groupLines, rowGroups } from '../../resources/js/editor/pagination/units.js';

const BODY = 1000;

/** Units of the given heights, one under the other. */
function stack(...units) {
    let top = 0;

    return units.map((unit) => {
        const { height, ...rest } = typeof unit === 'number' ? { height: unit } : unit;
        const placed = { top, bottom: top + height, ...rest };
        top += height;

        return placed;
    });
}
const lines = (count, height = 100) => Array.from({ length: count }, (_, line) => ({ height, line, lines: count }));
const starts = (units) => paginate(units, BODY, 0).map((page) => page.start);

test('an empty document is one page, and one that just fits stays one page', () => {
    assert.deepEqual(paginate([], BODY, 0), [{ start: 0, extra: 0 }]);
    assert.deepEqual(starts(stack(600, 400)), [0]);
    assert.deepEqual(starts(stack(600, 400.4)), [0], 'rounding is not an overflow');
});

test('what does not fit starts the next page', () => {
    assert.deepEqual(starts(stack(600, 401, 599, 1)), [0, 1, 3]);
});

test('a paragraph breaks between lines, with at least two on each side', () => {
    assert.deepEqual(starts(stack(...lines(15))), [0, 10]);
    assert.deepEqual(starts(stack(...lines(11))), [0, 9], 'one line alone at the top of a page is taken two');
    assert.deepEqual(starts(stack(900, ...lines(5))), [0, 1], 'one line alone at the foot goes with the rest');
});

test('a heading is never the last thing on a page, nor two of them', () => {
    const heading = { height: 50, keepWithNext: true };
    assert.deepEqual(starts(stack(940, heading, 100)), [0, 1]);
    assert.deepEqual(starts(stack(890, heading, heading, 100)), [0, 1]);
});

test('a page of nothing but headings still breaks', () => {
    const heading = { height: 400, keepWithNext: true };
    assert.deepEqual(starts(stack(heading, heading, heading, heading)), [0, 2]);
});

test('a manual break starts a page, and one before the first thing makes no blank page', () => {
    assert.deepEqual(starts(stack(100, { height: 100, forced: true }, 100)), [0, 1]);
    assert.deepEqual(starts(stack({ height: 100, forced: true }, 100)), [0]);
});

test('a repeated table header takes its height off every page the table continues on', () => {
    const row = { height: 100, repeatHeader: 100 };
    assert.deepEqual(starts(stack({ height: 100, keepWithNext: true }, ...Array(20).fill(row))), [0, 10, 19]);
});

test('something taller than a page makes its own page taller instead of being cut off', () => {
    assert.deepEqual(paginate(stack(100, 1300, 100), BODY, 0), [
        { start: 0, extra: 0 }, { start: 1, extra: 300 }, { start: 2, extra: 0 },
    ]);
});

test('boxes on one line make one line, whatever their sizes', () => {
    const grouped = groupLines([
        { top: 10, bottom: 30 }, { top: 6, bottom: 18 }, { top: 40, bottom: 60 }, { top: 10, bottom: 30 },
    ], { top: 0, bottom: 70 });
    assert.deepEqual(grouped, [{ top: 0, bottom: 35 }, { top: 35, bottom: 70 }]);
    assert.deepEqual(groupLines([], { top: 5, bottom: 25 }), [{ top: 5, bottom: 25 }], 'an empty paragraph is one line');
});

test('rows joined by a merged cell stay together', () => {
    assert.deepEqual(rowGroups([1, 3, 1, 1, 1]), [0, 1, 4]);
    assert.deepEqual(rowGroups([1, 1]), [0, 1]);
});

test('up and down over a page break keep the column and stay on the line', () => {
    // Ten positions to a line, ten px apart, two lines.
    const coordsAt = (pos) => ({ left: (pos % 10) * 10, top: Math.floor(pos / 10) * 20, bottom: Math.floor(pos / 10) * 20 + 18 });
    assert.equal(nearestOnLine(coordsAt, 10, 1, 19, 34), 13);
    assert.equal(nearestOnLine(coordsAt, 10, 1, 13, 90), 13, 'a shorter line ends where it ends');
    assert.equal(nearestOnLine(coordsAt, 9, -1, 0, 52), 5);
    assert.equal(onOneLine({ top: 0, bottom: 18 }, { top: 20, bottom: 38 }), false);
});
