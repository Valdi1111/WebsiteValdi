import createBackendApi from "@BooksBundle/components/BackendApi";
import BackendApiContext from "@BooksBundle/components/BackendApiContext";
import { LibraryContext, useLibraries } from "@BooksBundle/components/libraries/LibrariesContext";
import LibrariesLayout from "@BooksBundle/components/libraries/LibrariesLayout";
import { defaultLibraryId, libraryPaths, parseId, rememberLibrary } from "@BooksBundle/components/libraries/libraryPaths";
import NoLibrary from "@BooksBundle/components/libraries/NoLibrary";
import { API_URL } from "@BooksBundle/constants";
import { App, Button, Flex, Result } from "antd";
import React from "react";
import { Link, Outlet, useParams } from "react-router";

/**
 * The routes of one library (/libraries/:libraryId/…): gives the pages below it their library (useLibrary()) and an
 * API client that works on it (useBackendApi()).
 *
 * - The pages are keyed by the library: switching mounts them afresh, so nothing of the old library stays (the lists,
 *   the open drawers, the folder of the file manager).
 * - They do not wait for the list of the libraries, which only tells that the library does not exist: then a page says
 *   so, with a link to one that does.
 * - The library is remembered for the addresses without one.
 */
export default function LibraryRoute() {
    const libraryId = parseId(useParams().libraryId);
    const { libraries } = useLibraries();
    const app = App.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, libraryId, app), [libraryId]);
    const library = React.useMemo(() => ({ libraryId, paths: libraryPaths(libraryId) }), [libraryId]);

    const exists = libraries?.some(item => item.id === libraryId) ?? null;
    React.useEffect(() => {
        if (exists) {
            rememberLibrary(libraryId);
        }
    }, [exists, libraryId]);

    if (libraryId === null || exists === false) {
        return <LibrariesLayout><UnknownLibrary/></LibrariesLayout>;
    }

    return <LibraryContext value={library}>
        <BackendApiContext value={api}>
            <Outlet key={libraryId}/>
        </BackendApiContext>
    </LibraryContext>;
}

function UnknownLibrary() {
    const { libraries } = useLibraries();
    const target = defaultLibraryId(libraries ?? []);

    if (libraries?.length === 0) {
        return <NoLibrary/>;
    }

    return <Flex align="center" justify="center" style={{ height: '100%', width: '100%' }}>
        <title>Library not found</title>
        <Result
            status="404"
            title="This library does not exist"
            subTitle="It may have been deleted, or the address is wrong."
            // Until the list answers, "/" finds one
            extra={<Link to={target === null ? '/' : libraryPaths(target).all}>
                <Button type="primary">
                    {target === null ? 'Back Home' : `Open ${libraries.find(library => library.id === target).name}`}
                </Button>
            </Link>}
        />
    </Flex>;
}
