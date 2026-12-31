import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { SERIES_PER_PAGE } from "@MangaBundle/constants";
import { errorDetail } from "@CoreBundle/api-utils";
import React from "react";

/** The largest page the server accepts (SeriesListQuery) */
const MAX_LIMIT = 100;
const NOTHING = { series: [], series_count: 0, total_count: 0, missing_count: 0, translation_groups: [], metadata_values: {} };

/**
 * The series of the library, loaded page by page with the search, the filters and the sort of `params`. Other params
 * start over.
 *
 * A reload never starts while something is loading, so that its answer is used also when the reloads come faster than the
 * answers: however many are asked for meanwhile, one more follows.
 *
 * @param {{q: string, filter: string, group: string, sort: string, order: string}} params with the ones of readFilters().
 *        Empty values are not sent
 * @returns {{series: Object[], seriesCount: number, totalCount: number, missingCount: number, translationGroups: string[], metadataValues: Object, loading: boolean, loadingMore: boolean,
 *            hasMore: boolean, stalled: boolean, error: ?string, loadMore: () => void, reload: () => void}} `stalled`: the
 *          last page failed; reload() reads again every page loaded so far
 */
export default function useSeriesList(params) {
    const api = useBackendApi();
    const [data, setData] = React.useState(NOTHING);
    // What is being loaded: 'first', 'more' or 'again', null when nothing is
    const [busy, setBusy] = React.useState('first');
    const [failed, setFailed] = React.useState(null);

    const queryKey = JSON.stringify(Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '')));
    // Only the answer to the last request is used
    const sequence = React.useRef(0);
    // The same as `busy`, at once
    const loading = React.useRef(false);
    const reloadAgain = React.useRef(false);

    const shown = React.useRef([]);
    shown.current = data.series;

    const load = React.useCallback(async (kind, offset, count) => {
        const request = ++sequence.current;
        const isLast = () => request === sequence.current;
        loading.current = true;
        setBusy(kind);
        try {
            const pages = [];
            for (let start = offset; start < offset + count; start += MAX_LIMIT) {
                pages.push(api.getSeriesList({ ...JSON.parse(queryKey), offset: start, limit: Math.min(MAX_LIMIT, offset + count - start) }));
            }
            const answers = (await Promise.all(pages)).map(answer => answer.data);
            if (isLast()) {
                const before = offset > 0 ? shown.current : [];
                const series = [...before, ...answers.flatMap(answer => answer.series)];
                if (new Set(series.map(({ id }) => id)).size < series.length) {
                    // The order changed on the server meanwhile: one is there twice, and so another one is missing
                    load(kind, 0, offset + count);
                    return;
                }
                setData({ ...answers.at(-1), series });
                setFailed(null);
            }
        } catch (err) {
            if (isLast()) {
                setFailed({ kind, message: errorDetail(err) });
                if (kind === 'first') {
                    setData(NOTHING);
                }
            }
        } finally {
            if (isLast()) {
                loading.current = false;
                setBusy(null);
            }
        }
    }, [api, queryKey]);

    React.useEffect(() => {
        reloadAgain.current = false;
        load('first', 0, SERIES_PER_PAGE);
    }, [load]);

    const count = data.series.length;
    const reload = () => {
        if (loading.current) {
            reloadAgain.current = true;
        } else {
            load('again', 0, Math.max(count, SERIES_PER_PAGE));
        }
    };
    React.useEffect(() => {
        if (busy === null && reloadAgain.current) {
            reloadAgain.current = false;
            reload();
        }
    }, [busy]);

    return {
        series: data.series,
        seriesCount: data.series_count,
        totalCount: data.total_count,
        missingCount: data.missing_count,
        translationGroups: data.translation_groups,
        metadataValues: data.metadata_values,
        loading: busy === 'first',
        loadingMore: busy === 'more',
        hasMore: busy !== 'first' && count < data.series_count,
        stalled: failed?.kind === 'more',
        error: failed?.message ?? null,
        loadMore: () => busy === null && load('more', count, SERIES_PER_PAGE),
        reload,
    };
}
