import { geometryVars, normaliseZoom, resolveGeometry, resolveScale, stackSheets } from './geometry.js';
import { repaginate } from './repaginate.js';
import { drawSheets } from './sheets.js';
import { applyMode, MODES, renderThumbnailGrid } from './viewModes.js';

/** The modes that show something else in place of the document: nothing can be measured while it is hidden. */
const MODES_THAT_HIDE_PAPER = new Set(['print-preview', 'multi-page']);

/** A pass this quick runs before the next paint; a slower one waits for a pause in the typing. */
const INSTANT_PASS_MS = 12;
const MAX_WAIT_MS = 300;

const ZOOM_KEY = 'dotdoc-zoom';

/**
 * The elements the editor is drawn in, inside its host (`.canvas`, the desk):
 *
 *   .page-frame    the size of the pages as drawn, so the desk can centre and scroll them
 *     .page-stage  the pages at their real size, scaled to the zoom
 *       .page-sheets  the paper, headers and footers (sheets.js)
 *       .paper        ProseMirror's own element: the text, over the sheets
 *
 * Built before the editor, which mounts into the stage.
 */
export function createStage(host) {
    const frame = document.createElement('div');
    frame.className = 'page-frame';
    const stage = document.createElement('div');
    stage.className = 'page-stage';
    const layer = document.createElement('div');
    layer.className = 'page-sheets';
    layer.setAttribute('aria-hidden', 'true');
    stage.appendChild(layer);
    frame.appendChild(stage);
    host.appendChild(frame);

    return { frame, stage, layer };
}

function storedZoom() {
    try {
        return normaliseZoom(window.localStorage.getItem(ZOOM_KEY) ?? 'auto');
    } catch (_) {
        return 'auto';
    }
}

/**
 * Mount pagination for one editor instance; `window.DotDoc.pagination` is the
 * controller this returns (one document editor per page).
 *
 * @param {import('@tiptap/core').Editor} editor
 * @param {HTMLElement} canvasEl - `.editor-main`, the element around the desk
 * @param {{frame: HTMLElement, stage: HTMLElement, layer: HTMLElement}} surface - createStage()'s
 * @param {{pageSetup?: object, headerSegments?: Array, footerSegments?: Array, pdfPreviewUrl?: string}} opts
 */
