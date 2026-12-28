import DashboardCard from "@BooksBundle/components/library/item/DashboardCard";
import { CardSizeSlider, useCardSize } from "@BooksBundle/components/library/list/useCardSize";
import DashboardPage from "@CoreBundle/components/dashboard/DashboardPage";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { libraryPaths } from "@MangaBundle/utils/paths";
import React from "react";

/** "50 new chapters", or "Volume 3" for one alone */
function additionOf({ parts_count: count, volumes_count: volumes, label }) {
    if (count === 1) {
        return label;
    }
    return `${count} new ${volumes === 0 ? 'chapters' : volumes === count ? 'volumes' : 'parts'}`;
}

function continueCard(item) {
    const paths = libraryPaths(item.library_id);
    return <DashboardCard
        key={item.series_id}
        coverTo={paths.part(item.part_id)}
        titleTo={paths.series(item.series_id)}
        opensReader
        coverUrl={item.cover_url}
        title={item.title}
        subtitle={`${item.label}, page ${item.page} of ${item.page_count}`}
        fraction={(item.page - 1) / Math.max(item.page_count, 1)}
    />;
}

function addedCard(item) {
    const to = libraryPaths(item.library_id).series(item.series_id);
    return <DashboardCard
        key={item.series_id}
        coverTo={to}
        titleTo={to}
        coverUrl={item.cover_url}
        title={item.title}
        subtitle={additionOf(item)}
    />;
}

/**
 * The home page (`/`): the series the user is reading, then the ones that got new parts, for each library.
 */
export default function Home() {
    const api = useBackendApi();
    const [size] = useCardSize();

    return <DashboardPage
        request={api.getDashboard}
        itemWidth={size}
        slider={<CardSizeSlider/>}
        renderContinue={continueCard}
        renderAdded={addedCard}
    />;
}
