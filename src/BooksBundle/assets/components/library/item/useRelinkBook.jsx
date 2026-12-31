import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import RelinkDrawer from "@CoreBundle/components/libraries/RelinkDrawer";
import React from "react";

/**
 * "Relink" of a book whose file was renamed or moved: the .epub files of the library, registered as another book or not.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {Object} props.book the missing BookListItem
 * @param {() => void} props.onSaved
 */
function RelinkBookDrawer({ book, onSaved, ...props }) {
    const api = useBackendApi();
    const { refresh } = useActivities();
    const load = () => api.books().getRelinkCandidates(book.id).then(({ data }) => data.candidates.map(({ id, title, path }) => ({
        id,
        title,
        note: typeof id === 'number' ? `${path}, added as another book` : path,
    })));

    return <RelinkDrawer
        title={`Relink “${book.book_metadata?.title || book.url}”`}
        path={book.url}
        note="The file is gone from the disk. The book goes on with the chosen one, with the position, the bookmarks and the notes of every reader, and its metadata are read again. When the file was added as another book, that one goes from the site, and what its readers have passes to this one."
        load={load}
        relink={target => api.books().relink(book.id, target)}
        onSaved={() => {
            // The metadata are read again by the worker
            refresh();
            onSaved();
        }}
        {...props}
    />;
}

/**
 * The drawer above, for a page with a grid of books
 *
 * @param {() => void} onSaved
 * @returns {{relinkBook: (book: Object) => void, relinkDrawer: React.ReactNode}} relinkBook is stable
 */
export default function useRelinkBook(onSaved) {
    const [open, setOpen] = React.useState(false);
    // It stays there while the drawer closes
    const [book, setBook] = React.useState(null);
    const relinkBook = React.useCallback(missing => {
        setBook(missing);
        setOpen(true);
    }, []);

    return {
        relinkBook,
        relinkDrawer: book && <RelinkBookDrawer book={book} open={open} onClose={() => setOpen(false)} onSaved={onSaved}/>,
    };
}
