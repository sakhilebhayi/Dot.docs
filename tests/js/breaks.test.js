import assert from 'node:assert/strict';
import test from 'node:test';

import { Schema } from '@tiptap/pm/model';
import { EditorState, NodeSelection, TextSelection } from '@tiptap/pm/state';

import { breakBeside, caretAfterBreak } from '../../resources/js/editor/extensions/breaks.js';

const schema = new Schema({
    nodes: {
        doc: { content: 'block+' },
        paragraph: { group: 'block', content: 'text*' },
        pageBreak: { group: 'block', atom: true },
        text: {},
    },
});
const p = (text) => schema.node('paragraph', null, text ? [schema.text(text)] : []);
const pageBreak = () => schema.node('pageBreak');
const state = (...content) => EditorState.create({ schema, doc: schema.node('doc', null, content) });
const at = (editorState, pos) => editorState.apply(editorState.tr.setSelection(TextSelection.create(editorState.doc, pos)));

test('after a page break goes in, typing continues on the new page instead of replacing the break', () => {
    const before = state(p('one'), pageBreak(), p('two'));
    const tr = caretAfterBreak(before.tr.setSelection(NodeSelection.create(before.doc, 5)), 'pageBreak');
    tr.insertText('X');
    assert.equal(tr.doc.childCount, 3);
    assert.equal(tr.doc.lastChild.textContent, 'Xtwo');
});

test('a break at the very end gets a paragraph to go on in', () => {
    const before = state(p('one'), pageBreak());
    const tr = caretAfterBreak(before.tr.setSelection(NodeSelection.create(before.doc, 5)), 'pageBreak');
    assert.equal(tr.doc.lastChild.type.name, 'paragraph');
    assert.equal(tr.selection.$from.parent, tr.doc.lastChild);
});

test('only the caret at the very edge of its page finds the break beside it', () => {
    const doc = state(p('one'), pageBreak(), p('two'));
    assert.deepEqual(breakBeside(at(doc, 7), -1, 'pageBreak'), { from: 5, to: 6 });
    assert.equal(breakBeside(at(doc, 8), -1, 'pageBreak'), null);
    assert.deepEqual(breakBeside(at(doc, 4), 1, 'pageBreak'), { from: 5, to: 6 });
    assert.equal(breakBeside(at(doc, 3), 1, 'pageBreak'), null);
    assert.equal(breakBeside(at(doc, 7), -1, 'sectionBreak'), null);
});
