import { paginate } from './paginate.js';
import { stackSheets } from './geometry.js';
import { placeSpacers, sizeSpacers } from './spacers.js';
import { drawSheets } from './sheets.js';
import { collectUnits, positionOfLine } from './units.js';

/**
 * One pagination pass: measure the document without its page breaks, decide
 * the breaks, move the text onto its sheets and draw the sheets. It runs in
 * one go between two paints, so the unbroken layout is never seen.
 *
 * The stage keeps its height while the spacers are out of it (--page-stack-
 * height, set by the last pass), so the scroll position is never clamped.
 *
 * @param {import('@tiptap/pm/view').EditorView} view
 * @param {{stage: HTMLElement, layer: HTMLElement}} surface
 * @param {ReturnType<import('./geometry').resolveGeometry>} geometry
 * @param {{header: Array, footer: Array}} bands
 * @param {number} scale - the zoom the stage is drawn at. Given, not measured: offsetWidth is a whole number, and an
 *   error of half a pixel in 794 is five by the thirteenth page.
 * @returns {number} how many pages there are
 */
export function repaginate(view, { stage, layer }, geometry, bands, scale) {
    const paper = view.dom;

    stage.classList.add('is-measuring');
    // Read with the spacers already out: everything measured below is measured from this same layout.
    const frame = { scale, originTop: paper.getBoundingClientRect().top };
    let breaks;
    let pages;
    try {
        const units = collectUnits(view, { ...frame, bodyHeight: geometry.bodyHeight });
        pages = paginate(units, geometry.bodyHeight, geometry.margins.top);
        breaks = pages.slice(1).map(({ start }) => {
            const unit = units[start];
            const pos = unit.kind === 'line'
                ? positionOfLine(view, unit.dom, unit.top * frame.scale + frame.originTop)
                : unit.pos;

            return { unit, pos: pos ?? unit.pos };
        });
    } finally {
        stage.classList.remove('is-measuring');
    }

    const stack = stackSheets(geometry, pages.map((page) => page.extra));
    placeSpacers(view, breaks);
    sizeSpacers(paper, stack.sheets.slice(1).map((sheet) => sheet.bodyTop), scale);
    stage.style.setProperty('--page-stack-height', `${stack.height}px`);
    drawSheets(layer, stack, bands);

    return pages.length;
}
