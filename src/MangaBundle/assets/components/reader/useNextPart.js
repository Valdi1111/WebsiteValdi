import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { startOf } from "@MangaBundle/utils/place";
import { firstPages, isRecent } from "@MangaBundle/utils/preload";
import React from "react";

/** Into the cache of the browser, one image at a time. One that fails is asked again by the reader. */
async function loadImages(urls, isWanted) {
    for (const url of urls) {
        if (!isWanted()) {
            return;
        }
        await new Promise(resolve => {
            const image = new Image();
            image.onload = resolve;
            image.onerror = resolve;
            image.src = url;
        });
    }
}

/**
 * Asks for the next part before the user opens it, once, and loads its first images.
 *
 * @param {?number} id the next part
 * @param {boolean} wanted it is time to
 * @param {(part: Object, page: number) => string} urlOf the URL of an image, the same as in the reader
 * @returns {(partId: string) => ?Object} gives the answer (PartDetail) to open that part with, once. null without a
 *          recent one
 */
export default function useNextPart(id, wanted, urlOf) {
    const api = useBackendApi();
    // {id, askedAt, part: ?PartDetail}
    const asked = React.useRef(null);

    React.useEffect(() => {
        if (!wanted || id === null || asked.current?.id === id) {
            return;
        }
        const next = { id, askedAt: Date.now(), part: null };
        asked.current = next;
        const isWanted = () => asked.current === next;
        api.getPart(id).then(({ data: part }) => {
            next.part = part;
            return loadImages(firstPages(startOf(part).page, part.page_count).map(page => urlOf(part, page)), isWanted);
        }).catch(err => console.debug("The next part could not be loaded ahead:", err));
    }, [api, id, wanted, urlOf]);

    React.useEffect(() => () => {
        asked.current = null;
    }, []);

    return React.useCallback(partId => {
        const next = asked.current;
        if (next === null || String(next.id) !== partId) {
            return null;
        }
        asked.current = null;
        return isRecent(next.askedAt, Date.now()) ? next.part : null;
    }, []);
}
