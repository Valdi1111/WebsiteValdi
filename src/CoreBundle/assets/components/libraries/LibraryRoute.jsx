import { LibraryContext, useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrariesLayout from "@CoreBundle/components/libraries/LibrariesLayout";
import { defaultLibraryId, parseId, rememberLibrary } from "@CoreBundle/components/libraries/libraryAddress";
import NoLibrary from "@CoreBundle/components/libraries/NoLibrary";
import { Button, Flex, Result, Spin } from "antd";
import React from "react";
import { Link, Outlet, useParams } from "react-router";

/**
 * The routes of one library (/libraries/:libraryId/…): gives the pages below it their library (useLibrary()) and an
 * API client that works on it (`Api`).
 *
 * - The pages are keyed by the library: switching mounts them afresh, so nothing of the old library stays (the lists,
 *   the open drawers, the folder of the file manager).
 * - They do not wait for the list of the libraries, which only tells that the library does not exist: then the list is
 *   read again, since the library may be a new one, and a page says so, with a link to one that does exist.
 * - The library is remembered for the addresses without one.
 *
 * @param {React.ComponentType<{children: React.ReactNode}>} Api creates the API client of the site for
 *        useLibrary().libraryId and gives it to its children
 */
export default function LibraryRoute({ Api }) {
    const libraryId = parseId(useParams().libraryId);
    const { site, libraries } = useLibraries();
    const library = React.useMemo(() => ({ libraryId, paths: site.paths(libraryId) }), [site, libraryId]);

    const exists = libraries?.some(item => item.id === libraryId) ?? null;
    React.useEffect(() => {
        if (exists) {
            rememberLibrary(site.storageKey, libraryId);
        }
    }, [site, exists, libraryId]);

    if (libraryId === null || exists === false) {
        return <LibrariesLayout><UnknownLibrary key={libraryId}/></LibrariesLayout>;
    }

    return <LibraryContext value={library}>
        <Api>
            <Outlet key={libraryId}/>
        </Api>
    </LibraryContext>;
}

function UnknownLibrary() {
    const { site, libraries, reload } = useLibraries();
    const target = defaultLibraryId(site.storageKey, libraries ?? []);
    const [checked, setChecked] = React.useState(false);
    React.useEffect(() => {
        reload().then(() => setChecked(true));
    }, [reload]);

    if (!checked) {
        return <Flex justify="center" align="center" style={{ width: '100%' }}><Spin size="large"/></Flex>;
    }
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
            extra={<Link to={target === null ? '/' : site.paths(target).home}>
                <Button type="primary">
                    {target === null ? 'Back Home' : `Open ${libraries.find(library => library.id === target).name}`}
                </Button>
            </Link>}
        />
    </Flex>;
}
