import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { SeriesLinks } from "@MangaBundle/components/library/ReleaseCheckBanner";
import { isActive } from "@MangaBundle/components/library/useOperation";
import OperationBanner from "@MangaBundle/components/shared/OperationBanner";
import React from "react";

/**
 * The refresh of the metadata, with the series that have no match at its end
 *
 * @param {Object} refresh MetadataRefresh
 * @param {() => void} onDismiss
 */
export default function MetadataRefreshBanner({ refresh, onDismiss }) {
    const { libraryId } = useLibrary();

    return <OperationBanner operation={refresh} label="Metadata" running="Reading MangaBaka and the files..." noun="Done" onDismiss={onDismiss}>
        {!isActive(refresh) && <SeriesLinks
            label="Not matched with a series of MangaBaka (open one to match it)"
            series={refresh.unmatched.map(series => ({ ...series, library_id: libraryId }))}
        />}
    </OperationBanner>;
}
