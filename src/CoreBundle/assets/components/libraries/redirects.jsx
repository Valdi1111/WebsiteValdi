import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrariesLayout from "@CoreBundle/components/libraries/LibrariesLayout";
import { defaultLibraryId } from "@CoreBundle/components/libraries/libraryAddress";
import NoLibrary from "@CoreBundle/components/libraries/NoLibrary";
import { errorDetail } from "@CoreBundle/api-utils";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import { Alert, Button, Flex, Spin } from "antd";
import React from "react";
import { Navigate, useLocation } from "react-router";

/**
 * The addresses without a library, from before there were several: they stay valid for the bookmarks, the installed PWA
 * and its shortcuts. The pages of a library lead to the one shown last, an item to the library it is in.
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
 * @param {(paths: Object) => string} to from the addresses of that library (LibrariesSite.paths)
 */
export function LibraryRedirect({ to }) {
    const { site, libraries, error, reload } = useLibraries();
    const { search } = useLocation();

    if (libraries === null) {
        return <Waiting error={error} onRetry={reload}/>;
    }
    const libraryId = defaultLibraryId(site.storageKey, libraries);
    if (libraryId === null) {
        return <LibrariesLayout><NoLibrary/></LibrariesLayout>;
    }
    return <Navigate to={to(site.paths(libraryId)) + search} replace/>;
}

/**
 * To a page of the library an item (a book, a shelf) is in, which the server tells.
 *
 * @param {() => Promise<{data: {library_id: number}}>} request with a stable reference (useCallback): a new one is sent
 * @param {(paths: Object) => string} to from the addresses of that library (LibrariesSite.paths)
 * @param {React.ReactNode} [missing] shown when there is no such item
 */
export function ItemRedirect({ request, to, missing = <UnknownAddress/> }) {
    const { site } = useLibraries();
    const { search } = useLocation();
    const [answer, setAnswer] = React.useState(null);
    // Changes to ask again
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        let active = true;
        setAnswer(null);
        request().then(
            res => active && setAnswer({ libraryId: res.data.library_id }),
            err => active && setAnswer(err.response?.status === 404 ? { missing: true } : { error: errorDetail(err) }),
        );
        return () => {
            active = false;
        };
    }, [request, attempt]);

    if (answer?.missing) {
        return missing;
    }
    if (!answer?.libraryId) {
        return <Waiting error={answer?.error} onRetry={() => setAttempt(previous => previous + 1)}/>;
    }
    return <Navigate to={to(site.paths(answer.libraryId)) + search} replace/>;
}

/** An address without a page */
export function UnknownAddress() {
    return <LibrariesLayout>
        <NotFoundComponent redirectPath="/" redirectText="Back Home"/>
    </LibrariesLayout>;
}
