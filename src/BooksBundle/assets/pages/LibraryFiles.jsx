import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import FileManager from "@CoreBundle/components/file-manager/FileManager";
import React from "react";

/**
 * The file manager on the folder of the library. It needs no selector of its own: the one of the navbar changes the
 * library, and LibraryRoute mounts the page afresh.
 */
export default function LibraryFiles() {
    const api = useBackendApi();
    const isAdmin = useIsBooksAdmin();
    return <FileManager apiUrl={api.fmUrl()} readOnly={!isAdmin}/>;
}
