import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { parseId } from "@CoreBundle/components/libraries/libraryAddress";
import { ItemRedirect, LibraryRedirect, UnknownAddress } from "@CoreBundle/components/libraries/redirects";
import React from "react";
import { useLocation, useParams } from "react-router";

/**
 * The addresses of a book or a shelf without a library, from before there were several
 */

/** /books/:bookId and /books/:bookId/edit */
export function BookRedirect({ edit = false }) {
    const api = useBackendApi();
    const id = parseId(useParams().bookId);
    const request = React.useCallback(() => api.libraries().ofBook(id), [api, id]);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect request={request} to={paths => edit ? paths.bookEdit(id) : paths.book(id)}/>;
}

/** /library/shelves/:shelfId */
export function ShelfRedirect() {
    const api = useBackendApi();
    const id = parseId(useParams().shelfId);
    const request = React.useCallback(() => api.libraries().ofShelf(id), [api, id]);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect request={request} to={paths => paths.shelf(id)}/>;
}

/** /library/all: with the filter of a shelf (?shelf=12), that shelf tells the library */
export function AllBooksRedirect() {
    const api = useBackendApi();
    const { search } = useLocation();
    const shelfId = parseId(new URLSearchParams(search).get('shelf'));
    const request = React.useCallback(() => api.libraries().ofShelf(shelfId), [api, shelfId]);
    const lastLibrary = <LibraryRedirect to={paths => paths.all}/>;
    return shelfId === null
        ? lastLibrary
        : <ItemRedirect request={request} to={paths => paths.all} missing={lastLibrary}/>;
}
