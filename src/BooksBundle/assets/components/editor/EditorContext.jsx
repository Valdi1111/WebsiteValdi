import React from "react";

/**
 * What the editor page (pages/BookEdit.jsx) gives the tools built on it (README §6.8): the problems panel, find and
 * replace, the file operations, the metadata... Each tool is a component of its own that reads this context instead
 * of taking a dozen props.
 *
 * - bookId, state (the session's state, as GET /editor answers it), filesByPath (Map path => file of the state);
 * - activePath: the path of the tab shown (null when none);
 * - getView(path): the CodeMirror view (EditorView) of an open text file, null when its tab is not open or still
 *   loading: its cursor (view.state.selection.main.head) and text, for the tools that work at the cursor;
 * - flushAll(): writes every pending tab into the working copy (rejects when one cannot be written);
 * - runChange(request): for a change made on the server over several files (Mend, Replace all, a rename...):
 *   flushAll(), then request() (a promise of the HTTP answer {result, changed: [{path, etag}], state}, with
 *   renamed: [{from, to}] and deleted: [path] after a file operation), then the open tabs of renamed files follow
 *   them, those of deleted files close, those of the changed files reload, the state and the preview are
 *   refreshed; resolves to the answer's data;
 * - refreshState(): asks the state again (debounced);
 * - openAt(path, {line, column}): opens the file in a tab and puts the cursor there (line and column from 1, the
 *   column in characters of the line as the editor shows it, not bytes);
 * - openPanel(key) / closePanel(): the panel under the tabs (one at a time: "problems", "search"...), see the
 *   panels of BookEdit.
 */
const EditorContext = React.createContext(null);

/**
 * @returns {{
 *   bookId: string,
 *   state: object,
 *   filesByPath: Map<string, object>,
 *   activePath: ?string,
 *   getView: (path: string) => ?import("@codemirror/view").EditorView,
 *   flushAll: () => Promise<void>,
 *   runChange: (request: () => Promise<{data: {result: any, changed: Array<{path: string, etag: string}>, state: object}}>) => Promise<object>,
 *   refreshState: () => void,
 *   openAt: (path: string, position?: {line?: number, column?: number}) => void,
 *   openPanel: (key: string) => void,
 *   closePanel: () => void,
 * }}
 */
export function useEditor() {
    const editor = React.useContext(EditorContext);
    if (!editor) {
        throw new Error("useEditor() is only for the components of the editor page.");
    }
    return editor;
}

export default EditorContext;
