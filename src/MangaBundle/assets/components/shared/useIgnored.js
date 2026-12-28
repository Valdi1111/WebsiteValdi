import { errorDetail } from "@CoreBundle/api-utils";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/**
 * What the rules of the .mangaignore files hide: the series of the library, or what is inside a series
 *
 * @param {boolean} enabled the list is for the admins only
 * @param {?number} [seriesId]
 * @returns {{items: ?{path: string, name: string, rule: ?string, file: string}[], error: ?string, reload: () => Promise<void>}}
 */
export default function useIgnored(enabled, seriesId = null) {
    const api = useBackendApi();
    const [items, setItems] = React.useState(null);
    const [error, setError] = React.useState(null);

    const reload = React.useCallback(() => api.getIgnored(seriesId).then(({ data }) => {
        setItems(data.items);
        setError(null);
    }, err => setError(errorDetail(err))), [api, seriesId]);

    React.useEffect(() => {
        if (enabled) {
            reload();
        }
    }, [enabled, reload]);

    return { items, error, reload };
}
