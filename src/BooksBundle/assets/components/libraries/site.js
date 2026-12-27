import { libraryPaths, samePageIn } from "@BooksBundle/components/libraries/libraryPaths";
import { BOOKS_ADMIN_ROLE } from "@BooksBundle/components/useIsBooksAdmin";

const plural = (count, one, many) => `${count.toLocaleString()} ${count === 1 ? one : many}`;

/**
 * What the shared code of the libraries needs to know about this site
 *
 * @type {import("@CoreBundle/components/libraries/LibrariesContext").LibrariesSite}
 */
export const site = {
    title: 'Books',
    adminRole: BOOKS_ADMIN_ROLE,
    storageKey: 'books.library',
    rootsVariable: 'BOOKS_LIBRARY_ROOTS',
    paths: libraryPaths,
    samePageIn,
    count: library => library.books_count,
    describe: library => `${plural(library.books_count, 'book', 'books')}, ${plural(library.shelves_count, 'shelf', 'shelves')}`,
    // As on the server
    deletion: library => ({
        disabledReason: library.books_count > 0 || library.shelves_count > 0
            ? 'Only a library without books and shelves can be deleted'
            : null,
        description: 'Its folder and its files stay as they are.',
    }),
};
