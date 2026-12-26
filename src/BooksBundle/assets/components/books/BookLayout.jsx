import BookSettingsContext from "@BooksBundle/components/books/BookSettingsContext";
import { SETTING_DEFAULTS } from "@BooksBundle/components/books/BookConstants";
import { loadSettings, parseSetting } from "@BooksBundle/components/books/bookSettings";
import { Layout } from "antd";
import React from "react";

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
        <Layout className="viewport-height" style={{ position: 'relative', overflow: 'hidden' }}>
            {children}
        </Layout>
    </BookSettingsContext>;
}
