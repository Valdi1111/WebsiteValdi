/**
 * The tags of the files of a file manager. An entry has the ids of its tags, and the names and the colors are in the list
 * of all the tags, which the server sorts by name.
 *
 * @typedef {Object} FileTag
 * @property {number} id
 * @property {string} name
 * @property {string} color a preset color of antd
 * @property {number} count how many files and folders have it
 */

/** The colors a tag can have (FileTagColor), from red to purple */
export const TAG_COLORS = ["red", "volcano", "orange", "gold", "lime", "green", "cyan", "blue", "geekblue", "purple", "magenta"];

/** The longest name of a tag (FileTag) */
export const MAX_TAG_LENGTH = 50;

/**
 * @param {FileTag[]} all
 * @param {number[]} [ids] of an entry
 * @returns {FileTag[]} by name, without the ones that are not in the list
 */
export function tagsOf(all, ids = []) {
    return ids.length === 0 ? [] : all.filter(tag => ids.includes(tag.id));
}

/**
 * Whether an entry has a tag that is not in the list: somebody else has made it after the list was loaded
 *
 * @param {FileTag[]} all
 * @param {{tags?: number[]}[]} entries
 * @returns {boolean}
 */
export function hasUnknownTags(all, entries) {
    const known = new Set(all.map(({ id }) => id));
    return entries.some(({ tags = [] }) => tags.some(id => !known.has(id)));
}

/**
 * The entries with the tags they have now
 *
 * @template {{key: string, tags?: number[]}} T
 * @param {T[]} entries
 * @param {{key: string, tags: number[]}[]} changed as the server answers to a change
 * @returns {T[]} the same array when none of them changed
 */
export function withChangedTags(entries, changed) {
    const tags = new Map(changed.map(entry => [entry.key, entry.tags]));
    return entries.some(({ key }) => tags.has(key))
        ? entries.map(entry => (tags.has(entry.key) ? { ...entry, tags: tags.get(entry.key) } : entry))
        : entries;
}

/**
 * What to ask the server when the names in the field of an entry change
 *
 * @param {FileTag[]} own the tags of the entry
 * @param {string[]} names the ones it should have
 * @returns {{add: string[], remove: number[]}}
 */
export function tagsChange(own, names) {
    return {
        add: names.filter(name => !own.some(tag => tag.name === name)),
        remove: own.filter(tag => !names.includes(tag.name)).map(({ id }) => id),
    };
}

/**
 * The tags that at least one of the entries has, by name
 *
 * @param {FileTag[]} all
 * @param {{tags?: number[]}[]} entries
 * @returns {(FileTag & {on: number})[]} `on`: how many of the entries have it
 */
export function tagsInUse(all, entries) {
    return all
        .map(tag => ({ ...tag, on: entries.filter(({ tags = [] }) => tags.includes(tag.id)).length }))
        .filter(({ on }) => on > 0);
}
