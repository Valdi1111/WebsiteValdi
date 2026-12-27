import FileManager from "@CoreBundle/components/file-manager/FileManager";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import React from "react";

/**
 * The file manager on the folder of the library (`/libraries/:libraryId/files`), read-only for who is not an admin. The
 * open folder is in the address, after …/files.
 */
export default function FilesPage() {
    const api = useBackendApi();
    const { paths } = useLibrary();
    const isAdmin = useIsMangaAdmin();

    return <FileManager apiUrl={api.fmUrl()} address={paths.files} readOnly={!isAdmin}/>;
}
