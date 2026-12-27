import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { App } from "antd";
import React from "react";

/** Milliseconds the reader stays at a place before it is saved */
const SAVE_DELAY = 800;

/**
 * Saves the place of the reader: a moment after each change, and at once when the part or the page is left.
 *
 * @param {?number} partId null while no part is open
 * @param {?{page: number, offset: number, finished: boolean}} progress
 */
export default function useSavedProgress(partId, progress) {
    const api = useBackendApi();
    const { message } = App.useApp();
    const pending = React.useRef(null);

    const save = React.useCallback(() => {
        if (pending.current === null) {
            return;
        }
        const { id, progress: place } = pending.current;
        pending.current = null;
        api.saveProgress(id, place).catch(() => message.warning({
            key: 'manga-progress',
            content: 'Your place could not be saved',
        }));
    }, [api, message]);

    // Before the next effect: the last place of a part is saved before the first one of another
    React.useEffect(() => save, [partId, save]);

    const { page, offset, finished } = progress ?? {};
    React.useEffect(() => {
        if (partId === null) {
            return undefined;
        }
        pending.current = { id: partId, progress: { page, offset, finished } };
        const timer = setTimeout(save, SAVE_DELAY);
        return () => clearTimeout(timer);
    }, [partId, page, offset, finished, save]);

    React.useEffect(() => {
        window.addEventListener('pagehide', save);
        return () => window.removeEventListener('pagehide', save);
    }, [save]);
}
