import assert from 'node:assert/strict';
import test from 'node:test';

import {
    geometryVars, lengthToPx, normaliseZoom, resolveGeometry, resolveScale, SHEET_GAP_PX, stackSheets,
} from '../../resources/js/editor/pagination/geometry.js';

// The PDF's side of the same geometry is tests/Unit/Print/PageGeometryTest.php.
const near = (actual, expected) => assert.ok(Math.abs(actual - expected) < 0.01, `${actual} is not ${expected}`);

test('every unit a margin may be written in', () => {
    near(lengthToPx('96px'), 96);
    near(lengthToPx('72pt'), 96);
    near(lengthToPx('25.4mm'), 96);
    near(lengthToPx('2.54cm'), 96);
    near(lengthToPx('1in'), 96);
    near(lengthToPx('2em'), 32);
    near(lengthToPx('10%', 500), 50);
    assert.equal(lengthToPx('wide'), null);
    assert.equal(lengthToPx(null), null);
});

test('A4 portrait, with the margins every document starts with', () => {
    const page = resolveGeometry({ size: 'A4', orientation: 'portrait', margins: {} });
    near(page.width, 793.7);
    near(page.height, 1122.52);
    near(page.margins.top, 94.49);
    near(page.margins.left, 75.59);
    near(page.bodyWidth, page.width - page.margins.left - page.margins.right);
    near(page.bodyHeight, page.height - page.margins.top - page.margins.bottom);
});

test('landscape turns the page, and unknown values fall back', () => {
    const page = resolveGeometry({ size: 'Letter', orientation: 'landscape' });
    near(page.width, 1056);
    near(page.height, 816);
    near(resolveGeometry({ size: 'Poster' }).width, 793.7);
    assert.equal(resolveGeometry({ footerAlign: 'justify' }).footerAlign, 'left');
    assert.equal(resolveGeometry({ footerAlign: 'right' }).footerAlign, 'right');
});

test('margins never leave a page without a body', () => {
    const page = resolveGeometry({ margins: { top: '400mm', bottom: '200mm' } });
    near(page.bodyHeight, 96);
    near(page.margins.top, page.margins.bottom * 2);
});

test('the CSS gets the same numbers the page breaks are worked out from', () => {
    const page = resolveGeometry({ margins: { left: '35mm' }, headerAlign: 'center' });
    const vars = geometryVars(page);
    assert.equal(vars['--page-width'], `${page.width}px`);
    assert.equal(vars['--page-margin-left'], `${page.margins.left}px`);
    assert.equal(vars['--page-body-height'], `${page.bodyHeight}px`);
    assert.equal(vars['--page-header-align'], 'center');
});

test('sheets are stacked with one gap between them, a taller one pushing the rest down', () => {
    const page = resolveGeometry();
    const { sheets, height } = stackSheets(page, [0, 50, 0]);
    near(sheets[1].top - (sheets[0].top + sheets[0].height), SHEET_GAP_PX);
    near(sheets[2].top - (sheets[1].top + sheets[1].height), SHEET_GAP_PX);
    near(sheets[1].height, page.height + 50);
    near(sheets[2].bodyTop, sheets[2].top + page.margins.top);
    near(height, sheets[2].top + page.height);
});

test('Fit shrinks a page to the room there is and never enlarges it; a chosen zoom is kept', () => {
    assert.equal(resolveScale('auto', 400, 800), 0.5);
    assert.equal(resolveScale('auto', 2000, 800), 1);
    assert.equal(resolveScale(2, 400, 800), 2);
    assert.equal(normaliseZoom('1.5'), 1.5);
    assert.equal(normaliseZoom('7'), 'auto');
    assert.equal(normaliseZoom('nonsense'), 'auto');
});
