import { MANGA_ADMIN_ROLE } from "@MangaBundle/components/useIsMangaAdmin";
import { libraryPaths, samePageIn } from "@MangaBundle/utils/paths";

const countSeries = ({ series_count: count }) => `${count.toLocaleString()} series`;

/**
 * What the shared code of the libraries needs to know about this site
 *
 * @type {import("@CoreBundle/components/libraries/LibrariesContext").LibrariesSite}
 */
export const site = {
    title: 'Manga',
    adminRole: MANGA_ADMIN_ROLE,
    storageKey: 'manga.library',
    rootsVariable: 'MANGA_LIBRARY_ROOTS',
    paths: libraryPaths,
    samePageIn,
    count: library => library.series_count,
    describe: countSeries,
    deletion: library => ({
        disabledReason: null,
        description: `Its ${countSeries(library)} ${library.series_count === 1 ? 'is' : 'are'} removed from the site, with the progress of every user. The files stay as they are.`,
    }),
};
