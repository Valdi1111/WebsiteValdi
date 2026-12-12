import BookSettingsContext from "@BooksBundle/components/books/BookSettingsContext";
import { SETTING_DEFAULTS } from "@BooksBundle/components/books/BookConstants";
import { Layout } from "antd";
import React from "react";

/**
 * localStorage only holds strings (older versions also wrote booleans and numbers through String()), so every value is
 * parsed back to the type of its default. A missing or unparsable value gives the default.
 */
function parseSetting(key, raw) {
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
    return String(raw);
}

function loadSettings() {
    const s = {};
    for (const key of Object.keys(SETTING_DEFAULTS)) {
        s[key] = parseSetting(key, localStorage.getItem(key));
    }
    return s;
}

export default function BookLayout({ children }) {
    // Read synchronously so the first render already has typed values, on the first visit and on later ones alike
    const [settings, setSettings] = React.useState(loadSettings);

    // The only writer: the state and localStorage get the same value, which is the typed one
    const setSetting = React.useCallback((key, value) => {
        if (!(key in SETTING_DEFAULTS)) {
            return;
        }
        // Cleared number inputs send null: keep the previous value instead of storing garbage
        const parsed = parseSetting(key, value);
        if ((value === null || value === undefined) && typeof SETTING_DEFAULTS[key] !== 'string') {
            return;
        }
        localStorage.setItem(key, String(parsed));
        setSettings(current => ({ ...current, [key]: parsed }));
    }, []);

    return <BookSettingsContext value={{ settings, setSetting }}>
        <Layout style={{ height: '100vh' }}>
            {children}
        </Layout>
    </BookSettingsContext>;
}
