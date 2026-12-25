import { SETTING_CHOICES, SETTING_DEFAULTS } from "@BooksBundle/components/books/BookConstants";

/**
 * The reader settings as localStorage keeps them, read back with their types (README §5.3). BookLayout is the only
 * writer; the EPUB editor's previews read them too (README §6.7), through these functions rather than the keys.
 *
 * localStorage only holds strings (older versions also wrote booleans and numbers through String()), so every value is
 * parsed back to the type of its default. A missing or unparsable value gives the default.
 *
 * @param {string} key one of the keys of SETTING_DEFAULTS
 * @param {*} raw the stored value (null when there is none)
 * @returns {*} a value of the default's type
 */
export function parseSetting(key, raw) {
    const def = SETTING_DEFAULTS[key];
    if (raw === null || raw === undefined) {
        return def;
    }
    if (typeof def === 'boolean') {
        if (raw === true || raw === 'true') {
            return true;
        }
        return raw === false || raw === 'false' ? false : def;
    }
    if (typeof def === 'number') {
        const n = Number(raw);
        return raw === '' || !Number.isFinite(n) ? def : n;
    }
    const choices = SETTING_CHOICES[key];
    return choices && !Object.hasOwn(choices, raw) ? def : String(raw);
}

/**
 * Every reader setting, typed, from localStorage
 *
 * @returns {Object<string, *>}
 */
export function loadSettings() {
    const s = {};
    for (const key of Object.keys(SETTING_DEFAULTS)) {
        s[key] = parseSetting(key, localStorage.getItem(key));
    }
    return s;
}
