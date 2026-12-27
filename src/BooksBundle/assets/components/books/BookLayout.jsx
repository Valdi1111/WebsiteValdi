import BookSettingsContext from "@BooksBundle/components/books/BookSettingsContext";
import { SETTING_DEFAULTS } from "@BooksBundle/components/books/BookConstants";
import { loadSettings, parseSetting } from "@BooksBundle/components/books/bookSettings";
import { Layout } from "antd";
import React from "react";
import { useParams } from "react-router";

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

    // The other pages have no button to leave the full screen (BookFullscreen)
    React.useEffect(() => () => {
        if (document.fullscreenElement) {
            document.exitFullscreen().catch(e => console.debug("Could not leave the full screen:", e));
        }
    }, []);

    // Another book, the next volume, starts a reader of its own, on the same screen and with the same settings
    const { bookId } = useParams();

    return <BookSettingsContext value={{ settings, setSetting }}>
        <Layout key={bookId} className="viewport-height" style={{ position: 'relative', overflow: 'hidden' }}>
            {children}
        </Layout>
    </BookSettingsContext>;
}
