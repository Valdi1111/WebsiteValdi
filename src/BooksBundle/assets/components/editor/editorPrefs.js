import React from "react";

/**
 * The switches of the editor that the browser remembers (README §6.7): the preview's reader theme and sync, the spell
 * check... Each one is a localStorage key holding "true" or "false"; anything else (nothing stored, a value written by
 * hand) is the default.
 */
export const PREVIEW_READER_THEME = "books.editor.previewReaderTheme";
export const PREVIEW_SYNC = "books.editor.previewSync";
export const EDITOR_SPELLCHECK = "books.editor.spellcheck";

function readFlag(key, defaultValue) {
    try {
        const raw = localStorage.getItem(key);
        return raw === "true" ? true : raw === "false" ? false : defaultValue;
    } catch {
        // Storage refused (privacy settings): the default, not remembered
        return defaultValue;
    }
}

/**
 * A boolean the browser remembers, shared by every component that uses the same key in this tab (each one gets the
 * new value at once) and followed when another tab changes it (the "storage" event).
 *
 * @param {string} key the localStorage key
 * @param {boolean} defaultValue when nothing (valid) is stored
 * @returns {[boolean, (value: boolean) => void]}
 */
export function useStoredFlag(key, defaultValue) {
    const [value, setValue] = React.useState(() => readFlag(key, defaultValue));

    React.useEffect(() => {
        const onChange = event => {
            if (event.key === key) {
                setValue(readFlag(key, defaultValue));
            }
        };
        // "storage" comes from the other tabs, "books-editor-flag" from the other components of this tab
        window.addEventListener("storage", onChange);
        window.addEventListener("books-editor-flag", onChange);
        return () => {
            window.removeEventListener("storage", onChange);
            window.removeEventListener("books-editor-flag", onChange);
        };
    }, [key, defaultValue]);

    const store = React.useCallback(next => {
        try {
            localStorage.setItem(key, next ? "true" : "false");
        } catch {
            // Not remembered: it still applies until the page is left
        }
        setValue(next);
        const event = new Event("books-editor-flag");
        event.key = key;
        window.dispatchEvent(event);
    }, [key]);

    return [value, store];
}
