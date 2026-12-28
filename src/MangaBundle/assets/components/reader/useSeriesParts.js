import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/**
 * The parts of a series, loaded the first time they are wanted.
 *
 * @param {?number} seriesId
 * @param {boolean} wanted
 * @returns {{parts: ?Object[], loading: boolean, load: () => void}} `parts` (Part[]) is null while they are not loaded.
 *          load() asks again after an error, and does nothing when they are there or on their way
 */
export default function useSeriesParts(seriesId, wanted) {
    const api = useBackendApi();
    // The series that was asked for, null after an error
    const asked = React.useRef(null);
    const [answer, setAnswer] = React.useState(null);
    const [failed, setFailed] = React.useState(false);

    const load = React.useCallback(() => {
        if (seriesId === null || asked.current === seriesId) {
            return;
        }
        asked.current = seriesId;
        setFailed(false);
        api.getSeries(seriesId).then(
            ({ data }) => setAnswer({ seriesId, parts: data.parts }),
            err => {
                console.error("Could not load the parts of the series:", err);
                asked.current = null;
                setFailed(true);
            },
        );
    }, [api, seriesId]);

    React.useEffect(() => {
        if (wanted) {
            load();
        }
    }, [wanted, load]);

    const parts = answer?.seriesId === seriesId ? answer.parts : null;
    return { parts, loading: parts === null && !failed, load };
}
