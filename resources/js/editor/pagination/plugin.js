/**
 * The ProseMirror plugin that holds pagination's DecorationSet, and the
 * TipTap extension that installs it. placeSpacers() (spacers.js)
 * dispatches the set as this plugin's meta.
 */
import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { DecorationSet } from '@tiptap/pm/view';

import { stepOverPageBreak } from './caret.js';

export const paginationPluginKey = new PluginKey('dotdoc-pagination');

/**
 * A TipTap Extension, added to `buildExtensions(opts)` in resources/js/
 * editor/mount/extensions.js - the SAME shape extensions/headingNumbered.js
 * already uses for its own widget-decoration plugin: a `Plugin` whose
 * `state.apply()` reads a dispatched meta and otherwise just maps the
 * existing DecorationSet through the transaction. Unlike a plugin added at
 * runtime via `editor.registerPlugin()`, this one is always present from
 * construction, has nothing to unregister, and needs no `view()` lifecycle
 * hook of its own - `pagination/index.js` decides when a pass runs, and the
 * pass dispatches the meta this plugin's `apply()` picks up.
 */
export const PaginationExtension = Extension.create({
    name: 'dotdocPagination',

    addProseMirrorPlugins() {
        return [
            new Plugin({
                key: paginationPluginKey,
                state: {
                    init: () => DecorationSet.empty,
                    apply(tr, value) {
                        const meta = tr.getMeta(paginationPluginKey);

                        return meta || value.map(tr.mapping, tr.doc);
                    },
                },
                props: {
                    decorations(state) {
                        return this.getState(state);
                    },
                    handleKeyDown: stepOverPageBreak,
                },
            }),
        ];
    },
});
