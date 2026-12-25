/**
 * The selected keys of a list, as Sets that are never changed in place: every function returns the same Set when nothing
 * changes, so React does not render again (useSelection)
 */

/** @type {Set<React.Key>} */
export const NOTHING = new Set();

/**
 * Without the keys that are no longer in the list
 *
 * @param {Set<React.Key>} selected
 * @param {React.Key[]} keys every key of the list
 * @returns {Set<React.Key>}
 */
export function keepListed(selected, keys) {
    if (selected.size === 0) {
        return selected;
    }
    const listed = new Set(keys);
    const kept = [...selected].filter(key => listed.has(key));
    return kept.length === selected.size ? selected : new Set(kept);
}

/**
 * @param {Set<React.Key>} selected
 * @param {React.Key[]} keys
 * @returns {Set<React.Key>}
 */
export function withKeys(selected, keys) {
    return keys.every(key => selected.has(key)) ? selected : new Set([...selected, ...keys]);
}

/**
 * @param {Set<React.Key>} selected
 * @param {React.Key[]} keys
 * @returns {Set<React.Key>}
 */
export function withoutKeys(selected, keys) {
    if (!keys.some(key => selected.has(key))) {
        return selected;
    }
    const removed = new Set(keys);
    return new Set([...selected].filter(key => !removed.has(key)));
}

/**
 * The selected items, each key once: a list loaded page by page can hold an item twice when its order changed on the
 * server between two pages, and an action must not run twice on it
 *
 * @template T
 * @param {T[]} items
 * @param {Set<React.Key>} selected
 * @param {string} itemKey
 * @returns {T[]}
 */
export function selectedItems(items, selected, itemKey) {
    const left = new Set(selected);
    // delete() says whether the key was still there
    return left.size === 0 ? [] : items.filter(item => left.delete(item[itemKey]));
}

/**
 * The keys from `from` to `to`, both included, in the order of the list; only `to` when `from` is not in the list
 *
 * @param {React.Key[]} keys the list, as it is shown
 * @param {?React.Key} from
 * @param {React.Key} to
 * @returns {React.Key[]}
 */
export function keysBetween(keys, from, to) {
    const start = keys.indexOf(from);
    const end = keys.indexOf(to);
    if (start === -1 || end === -1) {
        return [to];
    }
    return keys.slice(Math.min(start, end), Math.max(start, end) + 1);
}
