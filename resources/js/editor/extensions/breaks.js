/**
 * What a page break and a section break share. In the page view a break is not
 * a mark to click on: it is the page ending where it does. So the caret goes
 * to the new page when one is put in, and Backspace at the top of that page
 * (or Delete at the end of the one before) takes it out again, as in Word.
 */
import { NodeSelection, Selection, TextSelection } from '@tiptap/pm/state';

/** The break right before (dir -1) or after (dir 1) the caret, when the caret is at that edge of its block. */
export function breakBeside(state, dir, typeName) {
    const { $from, empty } = state.selection;
    if (!empty || $from.depth === 0 || !$from.parent.isTextblock) {
        return null;
    }
    const atEdge = dir < 0 ? $from.parentOffset === 0 : $from.parentOffset === $from.parent.content.size;
    if (!atEdge) {
        return null;
    }
    const pos = dir < 0 ? $from.before() : $from.after();
    const $pos = state.doc.resolve(pos);
    const node = dir < 0 ? $pos.nodeBefore : $pos.nodeAfter;
    if (node?.type.name !== typeName) {
        return null;
    }

    return dir < 0 ? { from: pos - node.nodeSize, to: pos } : { from: pos, to: pos + node.nodeSize };
}

/** With the break just inserted still selected, typing would replace it: move on to the text after it. */
export function caretAfterBreak(tr, typeName) {
    const { selection } = tr;
    if (!(selection instanceof NodeSelection) || selection.node.type.name !== typeName) {
        return tr;
    }
    const after = selection.to;
    if (!tr.doc.resolve(after).nodeAfter) {
        tr.insert(after, tr.doc.type.schema.nodes.paragraph.create());
    }
    const next = tr.doc.nodeAt(after);
    tr.setSelection(next?.isTextblock
        ? TextSelection.create(tr.doc, after + 1)
        : Selection.near(tr.doc.resolve(after), 1));

    return tr;
}

export function insertBreak(content) {
    return ({ chain }) => chain()
        .insertContent(content)
        .command(({ tr, dispatch }) => {
            if (dispatch) {
                caretAfterBreak(tr, content.type).scrollIntoView();
            }

            return true;
        })
        .run();
}

export function breakShortcuts(editor, typeName) {
    const remove = (dir) => () => {
        const found = editor.isEditable ? breakBeside(editor.state, dir, typeName) : null;

        return found !== null && editor.commands.deleteRange(found);
    };

    return { Backspace: remove(-1), Delete: remove(1) };
}
