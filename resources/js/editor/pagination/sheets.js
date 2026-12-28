/**
 * The sheets of paper: one per page, stacked behind the text, each carrying
 * its own header and footer.
 *
 * They are drawn in a layer beside the editor's own element, never inside it,
 * so nothing here is part of the document, the caret or a copied selection. A
 * header and a footer are placed in the page's margins by the same custom
 * properties that place the text (geometryVars(), paper.css), which is why
 * they start and end where the text does on every page.
 */
import { renderBand } from './bands.js';

function createBand(kind) {
    const band = document.createElement('div');
    band.className = `page-band page-${kind}`;
    const text = document.createElement('span');
    text.className = 'page-band-text';
    band.appendChild(text);

    return band;
}

export function createSheet() {
    const sheet = document.createElement('div');
    sheet.className = 'page-sheet';
    sheet.append(createBand('header'), createBand('footer'));

    return sheet;
}

/** Fill one sheet's header and footer for its page. */
export function fillBands(sheet, bands, page, pages) {
    renderBand(sheet.querySelector('.page-header .page-band-text'), bands.header, page, pages);
    renderBand(sheet.querySelector('.page-footer .page-band-text'), bands.footer, page, pages);
}

/**
 * Bring the layer in line with the stack: sheets are added and removed at the
 * end and the rest are reused, so the page numbers are always the count as it
 * is now.
 *
 * @param {HTMLElement} layer
 * @param {{sheets: Array<{top: number, height: number}>}} stack
 * @param {{header: Array, footer: Array}} bands - segments from App\Print\HeaderFooterBands
 */
export function drawSheets(layer, stack, bands) {
    const count = stack.sheets.length;
    while (layer.children.length > count) {
        layer.lastElementChild.remove();
    }
    while (layer.children.length < count) {
        layer.appendChild(createSheet());
    }

    stack.sheets.forEach(({ top, height }, i) => {
        const sheet = layer.children[i];
        sheet.dataset.page = String(i + 1);
        sheet.style.top = `${top}px`;
        sheet.style.height = `${height}px`;
        fillBands(sheet, bands, i + 1, count);
    });
}
