/**
 * The entries of a table of contents in the TOC editor (README §6.12): a flat list in reading order, as the server
 * reads and writes it, each entry {key, title, path, fragment, depth, heading_index, heading_text}. depth is 1 at the
 * top level and at most one more than the entry before it; an entry with its children (the entries after it that are
 * deeper) is its block. The antd Tree gets the same entries as a tree.
 */

let nextKey = 0;

/**
 * An entry with a key of its own (keys are only for the page)
 */
export function newEntry(fields) {
    nextKey += 1;
    return { title: "", path: null, fragment: null, depth: 1, heading_index: null, heading_text: null, ...fields, key: `toc-entry-${nextKey}` };
}

/**
 * The index after the block of entries[index] (the entry and its children)
 */
export function blockEnd(entries, index) {
    let end = index + 1;
    while (end < entries.length && entries[end].depth > entries[index].depth) {
        end += 1;
    }
    return end;
}

/**
 * The entries as a tree for antd's Tree: {key, title, entry, children}
 */
export function toTree(entries) {
    const root = { children: [] };
    const stack = [root];
    for (const entry of entries) {
        stack.length = Math.min(stack.length, entry.depth);
        const node = { key: entry.key, entry, children: [] };
        stack[stack.length - 1].children.push(node);
        stack.push(node);
    }
    return root.children;
}

/**
 * The tree back to a flat list, each entry at the depth of its node
 */
export function fromTree(nodes, depth = 1, entries = []) {
    for (const node of nodes) {
        entries.push({ ...node.entry, depth });
        fromTree(node.children ?? [], depth + 1, entries);
    }
    return entries;
}

/**
 * The entry one level deeper, with its children: it becomes the last child of the entry before it. Null when it
 * cannot (the first entry, or already as deep as the entry before it allows).
 */
export function indent(entries, index) {
    if (index <= 0 || entries[index - 1].depth < entries[index].depth) {
        return null;
    }
    const end = blockEnd(entries, index);
    return entries.map((entry, position) => position >= index && position < end ? { ...entry, depth: entry.depth + 1 } : entry);
}

/**
 * The entry one level up, with its children. Null at the top level.
 */
export function outdent(entries, index) {
    if (entries[index].depth <= 1) {
        return null;
    }
    const end = blockEnd(entries, index);
    return entries.map((entry, position) => position >= index && position < end ? { ...entry, depth: entry.depth - 1 } : entry);
}

/**
 * The block of the entry swapped with the block of the sibling before it (-1) or after it (+1). Null when it has none.
 */
export function move(entries, index, direction) {
    const depth = entries[index].depth;
    const end = blockEnd(entries, index);
    if (direction < 0) {
        let previous = index - 1;
        while (previous >= 0 && entries[previous].depth > depth) {
            previous -= 1;
        }
        if (previous < 0 || entries[previous].depth !== depth) {
            return null;
        }
        return [...entries.slice(0, previous), ...entries.slice(index, end), ...entries.slice(previous, index), ...entries.slice(end)];
    }
    if (end >= entries.length || entries[end].depth !== depth) {
        return null;
    }
    const nextEnd = blockEnd(entries, end);
    return [...entries.slice(0, index), ...entries.slice(end, nextEnd), ...entries.slice(index, end), ...entries.slice(nextEnd)];
}

/**
 * The entries without the block of entries[index]
 */
export function removeBlock(entries, index) {
    return [...entries.slice(0, index), ...entries.slice(blockEnd(entries, index))];
}

/**
 * The tree after an antd Tree drop (the drop information of its onDrop), as in antd's example: on a node (inside it,
 * first child) or in the gap before or after it.
 */
export function dropInTree(tree, info) {
    const dragKey = info.dragNode.key;
    const dropKey = info.node.key;
    const dropPositions = info.node.pos.split("-");
    const dropPosition = info.dropPosition - Number(dropPositions[dropPositions.length - 1]);
    const clone = nodes => nodes.map(node => ({ ...node, children: clone(node.children ?? []) }));
    const data = clone(tree);
    const find = (nodes, key, callback) => {
        for (let index = 0; index < nodes.length; index += 1) {
            if (nodes[index].key === key) {
                callback(nodes[index], index, nodes);
                return true;
            }
            if (find(nodes[index].children ?? [], key, callback)) {
                return true;
            }
        }
        return false;
    };
    let dragged = null;
    find(data, dragKey, (node, index, nodes) => {
        nodes.splice(index, 1);
        dragged = node;
    });
    if (!dragged) {
        return tree;
    }
    // A drop inside the dragged block itself finds no target any more: nothing moves
    const placed = !info.dropToGap
        ? find(data, dropKey, node => {
            node.children = [dragged, ...(node.children ?? [])];
        })
        : find(data, dropKey, (node, index, nodes) => {
            nodes.splice(dropPosition === -1 ? index : index + 1, 0, dragged);
        });
    return placed ? data : tree;
}

/**
 * The entries a proposal of headings gives (POST …/toc/generate): the checked headings up to maxLevel, nested by their
 * level (a jump from h1 to h3 is one level deeper, as Sigil does), the new id for a heading without one.
 *
 * @param {Array<{path, index, level, title, id, new_id}>} headings
 * @param {Set<string>} checked the keys of the checked headings (headingKey())
 * @param {number} maxLevel
 */
export function entriesFromHeadings(headings, checked, maxLevel) {
    const entries = [];
    const levels = [];
    for (const heading of headings) {
        if (heading.level > maxLevel || !checked.has(headingKey(heading))) {
            continue;
        }
        while (levels.length > 0 && levels[levels.length - 1] >= heading.level) {
            levels.pop();
        }
        levels.push(heading.level);
        const isNew = heading.id === null;
        entries.push(newEntry({
            title: heading.title || "(untitled)",
            path: heading.path,
            fragment: heading.id ?? heading.new_id,
            depth: levels.length,
            heading_index: isNew ? heading.index : null,
            heading_text: isNew ? heading.title : null,
        }));
    }
    return entries;
}

export const headingKey = heading => `${heading.path}#${heading.index}`;

/**
 * The body of PUT …/toc
 */
export function payloadOf(etag, entries) {
    return {
        etag,
        entries: entries.map(entry => ({
            title: entry.title.trim(),
            path: entry.path ?? "",
            fragment: entry.fragment ?? null,
            depth: entry.depth,
            heading_index: entry.heading_index ?? null,
            heading_text: entry.heading_index === null || entry.heading_index === undefined ? null : entry.heading_text,
        })),
    };
}
