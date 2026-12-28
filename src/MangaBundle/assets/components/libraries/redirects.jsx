import { parseId } from "@CoreBundle/components/libraries/libraryAddress";
import { ItemRedirect, LibraryRedirect, UnknownAddress } from "@CoreBundle/components/libraries/redirects";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";
import { useLocation, useParams } from "react-router";

/**
 * The addresses without a library: the ones from before there were several, and "/library", for the home page
 */

/** /library */
export function LastLibraryRedirect() {
    return <LibraryRedirect to={paths => paths.library}/>;
}

/** /files/*: with the open folder, which ?file= and ?q= of the address are about */
export function FilesRedirect() {
    const folder = useLocation().pathname.slice('/files'.length);
    return <LibraryRedirect to={paths => paths.files + folder}/>;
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
