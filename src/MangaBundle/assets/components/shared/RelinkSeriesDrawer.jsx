import { formatCount } from "@CoreBundle/format-utils";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import RelinkDrawer from "@CoreBundle/components/libraries/RelinkDrawer";
import React from "react";

/** Of the series and of the parts */
export const NO_CANDIDATES = 'Nothing it could be linked to. A new file or folder shows here after a scan.';

/**
 * "Relink" of a series whose folder was renamed, or moved to another library
 *
 * @param {Object} props
 * @param {Object} props.series the missing Series
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(target: {library_id: number, id: number}) => void} props.onSaved
 */
export default function RelinkSeriesDrawer({ series, ...props }) {
    const api = useBackendApi();
    const load = () => api.getRelinkCandidates(series.id).then(({ data }) => data.candidates.map(candidate => ({
        id: candidate.id,
        title: candidate.title,
        note: `${candidate.library}: ${candidate.path}, ${formatCount(candidate.parts_count, 'part')}, ${candidate.matches.toLocaleString()} in common`,
    })));

    return <RelinkDrawer
        title={`Relink “${series.title}”`}
        path={series.path}
        note="The folder is gone from the disk. The chosen series gets the progress of every user and the corrections, then this one goes from the site."
        load={load}
        empty={NO_CANDIDATES}
        relink={target => api.relinkSeries(series.id, target)}
        {...props}
    />;
}
