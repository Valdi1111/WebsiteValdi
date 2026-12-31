import { errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { Alert, Button } from "antd";
import React from "react";

/**
 * The rows of a card of the dashboard, loaded with a request of its own. The card calls load() itself, when it wants. The
 * answer to a request is dropped when a later one was sent.
 *
 * @param {() => Promise<{data: {rows: Object[]}}>} request the same one at every render
 * @param {string} what the plural name of the rows, for the error: "missing episodes"
 * @returns {{data: ?Object, setData: Function, loading: boolean, load: () => void, errorAlert: ?React.ReactNode}} `data`:
 *          the last answer, null until the first one; `errorAlert`: why the last request failed, with "Try again"
 */
export default function useCardData(request, what) {
    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [loading, setLoading] = React.useState(true);
    const sequence = React.useRef(0);
    const load = React.useCallback(() => {
        const id = ++sequence.current;
        const ifLatest = apply => value => id === sequence.current && apply(value);
        setLoading(true);
        request()
            .then(ifLatest(res => {
                setData(res.data);
                setError(null);
            }), ifLatest(err => setError(errorDetail(err))))
            .finally(ifLatest(() => setLoading(false)));
    }, [request]);

    const errorAlert = error === null ? null : (
        <Alert
            type="error"
            showIcon
            title={`The ${what} could not be loaded${data?.rows.length > 0 ? ": these are the previous ones" : ""}`}
            description={error}
            action={<Button size="small" onClick={load}>Try again</Button>}
        />
    );

    return { data, setData, loading, load, errorAlert };
}
