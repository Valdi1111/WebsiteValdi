import createBackendApi from "@BooksBundle/components/BackendApi";
import BackendApiContext from "@BooksBundle/components/BackendApiContext";
import { API_URL } from "@BooksBundle/constants";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { App } from "antd";
import React from "react";

/**
 * Gives the pages of a library (LibraryRoute) an API client that works on it (useBackendApi())
 */
export default function LibraryApi({ children }) {
    const { libraryId } = useLibrary();
    const app = App.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, libraryId, app), [libraryId]);

    return <BackendApiContext value={api}>{children}</BackendApiContext>;
}
