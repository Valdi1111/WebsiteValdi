import SeriesOverview from "@BooksBundle/components/library/series/SeriesOverview";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { LastKnownVolume } from "@MangaBundle/components/series/SeriesReleases";
import { isReadable, ownedOf } from "@MangaBundle/utils/parts";
import { seriesProgress } from "@MangaBundle/utils/progress";
import React from "react";

/**
 * Where the main button of a series leads: on with the part being read, or to the first one.
 *
 * @param {Object} series SeriesDetail
 * @returns {?{partId: number, label: string, note: ?string}} null when no part can be read
 */
function mainAction({ continue: next, last_read: lastRead, parts }) {
    if (next) {
        const { part_id: partId, label, page } = next;
        return { partId, label: lastRead ? 'Continue' : 'Start reading', note: page > 1 ? `${label}, page ${page}` : label };
    }
    const first = parts.find(isReadable);
    return first ? { partId: first.id, label: lastRead ? 'Read again' : 'Start reading', note: first.label } : null;
}

/**
 * The top of the page of a series.
 *
 * @param {Object} props
 * @param {Object} props.series SeriesDetail
 * @param {?() => void} props.onMatch null for who is not an admin
 */
export default function SeriesHeader({ series, onMatch }) {
    const { paths } = useLibrary();
    const action = mainAction(series);

    return <SeriesOverview
        title={series.title}
        coverUrl={series.cover_url}
        progress={`${seriesProgress(series)}${series.finished_count > 0 ? ' read' : ''}`}
        read={series.finished_count}
        total={series.parts_count}
        owned={ownedOf(series)}
        lastRead={series.last_read}
        releases={series.releases && <LastKnownVolume releases={series.releases}/>}
        originalUrl={series.original_url}
        translationGroup={series.translation_group}
        action={action && { to: paths.part(action.partId), label: action.label, note: action.note }}
        metadata={series.metadata}
        match={series.match}
        onMatch={onMatch}
    />;
}