export function mountPagination(editor, canvasEl, surface, opts = {}) {
    const { frame, stage, layer } = surface;
    const host = frame.parentElement;
    let geometry = resolveGeometry(opts.pageSetup);
    let bands = { header: opts.headerSegments || [], footer: opts.footerSegments || [] };
    let mode = 'continuous';
    let zoom = storedZoom();
    let pageCount = 1;
    let currentPage = 1;
    let timer = null;
    let animationFrame = null;
    let lastPassMs = 0;
    let scale = 1;

    function applyGeometry() {
        Object.entries(geometryVars(geometry)).forEach(([name, value]) => stage.style.setProperty(name, value));
        applyScale();
    }

    /** Zooming only scales the drawing: line breaks, and so page breaks, are the same at every zoom. */
    function applyScale() {
        const style = getComputedStyle(host);
        const room = host.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        scale = resolveScale(zoom, room, geometry.width);
        frame.style.setProperty('--page-scale', String(scale));
        frame.style.setProperty('--page-frame-width', `${geometry.width * scale}px`);
        frame.style.setProperty('--page-frame-height', `${stage.offsetHeight * scale}px`);
    }

    const modeOpts = () => ({
        pdfPreviewUrl: opts.pdfPreviewUrl,
        paper: editor.view.dom,
        geometry,
        vars: geometryVars(geometry),
        bands,
        pageCount,
        currentPage,
        goToPage,
    });

    function schedule() {
        if (lastPassMs <= INSTANT_PASS_MS) {
            animationFrame ??= requestAnimationFrame(run);

            return;
        }
        clearTimeout(timer);
        timer = setTimeout(run, Math.min(MAX_WAIT_MS, lastPassMs * 6));
    }

    function run() {
        cancelAnimationFrame(animationFrame);
        clearTimeout(timer);
        animationFrame = null;
        // A character being composed (IME) must keep its text node: compositionend asks again.
        if (editor.isDestroyed || editor.view.composing || MODES_THAT_HIDE_PAPER.has(mode)) {
            return;
        }
        if (mode !== 'focus') {
            const started = performance.now();
            pageCount = repaginate(editor.view, surface, geometry, bands, scale);
            currentPage = Math.min(currentPage, pageCount);
            applyScale();
            lastPassMs = performance.now() - started;
        }
        refreshRailIfVisible();
    }

    /** The pages rail is redrawn only while it is open. `offsetParent` is null while it, or a parent, is hidden. */
    function refreshRailIfVisible() {
        const rail = document.querySelector('.dotdoc-thumbnail-rail');
        if (rail && rail.offsetParent !== null) {
            renderThumbnailGrid(rail, modeOpts());
        }
    }

    function goToPage(n) {
        currentPage = Math.max(1, Math.min(n, pageCount));
        if (!classIsPaged()) {
            setMode('continuous');
            // The page's own view picker follows (editor/tools.blade.php).
            canvasEl.dispatchEvent(new CustomEvent('dotdoc:view-mode', { bubbles: true, detail: mode }));
        }
        // No smooth scroll for a reader who asked for less motion (R2-12).
        const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        layer.children[currentPage - 1]?.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' });
        document.querySelectorAll('.dotdoc-thumbnail').forEach((box, i) => {
            box.classList.toggle('is-current', i === currentPage - 1);
        });
    }

    const classIsPaged = () => mode === 'continuous' || mode === 'single';

    function setMode(next) {
        mode = MODES.includes(next) ? next : 'continuous';
        applyMode(canvasEl, mode, modeOpts());
        // Now, not on the next edit: the document may have been hidden, or shown without pages, until this moment.
        if (classIsPaged()) {
            run();
        }
    }

    // What changes where the text breaks: the writer's own edits (`update`); somebody else's document, a style or
    // page setup change and a fresh save, which all arrive through setPageSetup() below; a font or a picture that
    // finishes loading after the first pass.
    const onImageLoad = (event) => {
        if (event.target instanceof HTMLImageElement) {
            schedule();
        }
    };
    editor.on('update', schedule);
    editor.view.dom.addEventListener('load', onImageLoad, true);
    editor.view.dom.addEventListener('compositionend', schedule);
    document.fonts?.addEventListener('loadingdone', schedule);
    const deskWatcher = new ResizeObserver(applyScale);
    deskWatcher.observe(host);

    applyGeometry();
    // A sheet to write on from the first paint, then the real pages.
    drawSheets(layer, stackSheets(geometry, [0]), bands);
    applyMode(canvasEl, mode, modeOpts());
    run();

    return {
        get mode() {
            return mode;
        },
        setMode,
        get zoom() {
            return zoom;
        },
        setZoom(next) {
            zoom = normaliseZoom(next);
            try {
                window.localStorage.setItem(ZOOM_KEY, String(zoom));
            } catch (_) {
                // Private browsing: the zoom lasts for this visit only.
            }
            applyScale();
        },
        get pageCount() {
            return pageCount;
        },
        get currentPage() {
            return currentPage;
        },
        goToPage,
        /** Called when the pages rail opens: that is Alpine state, with no edit to redraw it. */
        refreshThumbnails: refreshRailIfVisible,
        /** Called after every save, style change and document taken in from somebody else. */
        setPageSetup(pageSetup, headerSegments, footerSegments) {
            if (pageSetup) {
                geometry = resolveGeometry(pageSetup);
                applyGeometry();
            }
            bands = { header: headerSegments || bands.header, footer: footerSegments || bands.footer };
            schedule();
        },
        destroy() {
            clearTimeout(timer);
            cancelAnimationFrame(animationFrame);
            editor.off('update', schedule);
            editor.view.dom.removeEventListener('load', onImageLoad, true);
            editor.view.dom.removeEventListener('compositionend', schedule);
            document.fonts?.removeEventListener('loadingdone', schedule);
            deskWatcher.disconnect();
        },
    };
}
