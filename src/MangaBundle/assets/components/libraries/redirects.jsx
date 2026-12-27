import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import { parseId } from "@CoreBundle/components/libraries/libraryAddress";
import NoLibrary from "@CoreBundle/components/libraries/NoLibrary";
import { ItemRedirect, LibraryRedirect, UnknownAddress } from "@CoreBundle/components/libraries/redirects";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import MainLayout from "@MangaBundle/components/MainLayout";
import React from "react";
import { useLocation, useParams } from "react-router";

/**
 * The addresses without a library, from before there were several
 */

/** Without libraries the navbar is there all the same: the list of the trackers needs none */
function LastLibraryRedirect({ to }) {
    const { libraries } = useLibraries();
    return libraries?.length === 0
        ? <MainLayout><NoLibrary/></MainLayout>
        : <LibraryRedirect to={to}/>;
}

/** / */
export function HomeRedirect() {
    return <LastLibraryRedirect to={paths => paths.library}/>;
}

/** /files/*: with the open folder, which ?file= and ?q= of the address are about */
export function FilesRedirect() {
    const folder = useLocation().pathname.slice('/files'.length);
    return <LastLibraryRedirect to={paths => paths.files + folder}/>;
}

/** /series/:seriesId */
export function SeriesRedirect() {
    const api = useBackendApi();
    const id = parseId(useParams().seriesId);
    const request = React.useCallback(() => api.libraries.ofSeries(id), [api, id]);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect request={request} to={paths => paths.series(id)}/>;
}

/** /parts/:partId */
export function PartRedirect() {
    const api = useBackendApi();
    const id = parseId(useParams().partId);
    const request = React.useCallback(() => api.libraries.ofPart(id), [api, id]);
    return id === null
        ? <UnknownAddress/>
        : <ItemRedirect request={request} to={paths => paths.part(id)}/>;
}
