/**
 * Up and down across a page break inside a paragraph.
 *
 * The spacer there is an uneditable box in the middle of the paragraph's own
 * lines, and a browser asked for "the line below" gives up on it and jumps to
 * the end of the document. So that one step is taken here: from the last line
 * of a page to the first line of the next, and back, as near as possible to
 * the column the caret was in. Every other step is the browser's own.
 */
import { TextSelection } from '@tiptap/pm/state';

const LINE_SPACERS = '.page-spacer-line, .page-spacer-code';

/** Two boxes on one visual line overlap by more than half of the smaller. */
export function onOneLine(a, b) {
    const overlap = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);

    return overlap > Math.min(a.bottom - a.top, b.bottom - b.top) / 2;
}

/**
 * The position on the line that starts (step 1) or ends (step -1) at `from`
 * closest to `left`. Walked, not looked up on screen: the line may be scrolled
 * out of view, where posAtCoords() sees nothing.
 */
export function nearestOnLine(coordsAt, from, step, limit, left) {
    const line = coordsAt(from);
    let best = from;
    let distance = Math.abs(line.left - left);

    for (let pos = from + step; step > 0 ? pos <= limit : pos >= limit; pos += step) {
        const here = coordsAt(pos);
        if (!onOneLine(line, here)) {
            break;
        }
        if (Math.abs(here.left - left) < distance) {
            best = pos;
            distance = Math.abs(here.left - left);
        }
    }

    return best;
}

/**
 * @param {import('@tiptap/pm/view').EditorView} view
 * @param {KeyboardEvent} event
 * @returns {boolean} whether the step was taken here
 */
export function stepOverPageBreak(view, event) {
    const down = event.key === 'ArrowDown';
    if ((!down && event.key !== 'ArrowUp') || event.altKey || event.ctrlKey || event.metaKey) {
        return false;
    }

    const { selection, doc } = view.state;
    // Without Shift a selection first collapses to the end the arrow points at.
    const head = event.shiftKey || selection.empty ? selection.head : down ? selection.to : selection.from;
    const $head = doc.resolve(head);
    if (!(selection instanceof TextSelection) || !$head.parent.isTextblock) {
        return false;
    }

    const block = view.nodeDOM($head.before());
    const spacers = block instanceof HTMLElement ? block.querySelectorAll(LINE_SPACERS) : [];
    const coords = (pos) => view.coordsAtPos(pos, 1);

    for (const spacer of spacers) {
        // The spacer is a widget drawn before the text at `start`, the first position on the new page.
        const start = view.posAtDOM(spacer.parentNode, Array.prototype.indexOf.call(spacer.parentNode.childNodes, spacer) + 1);
        const edge = down ? start - 1 : start;
        const crosses = (down ? head < start : head >= start) && onOneLine(coords(head), coords(edge));
        if (!crosses) {
            continue;
        }

        const target = nearestOnLine(
            coords, down ? start : start - 1, down ? 1 : -1, down ? $head.end() : $head.start(), coords(head).left,
        );
        const next = TextSelection.create(doc, event.shiftKey ? selection.anchor : target, target);
        view.dispatch(view.state.tr.setSelection(next).scrollIntoView());

        return true;
    }

    return false;
}
