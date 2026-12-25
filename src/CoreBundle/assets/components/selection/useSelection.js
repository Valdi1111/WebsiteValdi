import { keepListed, keysBetween, NOTHING, selectedItems, withKeys, withoutKeys } from "@CoreBundle/components/selection/selection";
import React from "react";

const EMPTY = { keys: NOTHING, started: false };

/**
 * @template T
 * @typedef {Object} Selection
 * @property {Set<React.Key>} keys
 * @property {number} count
 * @property {T[]} items the selected items, each once, in the order of the list and as the list has them now
 * @property {boolean} selecting whether the page is in selection mode: start() was called, or something is selected
 * @property {boolean} started whether start() was called: the mode then stays on with nothing selected
 * @property {(key: React.Key, options?: {range?: boolean, shown?: React.Key[]}) => void} toggle selects or deselects an
 *           item; `range` (shift+click) selects everything from the last item used to this one, in the order of the
 *           list or of `shown` (a table sorted and filtered by the user, a page with folded parts)
 * @property {(key: ?React.Key) => void} setAnchor makes an item the start of the next range without selecting it
 * @property {(keys: React.Key[]) => void} add
 * @property {(keys: React.Key[]) => void} remove
 * @property {(keys: React.Key[]) => void} replace
 * @property {() => void} clear deselects everything, without leaving a mode begun with start()
 * @property {() => void} start
 * @property {() => void} stop deselects everything and leaves the mode
 * @property {(keys: React.Key[]) => void} finish takes out the items an action is done with, and leaves the mode when
 *           nothing else is selected: what failed stays selected
 */

/**
 * The selection of a list, kept by key.
 *
 * It is always a part of the list: an item that leaves the list (deleted, or no longer matching a search) leaves the
 * selection for good. An item that stays is still selected when the list is loaded again with new objects, sorted
 * otherwise, or made longer.
 *
 * Every function is stable, so it can go to memoized items.
 *
 * @template T
 * @param {T[]} items the whole list
 * @param {Object} [options]
 * @param {string} [options.itemKey] the property that identifies an item
 * @param {*} [options.scope] what the list belongs to (a folder, a shelf): a new one starts from an empty selection
 * @param {boolean} [options.ready] false while the list is empty only because it is loading: nothing is dropped then
 * @returns {Selection<T>}
 */
export default function useSelection(items, { itemKey = "id", scope = null, ready = true } = {}) {
    const [state, setState] = React.useState({ ...EMPTY, scope });
    const anchor = React.useRef(null);

    // Set right in the render, so that nothing is ever shown (or acted on) as selected after it left the list
    let current = state;
    if (state.scope !== scope) {
        current = { ...EMPTY, scope };
    } else if (ready && state.keys.size > 0) {
        const keys = keepListed(state.keys, items.map(item => item[itemKey]));
        current = keys === state.keys ? state : { ...state, keys };
    }
    if (current !== state) {
        setState(current);
    }

    // The callbacks must see the latest list
    const latest = React.useRef({ items, itemKey });
    latest.current = { items, itemKey };

    const actions = React.useMemo(() => {
        const change = update => setState(previous => {
            const keys = update(previous.keys);
            return keys === previous.keys ? previous : { ...previous, keys };
        });

        return {
            toggle: (key, { range = false, shown = null } = {}) => {
                const from = anchor.current;
                anchor.current = key;
                if (range && from !== null) {
                    const list = shown ?? latest.current.items.map(item => item[latest.current.itemKey]);
                    change(keys => withKeys(keys, keysBetween(list, from, key)));
                } else {
                    change(keys => keys.has(key) ? withoutKeys(keys, [key]) : withKeys(keys, [key]));
                }
            },
            setAnchor: key => { anchor.current = key; },
            add: added => change(keys => withKeys(keys, added)),
            remove: removed => change(keys => withoutKeys(keys, removed)),
            replace: next => change(() => new Set(next)),
            clear: () => change(() => NOTHING),
            start: () => setState(previous => ({ ...previous, started: true })),
            stop: () => {
                anchor.current = null;
                setState(previous => ({ ...previous, ...EMPTY }));
            },
            finish: done => setState(previous => {
                const keys = withoutKeys(previous.keys, done);
                return { ...previous, keys, started: previous.started && keys.size > 0 };
            }),
        };
    }, []);

    const selected = React.useMemo(
        () => selectedItems(items, current.keys, itemKey),
        [items, itemKey, current.keys],
    );

    return {
        keys: current.keys,
        count: current.keys.size,
        items: selected,
        started: current.started,
        selecting: current.started || current.keys.size > 0,
        ...actions,
    };
}
