import { isWithin } from "@CoreBundle/components/file-manager/address";

/** The shortest text the server searches (FileSearcher), without its spaces */
export const MIN_SEARCH_LENGTH = 2;

/**
 * @param {string} text
 * @returns {boolean} whether it is long enough to search
 */
export function isSearchable(text) {
    return [...text.replace(/\s/g, "")].length >= MIN_SEARCH_LENGTH;
}

/**
 * A name without accents, to mark in it the words the server found (it ignores accents and case). One character for
 * each of the name, or the marks would be out of place: give it the name in its composed form (NFC)
 *
 * @param {string} name
 * @returns {string}
 */
export function withoutAccents(name) {
    return Array.from(name, character => {
        const plain = character.normalize("NFD").replace(/[\u0300-\u036f]/g, "").normalize("NFC");
        return plain.length === character.length ? plain : character;
    }).join("");
}

/**
 * The results after an entry was deleted, renamed or moved, so that the disk does not have to be searched again. An
 * entry that is renamed stays, also when its new name no longer matches: the user is working on it
 *
 * @template {{id: string, key: string}} T
 * @param {T[]} entries
 * @param {string} id the entry's, before the change; the one of a folder ends with "/"
 * @param {?T} [changed] the entry as it is now, null when it was deleted
 * @returns {T[]} the same array when nothing in it changed
 */
export function resultsAfterChange(entries, id, changed = null) {
    if (!entries.some(entry => isWithin(entry.id, id))) {
        return entries;
    }
    return entries.flatMap(entry => {
        if (!isWithin(entry.id, id)) {
            return [entry];
        }
        if (!changed) {
            return [];
        }
        // The entry itself, or one inside the folder
        return [entry.id === id ? changed : {
            ...entry,
            id: changed.id + entry.id.slice(id.length),
            key: changed.id + entry.key.slice(id.length),
        }];
    });
}
