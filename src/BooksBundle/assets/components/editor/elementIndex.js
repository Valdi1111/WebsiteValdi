import { ensureSyntaxTree, syntaxTree } from "@codemirror/language";

/**
 * The link between a place in the code editor and an element of the preview (README §6.7, "Sync"): the position of
 * its start tag in document order. The n-th start tag of the text (OpenTag and SelfClosingTag nodes of the syntax
 * tree; comments, processing instructions, CDATA sections and the content of <style> and <script> hold none) is the
 * n-th element of the parsed page, document.getElementsByTagName("*")[n].
 *
 * A path of child indexes, as Sigil uses, would not do: the HTML grammar of the editor reads <a id="x"/> and <div/>
 * as start tags that stay open (HTML ignores the slash of an element that is not void), so the elements after them
 * end up inside them in the syntax tree, while the XML parser of the preview closes them at once. Document order is
 * the same for both.
 *
 * Each answer also gives the tag name, so that the preview can check it found the same element: a CDATA section in
 * XHTML (read as text by the HTML grammar, tags included) would shift the count after it.
 */

const START_TAGS = new Set(["OpenTag", "SelfClosingTag"]);

/** How long the parser may run to reach a position (ms): beyond that, the place is not synced */
const PARSE_TIMEOUT = 100;

function tagNameOf(state, node) {
    const name = node.getChild("TagName");
    return name ? state.sliceDoc(name.from, name.to) : null;
}

/** The syntax tree parsed at least up to upto, or null when the parser could not get there in time */
function treeUpTo(state, upto) {
    const tree = ensureSyntaxTree(state, upto, PARSE_TIMEOUT) ?? syntaxTree(state);
    return tree.length >= upto ? tree : null;
}

/**
 * The element at a position of the text: the last start tag that begins at or before it (the element the cursor is
 * in, or the one just before it).
 *
 * @param {import("@codemirror/state").EditorState} state
 * @param {number} pos
 * @returns {?{index: number, name: string}} null before the first start tag, or when the text is not parsed that far
 */
export function elementAt(state, pos) {
    const tree = treeUpTo(state, pos);
    if (!tree) {
        return null;
    }
    let index = -1;
    let name = null;
    tree.iterate({
        from: 0,
        to: pos,
        enter: node => {
            if (node.from > pos) {
                return false;
            }
            if (START_TAGS.has(node.name)) {
                index++;
                name = tagNameOf(state, node.node);
                // Nothing inside a tag is a tag
                return false;
            }
            return undefined;
        },
    });
    return index >= 0 && name ? { index, name } : null;
}

/**
 * Where the start tag of the n-th element begins, when it has the name expected.
 *
 * @param {import("@codemirror/state").EditorState} state
 * @param {number} index the element's position in document order, from 0
 * @param {?string} name the element's name as the preview has it (nodeName), null to skip the check
 * @returns {?number} the position of its "<", null when the text has no such element
 */
export function startTagPosition(state, index, name) {
    const tree = treeUpTo(state, state.doc.length);
    if (!tree || index < 0) {
        return null;
    }
    let count = -1;
    let found = null;
    tree.iterate({
        enter: node => {
            if (found !== null) {
                return false;
            }
            if (START_TAGS.has(node.name)) {
                count++;
                if (count === index) {
                    // In any letter case: a page served as HTML has its names in upper case
                    found = name === null || tagNameOf(state, node.node)?.toLowerCase() === name.toLowerCase() ? node.from : -1;
                }
                return false;
            }
            return undefined;
        },
    });
    return found !== null && found >= 0 ? found : null;
}
