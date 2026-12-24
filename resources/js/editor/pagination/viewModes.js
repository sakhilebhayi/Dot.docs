/**
 * The page-view modes. Pages, Single page and Focus are arrangements of the
 * one live document; Overview draws a small copy of every page; Print preview
 * is not computed here at all, it embeds the real exported PDF.
 */
import { createSheet, fillBands } from './sheets.js';

export const MODES = ['continuous', 'single', 'multi-page', 'focus', 'print-preview'];

const CLASS_BY_MODE = {
    // The default: sheets of paper, one under the other. (The stored name predates the sheets.)
    continuous: ['dotdoc-paginated'],
    single: ['dotdoc-paginated', 'dotdoc-mode-single'],
    'multi-page': ['dotdoc-paginated', 'dotdoc-mode-multi-page'],
    focus: ['dotdoc-mode-focus'],
    'print-preview': ['dotdoc-mode-print-preview'],
};

/** @param {string} mode @returns {string[]} */
export function classesForMode(mode) {
    return CLASS_BY_MODE[mode] || CLASS_BY_MODE.continuous;
}

/**
 * Apply a view mode to `.editor-main`, the element around the desk. What
 * replaces the document (the PDF, the overview) is mounted inside `.canvas`,
 * where the document was: beside it, it would land under an empty desk.
 *
 * @param {HTMLElement} canvasEl
 * @param {string} mode
 * @param {object} opts - pdfPreviewUrl, plus everything renderThumbnailGrid() needs
 */
export function applyMode(canvasEl, mode, opts) {
    Object.values(CLASS_BY_MODE).flat().forEach((cls) => canvasEl.classList.remove(cls));
    classesForMode(mode).forEach((cls) => canvasEl.classList.add(cls));

    const mountEl = canvasEl.querySelector('.canvas') || canvasEl;

    let iframe = canvasEl.querySelector('.dotdoc-print-preview-frame');
    if (mode === 'print-preview') {
        if (!iframe) {
            iframe = document.createElement('iframe');
            iframe.className = 'dotdoc-print-preview-frame';
            iframe.title = 'Print preview';
            mountEl.appendChild(iframe);
        }
        iframe.src = opts.pdfPreviewUrl || 'about:blank';
    } else if (iframe) {
        iframe.remove();
    }

    let grid = canvasEl.querySelector('.dotdoc-multi-page-grid');
    if (mode === 'multi-page') {
        if (!grid) {
            grid = document.createElement('div');
            grid.className = 'dotdoc-multi-page-grid';
            mountEl.appendChild(grid);
        }
        renderThumbnailGrid(grid, opts);
    } else if (grid) {
        grid.remove();
    }
}

/** A copy holds some of a table's rows, and would size its columns from those alone: it takes the real table's widths. */
function keepColumnWidths(paper, content) {
    content.querySelectorAll('table').forEach((table) => {
        const known = table.querySelector('tr[data-id]')?.dataset.id;
        const live = known && paper.querySelector(`tr[data-id="${CSS.escape(known)}"]`)?.closest('table');
        const row = Array.from((live || table).querySelectorAll('tr:not(.page-spacer, .page-header-row)'))
            .find((tr) => Array.from(tr.cells).every((cell) => cell.colSpan === 1));
        if (!live || !row) {
            return;
        }
        const group = document.createElement('colgroup');
        Array.from(row.cells).forEach((cell) => {
            const col = document.createElement('col');
            col.style.width = `${cell.offsetWidth}px`;
            group.appendChild(col);
        });
        table.querySelector(':scope > colgroup')?.remove();
        table.prepend(group);
        table.style.tableLayout = 'fixed';
    });
}

/**
 * A copy of what one page holds: everything between the spacer that opens it
 * and the one that closes it. A page may start and end in the middle of a
 * paragraph, a list or a table; cloneContents() rebuilds the half-elements
 * below the point both ends share, and the loop puts back the ones above it
 * (a page wholly inside one table is otherwise loose rows with no table).
 *
 * @returns {DocumentFragment | null}
 */
function pageContent(paper, spacers, page, pages) {
    if (spacers.length !== pages - 1 || !paper.firstChild) {
        return null;
    }

    const range = document.createRange();
    if (page === 1) {
        range.setStart(paper, 0);
    } else {
        range.setStartAfter(spacers[page - 2]);
    }
    if (page === pages) {
        range.setEnd(paper, paper.childNodes.length);
    } else {
        range.setEndBefore(spacers[page - 1]);
    }

    const content = range.cloneContents();
    let ancestor = range.commonAncestorContainer;
    while (ancestor !== paper) {
        if (ancestor.nodeType === Node.ELEMENT_NODE) {
            const shell = ancestor.cloneNode(false);
            shell.append(...content.childNodes);
            content.appendChild(shell);
        }
        ancestor = ancestor.parentNode;
    }
    keepColumnWidths(paper, content);
    // The live block is the only one an id may find.
    content.querySelectorAll('[data-id]').forEach((el) => el.removeAttribute('data-id'));

    return content;
}

/**
 * One small page: the same sheet, header, footer and margins as the real one,
 * drawn at its own size and scaled down to the box. `.paper` is on the text's
 * wrapper so the document's style applies to the copy.
 */
function renderThumbnail(content, geometry, bands, page, pages) {
    const box = document.createElement('div');
    box.className = 'dotdoc-thumbnail';
    box.style.aspectRatio = `${geometry.width} / ${geometry.height}`;

    const inner = document.createElement('div');
    inner.className = 'dotdoc-thumbnail-inner';
    inner.setAttribute('aria-hidden', 'true');
    const sheet = createSheet();
    fillBands(sheet, bands, page, pages);
    const text = document.createElement('div');
    text.className = 'paper';
    if (content) {
        text.appendChild(content);
    }
    inner.append(sheet, text);
    box.appendChild(inner);

    return box;
}

/**
 * One box per page, for the overview and for the pages rail. Navigation only:
 * a page is where the text happened to break, not a thing to move or delete.
 *
 * @param {HTMLElement} container
 * @param {{paper: HTMLElement, geometry: object, vars: object, bands: object, pageCount: number, currentPage: number, goToPage: (n: number) => void}} opts
 */
export function renderThumbnailGrid(container, opts) {
    const { paper, geometry, bands, pageCount, currentPage } = opts;
    const spacers = Array.from(paper.querySelectorAll('.page-spacer'));
    Object.entries(opts.vars).forEach(([name, value]) => container.style.setProperty(name, value));

    const boxes = Array.from({ length: pageCount }, (_, i) => {
        const page = i + 1;
        const box = renderThumbnail(pageContent(paper, spacers, page, pageCount), geometry, bands, page, pageCount);
        box.classList.toggle('is-current', page === currentPage);

        // The picture of the page is not the button's text: a real button lies over it and says only which page.
        const open = document.createElement('button');
        open.type = 'button';
        open.className = 'dotdoc-thumbnail-open';
        open.setAttribute('aria-label', `Page ${page} of ${pageCount}`);
        open.addEventListener('click', () => opts.goToPage(page));

        const label = document.createElement('span');
        label.className = 'dotdoc-thumbnail-number';
        label.textContent = String(page);
        label.setAttribute('aria-hidden', 'true');
        box.append(label, open);

        return box;
    });

    container.replaceChildren(...boxes);
    if (boxes.length > 0) {
        container.style.setProperty('--thumbnail-scale', String(boxes[0].clientWidth / geometry.width || 0.2));
    }
}
