import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useLibraries } from "@BooksBundle/components/libraries/LibrariesContext";
import LibrariesLayout from "@BooksBundle/components/libraries/LibrariesLayout";
import { defaultLibraryId, libraryPaths, parseId } from "@BooksBundle/components/libraries/libraryPaths";
import NoLibrary from "@BooksBundle/components/libraries/NoLibrary";
import { errorDetail } from "@BooksBundle/components/library/add/addBooks";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import { Alert, Button, Flex, Spin } from "antd";
import React from "react";
import { Navigate, useLocation, useParams } from "react-router";

/**
 * The addresses without a library, from before there were several: they stay valid for the bookmarks, the installed PWA
 * and its shortcuts. The pages of a library lead to the one shown last, a book or a shelf to the library it is in.
 */

/**
 * What a redirect shows until it knows where to go, or when it cannot know
 */
function Waiting({ error = null, onRetry }) {
    return <LibrariesLayout>
        {error === null
            ? <Flex justify="center" align="center" style={{ width: '100%' }}><Spin size="large"/></Flex>
            : <div style={{ width: '100%', padding: 16 }}>
                <Alert
                    type="error"
                    showIcon
                    title="The page could not be opened"
                    description={error}
                    action={<Button size="small" onClick={onRetry}>Retry</Button>}
                />
            </div>}
    </LibrariesLayout>;
}

/**
 * To a page of the library shown last. The search and the filters of the address go along.
 *
 * @param {(paths: import("@BooksBundle/components/libraries/libraryPaths").LibraryPaths) => string} to
 */
export function LibraryRedirect({ to }) {
    const { libraries, error, reload } = useLibraries();
    const { search } = useLocation();

    if (libraries === null) {
        return <Waiting error={error} onRetry={reload}/>;
    }
    const libraryId = defaultLibraryId(libraries);
    if (libraryId === null) {
        return <LibrariesLayout><NoLibrary/></LibrariesLayout>;
    }
    return <Navigate to={to(libraryPaths(libraryId)) + search} replace/>;
}

/**
 * To a page of the library a book or a shelf is in, which the server tells.
 *
 * @param {"book"|"shelf"} kind
 * @param {number} id
 * @param {React.ReactNode} [missing] shown when there is no such book or shelf
 * @param {(paths: import("@BooksBundle/components/libraries/libraryPaths").LibraryPaths) => string} to
 */
function ItemRedirect({ kind, id, to, missing = <UnknownAddress/> }) {
    const api = useBackendApi();
    const { search } = useLocation();
    const [answer, setAnswer] = React.useState(null);
    // Changes to ask again
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        let active = true;
        setAnswer(null);
        const request = kind === 'book' ? api.libraries().ofBook(id) : api.libraries().ofShelf(id);
        request.then(
            res => active && setAnswer({ libraryId: res.data.library_id }),
            err => active && setAnswer(err.response?.status === 404 ? { missing: true } : { error: errorDetail(err) }),
        );
        return () => {
            active = false;
        };
    }, [api, kind, id, attempt]);

    if (answer?.missing) {
        return missing;
    }
    if (!answer?.libraryId) {
        return <Waiting error={answer?.error} onRetry={() => setAttempt(previous => previous + 1)}/>;
    }
    return <Navigate to={to(libraryPaths(answer.libraryId)) + search} replace/>;
}

/** /books/:bookId and /books/:bookId/edit */
export function BookRedirect({ edit = false }) {
    const id = parseId(useParams().bookId);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect kind="book" id={id} to={paths => edit ? paths.bookEdit(id) : paths.book(id)}/>;
}

/** /library/shelves/:shelfId */
export function ShelfRedirect() {
    const id = parseId(useParams().shelfId);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect kind="shelf" id={id} to={paths => paths.shelf(id)}/>;
}

/** /library/all: with the filter of a shelf (?shelf=12), that shelf tells the library */
export function AllBooksRedirect() {
    const { search } = useLocation();
    const shelfId = parseId(new URLSearchParams(search).get('shelf'));
    const lastLibrary = <LibraryRedirect to={paths => paths.all}/>;
    return shelfId === null
        ? lastLibrary
        : <ItemRedirect kind="shelf" id={shelfId} to={paths => paths.all} missing={lastLibrary}/>;
}

/** An address without a page */
export function UnknownAddress() {
    return <LibrariesLayout>
        <NotFoundComponent redirectPath="/" redirectText="Back Home"/>
    </LibrariesLayout>;
}
