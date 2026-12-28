/**
 * Reads the live document into the units paginate.js breaks between.
 *
 * Called with the pagination spacers taken out of the layout (repaginate.js),
 * so every rect is the document as it would run with no page breaks at all.
 * All positions are in the page's own px: divided by the zoom the page is
 * drawn at, and measured from the top of the stage.
 */

/** Everything pagination itself put in the document's DOM. */
const OWN_NODES = '.page-spacer, .page-header-row';

const CONTAINERS = new Set(['bulletList', 'orderedList', 'taskList', 'listItem', 'taskItem', 'blockquote', 'callout']);
const LINE_BLOCKS = new Set(['paragraph', 'codeBlock']);
const FORCED_BREAKS = new Set(['pageBreak', 'sectionBreak']);

/** A repeated table header may take at most this share of a page. */
const MAX_HEADER_SHARE = 0.4;

/**
 * Group the rects of one paragraph's inline boxes into its visual lines.
 *
 * Boxes on one line overlap vertically (superscripts, larger words and marks
 * have their own rects); boxes on different lines do not, or only by a sliver
 * at a tight line height. The boundary between two lines is halfway between
 * them, which is where their line boxes meet.
 *
 * @param {Array<{top: number, bottom: number}>} rects
 * @param {{top: number, bottom: number}} block - the paragraph's own box
 * @returns {Array<{top: number, bottom: number}>} at least one line, covering the block from top to bottom
 */
export function groupLines(rects, block) {
    const lines = [];
    const sorted = rects.filter((r) => r.bottom > r.top).sort((a, b) => a.top - b.top || b.bottom - a.bottom);

    for (const rect of sorted) {
        const line = lines[lines.length - 1];
        const overlap = line ? Math.min(line.bottom, rect.bottom) - rect.top : 0;
        if (line && overlap > Math.min(rect.bottom - rect.top, line.bottom - line.top) / 2) {
            line.bottom = Math.max(line.bottom, rect.bottom);
        } else {
            lines.push({ top: rect.top, bottom: rect.bottom });
        }
    }

    if (lines.length === 0) {
        return [{ top: block.top, bottom: block.bottom }];
    }

    const edges = [block.top];
    for (let i = 1; i < lines.length; i++) {
        edges.push((lines[i - 1].bottom + lines[i].top) / 2);
    }
    edges.push(block.bottom);

    return lines.map((_, i) => ({ top: edges[i], bottom: edges[i + 1] }));
}

/**
 * The rows of a table as units-to-be: rows a merged cell joins cannot be
 * parted, so they come back as one group.
 *
 * @param {number[]} spans - per row, the tallest rowspan any of its cells has
 * @returns {number[]} the index of the first row of each group
 */
export function rowGroups(spans) {
    const starts = [];
    let joinedUntil = 0;

    spans.forEach((span, row) => {
        if (row >= joinedUntil) {
            starts.push(row);
        }
        joinedUntil = Math.max(joinedUntil, row + Math.max(1, span));
    });

    return starts;
}

/** Whether a table's first row is a header: every cell in it is a header cell, and rows follow it. */
export function hasHeaderRow(table) {
    const first = table.firstChild;
    if (!first || table.childCount < 2 || first.childCount === 0) {
        return false;
    }
    let header = true;
    first.forEach((cell) => {
        header = header && cell.type.name === 'tableHeader' && (cell.attrs.rowspan ?? 1) === 1;
    });

    return header;
}

/** A table's own rows (never those of a table inside one of its cells, never a repeated header). */
export function tableRows(tableDom) {
    return Array.from(tableDom.querySelectorAll(':scope > table > tbody > tr, :scope > tbody > tr'))
        .filter((row) => !row.matches(OWN_NODES));
}

/**
 * @param {import('@tiptap/pm/view').EditorView} view
 * @param {{scale: number, originTop: number, bodyHeight: number}} frame
 * @returns {Array<import('./paginate').Unit & {pos: number, kind: 'block'|'line'|'row', dom: HTMLElement, headerRow?: HTMLElement}>}
 */
