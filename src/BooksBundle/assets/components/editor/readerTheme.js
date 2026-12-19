import { SETTING_DEFAULTS } from "@BooksBundle/components/books/BookConstants";
import { loadSettings } from "@BooksBundle/components/books/bookSettings";
import { buildBookThemeCss } from "@BooksBundle/utils/bookThemeCss";
import { theme } from "antd";
import React from "react";

/**
 * The style sheet the reader puts over each section (README §5.3), for the editor's previews (README §6.7): the
 * site's light or dark colours (the antd theme of this page) and the reader settings of this browser (font, size,
 * line spacing, justification, the "Force" options). The settings are read from localStorage as the reader stores
 * them, and again when the reader changes them in another tab.
 *
 * @returns {{css: string, background: string}} the style sheet, and the page colour to put behind it
 */
export function useReaderThemeCss() {
    const { token } = theme.useToken();
    const [settings, setSettings] = React.useState(loadSettings);

    React.useEffect(() => {
        const onStorage = event => {
            if (event.key === null || event.key in SETTING_DEFAULTS) {
                setSettings(loadSettings());
            }
        };
        window.addEventListener("storage", onStorage);
        return () => window.removeEventListener("storage", onStorage);
    }, []);

    const { colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary } = token;
    const css = React.useMemo(
        () => buildBookThemeCss(settings, { colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary }),
        [settings, colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary],
    );
    return { css, background: colorBgElevated };
}
