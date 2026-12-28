/**
 * The one page geometry. Sheet size, margins, header and footer position, the
 * body box and the gap between sheets all come from resolveGeometry(), and
 * everything that draws or measures a page reads them from here: measuring
 * (units.js), the page breaks (paginate.js), the spacers (spacers.js), the
 * sheets (sheets.js), the thumbnails (viewModes.js) and, through the custom
 * properties of geometryVars(), the CSS. Pure, no DOM.
 */

/** Portrait sizes in mm: the same table App\Print\PageSetup::SIZES validates against. */
const PAGE_SIZES_MM = {
    A4: [210, 297],
    A3: [297, 420],
    Letter: [215.9, 279.4],
};

const DEFAULT_MARGINS = { top: '25mm', right: '20mm', bottom: '25mm', left: '20mm' };

const ALIGNMENTS = ['left', 'center', 'right'];

/** The desk showing between two sheets, in CSS px at 100%. */
export const SHEET_GAP_PX = 28;

/** The smallest body box a page may be left with, whatever its margins say. */
const MIN_BODY_PX = 96;

/** CSS px per unit, at the 96px-per-inch ratio every browser uses. */
const PX_PER_UNIT = { px: 1, pt: 96 / 72, mm: 96 / 25.4, cm: 960 / 25.4, in: 96, em: 16, rem: 16 };

/**
 * A length App\Styles\TokenGuard accepts, in CSS px. `percentOf` is what a
 * percentage margin is a percentage of (the page width, as in CSS).
 */
export function lengthToPx(length, percentOf = 0) {
    const match = /^(\d+(?:\.\d+)?)(px|pt|mm|cm|in|em|rem|%)$/.exec(String(length ?? '').trim());
    if (!match) {
        return null;
    }
    const value = parseFloat(match[1]);

    return match[2] === '%' ? (value / 100) * percentOf : value * PX_PER_UNIT[match[2]];
}

/** Two opposite margins, scaled down together when they would leave no body between them. */
function fitMargins(start, end, extent) {
    const available = Math.max(0, extent - MIN_BODY_PX);
    const total = start + end;

    return total > available ? [(start / total) * available, (end / total) * available] : [start, end];
}

/**
 * @param {{size?: string, orientation?: string, margins?: object, headerAlign?: string, footerAlign?: string}} setup
 *   what App\Print\PageSetup::toArray() resolved for the document
 */
export function resolveGeometry(setup = {}) {
    const [portraitWidth, portraitHeight] = PAGE_SIZES_MM[setup.size] || PAGE_SIZES_MM.A4;
    const landscape = setup.orientation === 'landscape';
    const width = lengthToPx(`${landscape ? portraitHeight : portraitWidth}mm`);
    const height = lengthToPx(`${landscape ? portraitWidth : portraitHeight}mm`);

    const margin = (side) => lengthToPx(setup.margins?.[side], width) ?? lengthToPx(DEFAULT_MARGINS[side]);
    const [top, bottom] = fitMargins(margin('top'), margin('bottom'), height);
    const [left, right] = fitMargins(margin('left'), margin('right'), width);
    const align = (value) => (ALIGNMENTS.includes(value) ? value : 'left');

    return {
        width,
        height,
        margins: { top, right, bottom, left },
        bodyWidth: width - left - right,
        bodyHeight: height - top - bottom,
        gap: SHEET_GAP_PX,
        headerAlign: align(setup.headerAlign),
        footerAlign: align(setup.footerAlign),
    };
}

/**
 * Where every sheet sits, stacked down the desk. `extras[i]` is how much
 * taller than the paper page i has to be: 0 for every ordinary page, and only
 * more when it holds one thing that cannot be divided and is taller than a
 * page (paginate.js), which is shown whole rather than cut off.
 *
 * @returns {{sheets: Array<{top: number, height: number, bodyTop: number}>, height: number}}
 */
export function stackSheets(geometry, extras) {
    let top = 0;
    const sheets = extras.map((extra) => {
        const sheet = { top, height: geometry.height + extra, bodyTop: top + geometry.margins.top };
        top += sheet.height + geometry.gap;

        return sheet;
    });

    return { sheets, height: Math.max(0, top - geometry.gap) };
}

/** The geometry as the custom properties paper.css reads. */
export function geometryVars(geometry) {
    return {
        '--page-width': `${geometry.width}px`,
        '--page-height': `${geometry.height}px`,
        '--page-margin-top': `${geometry.margins.top}px`,
        '--page-margin-right': `${geometry.margins.right}px`,
        '--page-margin-bottom': `${geometry.margins.bottom}px`,
        '--page-margin-left': `${geometry.margins.left}px`,
        '--page-body-height': `${geometry.bodyHeight}px`,
        '--page-header-align': geometry.headerAlign,
        '--page-footer-align': geometry.footerAlign,
    };
}

/** The zoom levels the editor offers; 'auto' fits the page to the room there is. */
export const ZOOM_LEVELS = ['auto', 0.5, 0.75, 0.9, 1, 1.25, 1.5, 2];

/** A stored or chosen zoom value, or 'auto' for anything not on the list. */
export function normaliseZoom(value) {
    const number = Number(value);

    return ZOOM_LEVELS.includes(number) ? number : 'auto';
}

/** The scale to draw at. 'auto' shrinks a page to the room there is and never enlarges one. */
export function resolveScale(zoom, availableWidth, pageWidth) {
    if (zoom !== 'auto') {
        return zoom;
    }
    if (!(availableWidth > 0) || !(pageWidth > 0)) {
        return 1;
    }

    return Math.min(1, availableWidth / pageWidth);
}
