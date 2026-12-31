/** The metadata of a series that an admin can write */
const FIELDS = ['description', 'authors', 'artists', 'genres', 'status', 'year'];
/** The fields with a lock in the form of a series; the cover has its own, see CoverPicker */
export const LOCKABLE = ['title', ...FIELDS];

const EMPTY = { description: null, authors: [], artists: [], genres: [], status: null, year: null, locked: [] };

/**
 * The id in the address of a series on MangaBaka: https://mangabaka.org/1995 or https://mangabaka.org/manga/1995/Frieren
 *
 * @param {string} text
 * @returns {?number} null for any other text, also for the addresses that have a code instead of the id
 */
export function mangaBakaId(text) {
    const match = /mangabaka\.(?:org|dev)\/(?:[a-z]+\/)?(\d+)(?:[/?#]|$)/i.exec(text.trim());
    return match ? Number(match[1]) : null;
}

/**
 * What to show for the address of a web page: its site.
 *
 * @param {string} url
 * @returns {string} the whole address when the browser cannot read it, which is stricter than the server
 */
export const siteOf = url => URL.parse(url)?.hostname.replace(/^www\./, '') ?? url;

/**
 * A type, a status or a content rating of MangaBaka: "manhwa" as "Manhwa"
 *
 * @param {string} name
 * @returns {string}
 */
export const readable = name => name.charAt(0).toUpperCase() + name.slice(1);

/**
 * Whether there is something to show: the metadata can also hold locks only.
 *
 * @param {?Object} metadata the ones of a series, as the server answers them
 * @returns {boolean}
 */
export function hasMetadata(metadata) {
    if (metadata === null) {
        return false;
    }
    const { description, status, year, rating, authors, artists, genres } = metadata;
    return Boolean(description || status || year || rating) || authors.length + artists.length + genres.length > 0;
}

/**
 * @param {string[]} locked
 * @param {string[]} fields
 * @param {boolean} lock false unlocks them
 * @returns {string[]}
 */
export function withLock(locked, fields, lock) {
    const others = locked.filter(field => !fields.includes(field));
    return lock ? [...others, ...fields] : others;
}

/** An empty field of a form is a null on the server */
const plain = value => (value === '' || value === undefined ? null : value);

/** Whether two values of a form are the same: a text, a number or a list */
const isSame = (one, other) => JSON.stringify(plain(one)) === JSON.stringify(plain(other));

/**
 * The fields the user changed in a form
 *
 * @param {Object} opened the values the form started with
 * @param {Object} values the ones in it now
 * @param {string[]} fields the ones to look at
 * @returns {string[]}
 */
export const editedFields = (opened, values, fields) => fields.filter(field => !isSame(opened[field], values[field]));

/**
 * The fields the user changed, or whose lock the user changed
 *
 * @param {Object} opened as in editedFields(), with `locked`
 * @param {Object} values the same
 * @param {string[]} fields
 * @returns {string[]}
 */
export const touchedFields = (opened, values, fields) => fields.filter(field => !isSame(opened[field], values[field])
    || opened.locked.includes(field) !== values.locked.includes(field));

/**
 * The fields to save. The server can have newer data than the form started with (a refresh of the metadata): only what
 * the user changed replaces them.
 *
 * @param {Object} opened as in editedFields()
 * @param {Object} values the same
 * @param {Object} fresh what the server has now
 * @param {string[]} fields
 * @returns {Object}
 */
export function mergeFields(opened, values, fresh, fields) {
    const edited = editedFields(opened, values, fields);
    return Object.fromEntries(fields.map(field => [field, plain((edited.includes(field) ? values : fresh)[field])]));
}

/**
 * The locks to save, in the same way. The lock of what is not in the form, such as the cover, is the one of the server.
 *
 * @param {Object} opened as in touchedFields()
 * @param {Object} values the same
 * @param {string[]} fresh the locks the server has now
 * @param {string[]} fields
 * @returns {string[]}
 */
export function mergeLocks(opened, values, fresh, fields) {
    const touched = touchedFields(opened, values, fields);
    return [...fresh.filter(field => !touched.includes(field)), ...touched.filter(field => values.locked.includes(field))];
}

/**
 * Whether there is something to save, in the fields or in their locks
 *
 * @param {Object} saved the values on the server, with `locked`
 * @param {Object} values the ones to save, with `locked`
 * @returns {boolean}
 */
export function isChanged({ locked: savedLocks, ...saved }, { locked, ...values }) {
    return Object.keys(values).some(name => !isSame(values[name], saved[name]))
        || locked.length !== savedLocks.length || locked.some(field => !savedLocks.includes(field));
}

/**
 * The metadata of a series and their locks, for the form that edits them
 *
 * @param {?Object} metadata as in hasMetadata()
 * @returns {Object}
 */
export function metadataValues(metadata) {
    const values = metadata ?? EMPTY;
    return {
        ...Object.fromEntries(FIELDS.map(field => [field, values[field]])),
        locked: values.locked.filter(field => LOCKABLE.includes(field)),
    };
}

/**
 * The metadata of a series to save after its form
 *
 * @param {Object} opened as in touchedFields()
 * @param {Object} values the same
 * @param {?Object} fresh the metadata the server has now
 * @returns {?Object} null when nothing changed
 */
export function changedMetadata(opened, values, fresh) {
    const saved = fresh ?? EMPTY;
    const metadata = {
        ...mergeFields(opened, values, saved, FIELDS),
        locked: mergeLocks(opened, values, saved.locked, LOCKABLE),
    };
    return isChanged(saved, metadata) ? metadata : null;
}
