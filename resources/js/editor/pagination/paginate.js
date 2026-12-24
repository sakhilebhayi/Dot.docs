/**
 * Which piece of the document starts each page. Pure, no DOM.
 *
 * units.js reads the document, laid out as if it had no page breaks, into a
 * flat list of UNITS: the smallest pieces a page break may not cut (a line of
 * a paragraph, a table row, a heading, a picture). Their positions already
 * contain every margin and every collapsed margin, because the browser laid
 * them out, so nothing here adds heights up.
 *
 * @typedef {Object} Unit
 * @property {number} top - where it starts in the unbroken layout, in px
 * @property {number} bottom - where it ends
 * @property {boolean} [forced] - a manual page break comes right before it
 * @property {boolean} [keepWithNext] - a heading, or a table's header row: never the last thing on a page
 * @property {number} [line] - its line number in its paragraph, from 0
 * @property {number} [lines] - how many lines that paragraph has
 * @property {number} [repeatHeader] - the height of the table header repeated above it when it starts a page
 *
 * @typedef {Object} Page
 * @property {number} start - index of its first unit
 * @property {number} extra - px it must be taller than the paper (see stackSheets())
 */

/** Rounding slack: a line that misses by less than half a pixel fits. */
const TOLERANCE = 0.5;

/** The fewest lines of one paragraph that may stand alone at the foot or the head of a page. */
const MIN_LINES = 2;

/**
 * Where to break so that unit `at` moves to the next page, moved earlier when
 * breaking exactly there would strand a line or part a heading from its text.
 * Never earlier than the page's second unit: a page always keeps something.
 */
function breakBefore(units, at, pageStart) {
    let index = at;
    const { line = 0, lines = 1 } = units[at];

    if (line > 0) {
        const paragraphStart = at - line;
        // Widow: leave at least MIN_LINES to start the next page.
        index = Math.min(at, paragraphStart + lines - MIN_LINES);
        // Orphan: with fewer than MIN_LINES left behind, the whole paragraph goes.
        if (index - paragraphStart < MIN_LINES) {
            index = paragraphStart;
        }
    }

    while (index - 1 > pageStart && units[index - 1].keepWithNext) {
        index -= 1;
    }

    // Nothing on this page but headings, or nothing earlier to break at: accept the break as it fell.
    return index > pageStart && !units[index - 1].keepWithNext ? index : at;
}

/**
 * @param {Unit[]} units
 * @param {number} bodyHeight - the height of a page's body box
 * @param {number} bodyTop - where the first page's body box starts, in the units' own coordinates
 * @returns {Page[]} always at least one page
 */
export function paginate(units, bodyHeight, bodyTop = units[0]?.top ?? 0) {
    const pages = [{ start: 0, extra: 0 }];
    let page = pages[0];
    // Where the page's body box starts in the unbroken layout, and what a repeated table header takes off it.
    let origin = bodyTop;
    let reserved = 0;

    const open = (index) => {
        page = { start: index, extra: 0 };
        pages.push(page);
        origin = units[index].top;
        reserved = units[index].repeatHeader ?? 0;
    };

    for (let i = 0; i < units.length; i++) {
        const unit = units[i];
        const overflow = () => unit.bottom - origin + reserved - bodyHeight;

        if (i > page.start) {
            if (unit.forced) {
                open(i);
            } else if (overflow() > TOLERANCE) {
                const at = breakBefore(units, i, page.start);
                open(at);
                // Units moved down with this one are measured again on their new page.
                i = at - 1;
                continue;
            }
        }

        if (overflow() > TOLERANCE) {
            page.extra = Math.max(page.extra, overflow());
        }
    }

    return pages;
}