export function collectUnits(view, { scale, originTop, bodyHeight }) {
    const units = [];
    let forced = false;

    const box = (dom) => {
        const rect = dom.getBoundingClientRect();

        return { top: (rect.top - originTop) / scale, bottom: (rect.bottom - originTop) / scale };
    };

    const push = (unit) => {
        units.push(forced ? { ...unit, forced: true } : unit);
        forced = false;
    };

    const atomic = (node, pos, dom) => push({
        ...box(dom), pos, dom, kind: 'block', keepWithNext: node.type.name === 'heading',
    });

    const lines = (node, pos, dom) => {
        const range = document.createRange();
        range.selectNodeContents(dom);
        const rects = Array.from(range.getClientRects(), (r) => ({
            top: (r.top - originTop) / scale, bottom: (r.bottom - originTop) / scale,
        }));
        const grouped = groupLines(rects, box(dom));

        grouped.forEach((line, i) => push({
            ...line, pos, dom, kind: i === 0 ? 'block' : 'line', line: i, lines: grouped.length,
        }));
    };

    const table = (node, pos, dom) => {
        const rows = tableRows(dom);
        if (rows.length !== node.childCount) {
            atomic(node, pos, dom);

            return;
        }

        const positions = [];
        const spans = [];
        node.forEach((row, offset) => {
            positions.push(pos + 1 + offset);
            let span = 1;
            row.forEach((cell) => {
                span = Math.max(span, cell.attrs.rowspan ?? 1);
            });
            spans.push(span);
        });

        const headerRow = hasHeaderRow(node) ? rows[0] : null;
        const headerBox = headerRow ? box(headerRow) : null;
        const headerHeight = headerBox ? headerBox.bottom - headerBox.top : 0;
        const repeats = headerRow !== null && headerHeight <= bodyHeight * MAX_HEADER_SHARE;
        const starts = rowGroups(spans);
        let columns = 0;
        node.firstChild.forEach((cell) => {
            columns += cell.attrs.colspan ?? 1;
        });

        starts.forEach((row, i) => {
            const last = (starts[i + 1] ?? rows.length) - 1;
            push({
                top: box(rows[row]).top,
                bottom: box(rows[last]).bottom,
                pos: positions[row],
                dom: rows[row],
                kind: 'row',
                columns,
                keepWithNext: headerRow !== null && row === 0,
                ...(repeats && row > 0 ? { repeatHeader: headerHeight, headerRow } : {}),
            });
        });
        hoist(units.length - starts.length, pos, dom);
    };

    /**
     * The first and last pieces of a container carry its edges: a break before
     * its first piece is a break before the container itself, and the last
     * piece fits only if the container's own bottom does.
     */
    const hoist = (first, pos, dom) => {
        if (first >= units.length) {
            return;
        }
        const edges = box(dom);
        units[first] = { ...units[first], pos, dom, kind: 'block', top: edges.top };
        const last = units.length - 1;
        units[last] = { ...units[last], bottom: Math.max(units[last].bottom, edges.bottom) };
    };

    const visit = (node, pos) => {
        const type = node.type.name;
        if (FORCED_BREAKS.has(type)) {
            // Drawn as the end of the page, not as a thing on it. Leading, trailing and doubled breaks make no
            // blank page: `forced` only ever marks the next piece of content.
            forced = true;

            return;
        }

        const dom = view.nodeDOM(pos);
        if (!(dom instanceof HTMLElement)) {
            return;
        }

        if (LINE_BLOCKS.has(type)) {
            lines(node, pos, dom);
        } else if (type === 'table') {
            table(node, pos, dom);
        } else if (CONTAINERS.has(type) && (type !== 'callout' || dom.getBoundingClientRect().height / scale > bodyHeight)) {
            // A callout is a drawn box: it stays in one piece unless no page could hold it.
            const first = units.length;
            node.forEach((child, offset) => visit(child, pos + 1 + offset));
            hoist(first, pos, dom);
        } else {
            atomic(node, pos, dom);
        }
    };

    view.state.doc.forEach((node, offset) => visit(node, offset));

    return units;
}

/**
 * The document position where a visual line starts. Read from the text's own
 * rects, never from screen coordinates (posAtCoords() only sees what is
 * scrolled into view, and most page breaks are not).
 *
 * @param {import('@tiptap/pm/view').EditorView} view
 * @param {HTMLElement} dom - the paragraph
 * @param {number} lineTop - the top of the line, in client px
 * @returns {number|null}
 */
export function positionOfLine(view, dom, lineTop) {
    const below = (rect) => rect.bottom > rect.top && (rect.top + rect.bottom) / 2 > lineTop;
    const walker = document.createTreeWalker(dom, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT, {
        acceptNode(node) {
            if (node.nodeType === Node.TEXT_NODE) {
                return NodeFilter.FILTER_ACCEPT;
            }
            if (node.matches(OWN_NODES)) {
                return NodeFilter.FILTER_REJECT;
            }

            // An inline atom (a variable, a cross-reference) is one piece.
            return node.contentEditable === 'false' ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
        },
    });
    const range = document.createRange();

    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        if (node.nodeType !== Node.TEXT_NODE) {
            if (below(node.getBoundingClientRect())) {
                return view.posAtDOM(node.parentNode, Array.prototype.indexOf.call(node.parentNode.childNodes, node));
            }
            continue;
        }
        if (node.parentElement?.closest('[contenteditable="false"]')) {
            continue;
        }

        range.selectNodeContents(node);
        if (!Array.from(range.getClientRects()).some(below)) {
            continue;
        }

        const isBelow = (offset) => {
            range.setStart(node, offset);
            range.setEnd(node, offset + 1);
            const rects = range.getClientRects();

            return rects.length > 0 && below(rects[rects.length - 1]);
        };
        let low = 0;
        let high = node.length - 1;
        while (low < high) {
            const middle = (low + high) >> 1;
            if (isBelow(middle)) {
                high = middle;
            } else {
                low = middle + 1;
            }
        }
        // Never between the two halves of one character.
        const code = node.data.charCodeAt(low);
        const offset = code >= 0xdc00 && code <= 0xdfff ? low - 1 : low;

        return view.posAtDOM(node, offset);
    }

    return null;
}
