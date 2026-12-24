/**
 * The spacers: what moves the text of the next page down onto its own sheet.
 *
 * The document stays ONE editable flow (saving, co-editing, undo and block ids
 * all depend on that). At every page break an invisible spacer is put into it
 * as a decoration, exactly as tall as the rest of the page, its bottom margin,
 * the desk between the sheets and the next page's top margin. A spacer draws
 * nothing: the sheets, headers and footers are sheets.js's.
 */
import { Decoration, DecorationSet } from '@tiptap/pm/view';

import { paginationPluginKey } from './plugin.js';

function blockSpacer() {
    const el = document.createElement('div');
    el.className = 'page-spacer';
    el.contentEditable = 'false';
    el.setAttribute('aria-hidden', 'true');

    return el;
}

function lineSpacer(inCode) {
    const el = document.createElement('span');
    // On a line of its own, so the line above it still ends in an ordinary wrap (and stays justified). Code does
    // not wrap, so there it has to be a block.
    el.className = inCode ? 'page-spacer page-spacer-code' : 'page-spacer page-spacer-line';
    el.contentEditable = 'false';
    el.setAttribute('aria-hidden', 'true');

    return el;
}

/**
 * Inside a table the spacer is a real, empty row across every column: the one
 * thing a table can hold that takes height without having a say in the width
 * of its columns.
 */
function rowSpacer(columns) {
    const row = document.createElement('tr');
    row.className = 'page-spacer page-spacer-row';
    row.contentEditable = 'false';
    row.setAttribute('aria-hidden', 'true');
    const cell = document.createElement('td');
    cell.colSpan = columns;
    row.appendChild(cell);

    return row;
}

/**
 * The table's header row again, at the top of the page it continues on. A copy
 * of the real row, so its columns are the table's own. Ids come off: a comment
 * or a cross-reference looks a block up by its id and must find the real one.
 */
function fillHeaderRow(row, headerRow) {
    const cells = headerRow ? Array.from(headerRow.cells, (cell) => cell.cloneNode(true)) : [];
    cells.forEach((cell) => {
        [cell, ...cell.querySelectorAll('[data-id]')].forEach((el) => el.removeAttribute('data-id'));
        cell.querySelectorAll('.column-resize-handle').forEach((el) => el.remove());
    });
    const next = document.createElement('tr');
    next.append(...cells);
    if (next.innerHTML !== row.innerHTML) {
        row.replaceChildren(...cells);
    }
}

function headerRowCopy() {
    const row = document.createElement('tr');
    row.className = 'page-header-row';
    row.contentEditable = 'false';
    row.setAttribute('aria-hidden', 'true');

    return row;
}

/** The decorations of one page break. Keys are by page, so an unmoved break keeps its elements. */
function breakDecorations({ pos, unit }, page) {
    const key = `page-${page}-${unit.kind}`;

    if (unit.kind === 'row') {
        return [
            Decoration.widget(pos, () => rowSpacer(unit.columns), { side: -2, key: `${key}-${unit.columns}` }),
            // Always there, empty without a header to repeat: two rows, so the table's striping does not flip.
            Decoration.widget(pos, headerRowCopy, { side: -1, key: `${key}-header` }),
        ];
    }

    if (unit.kind === 'line') {
        const inCode = unit.dom.tagName === 'PRE';

        return [Decoration.widget(pos, () => lineSpacer(inCode), { side: -1, key: `${key}-${inCode}` })];
    }

    return [Decoration.widget(pos, blockSpacer, { side: -1, key })];
}

const signature = (decorations) => decorations.map((d) => `${d.from}:${d.spec.key}`).join('|');

/**
 * Put one spacer at every break. Dispatches only when a break moved: typing
 * inside a page costs no transaction.
 *
 * @param {import('@tiptap/pm/view').EditorView} view
 * @param {Array<{pos: number, unit: object}>} breaks
 */
export function placeSpacers(view, breaks) {
    const wanted = breaks.flatMap((b, i) => breakDecorations(b, i + 2));
    const current = paginationPluginKey.getState(view.state);
    const ordered = [...wanted].sort((a, b) => a.from - b.from || a.spec.side - b.spec.side);
    const present = current.find().sort((a, b) => a.from - b.from || a.spec.side - b.spec.side);

    if (signature(ordered) !== signature(present)) {
        const tr = view.state.tr.setMeta(paginationPluginKey, DecorationSet.create(view.state.doc, wanted));
        view.dispatch(tr.setMeta('addToHistory', false));
    }

    const copies = view.dom.querySelectorAll('.page-header-row');
    breaks.filter((b) => b.unit.kind === 'row').forEach((b, i) => {
        if (copies[i]) {
            fillHeaderRow(copies[i], b.unit.headerRow ?? null);
        }
    });
}

/** What a break must bring to the top of the next page's body box. */
function landingTop(spacer) {
    if (spacer.matches('.page-spacer-line, .page-spacer-code, .page-spacer-row')) {
        return spacer.getBoundingClientRect().bottom;
    }

    return (spacer.nextElementSibling ?? spacer).getBoundingClientRect().top;
}

/**
 * Size every spacer so the text after it starts exactly at its page's body
 * box. Measured, then corrected: margins that collapse in the unbroken text
 * and not across a spacer, borders a table shares between rows and the like
 * all end up in the reading instead of in a formula. All the reads come before
 * all the writes, and correcting one spacer moves every later one by the same
 * amount, so one round is enough; the second only takes up rounding.
 *
 * @param {HTMLElement} paper
 * @param {number[]} bodyTops - where the body box of pages 2, 3, ... starts, in page px from the top of the stage
 * @param {number} scale - the zoom the stage is drawn at
 */
export function sizeSpacers(paper, bodyTops, scale) {
    const spacers = Array.from(paper.querySelectorAll('.page-spacer'));
    if (spacers.length !== bodyTops.length) {
        return;
    }

    for (let round = 0; round < 3; round++) {
        const originTop = paper.getBoundingClientRect().top;
        const errors = spacers.map((el, i) => bodyTops[i] - (landingTop(el) - originTop) / scale);
        if (errors.every((error) => Math.abs(error) < 0.25)) {
            return;
        }

        let moved = 0;
        spacers.forEach((el, i) => {
            const height = (parseFloat(el.dataset.height) || 0) + errors[i] - moved;
            moved = errors[i];
            el.dataset.height = String(height);
            const sized = el.matches('.page-spacer-row') ? el.firstElementChild : el;
            sized.style.height = `${Math.max(0, height)}px`;
            // Only with next to no margins can the space between two blocks already be more than the break needs.
            if (sized === el) {
                el.style.marginBottom = height < 0 ? `${height}px` : '';
            }
        });
    }
}
