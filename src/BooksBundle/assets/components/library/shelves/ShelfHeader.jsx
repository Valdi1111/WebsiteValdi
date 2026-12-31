import SeriesOverview from "@BooksBundle/components/library/series/SeriesOverview";
import { ranobeDb } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { mainAction, metadataAtTop, ownedOf } from "@BooksBundle/utils/shelf";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { formatCount } from "@CoreBundle/format-utils";
import React from "react";

/**
 * The top of the page of a shelf: its series, as on the page of a series of the manga.
 *
 * @param {Object} props
 * @param {Object} props.shelf as GET /shelves/{shelf} answers it
 * @param {import("./BookGroupSections").BookGroup[]} props.groups
 * @param {number} props.total its books
 * @param {?() => void} props.onMatch null for who is not an admin
 */
export default function ShelfHeader({ shelf, groups, total, onMatch }) {
    const { paths } = useLibrary();
    const action = React.useMemo(() => mainAction(shelf, groups), [shelf, groups]);
    const { read_count: read } = shelf;

    return <SeriesOverview
        title={shelf.name}
        coverUrl={shelf.cover_url}
        progress={`${read > 0 ? `${read} / ` : ''}${formatCount(total, 'book')}${read > 0 ? ' read' : ''}`}
        read={read}
        total={total}
        owned={ownedOf(shelf.main_series)}
        lastRead={shelf.last_read}
        originalUrl={shelf.original_url}
        translationGroup={shelf.translation_group}
        action={action && { to: paths.book(action.bookId), label: action.label, note: action.note }}
        metadata={metadataAtTop(shelf, groups)}
        match={shelf.match}
        source={shelf.ranobedb_id && ranobeDb(shelf.ranobedb_id)}
        artistsLabel="Illustrators"
        onMatch={onMatch}
    />;
}
