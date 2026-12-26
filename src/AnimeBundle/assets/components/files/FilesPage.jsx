import FileManager from "@CoreBundle/components/file-manager/FileManager";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { FILMS_LIBRARY, LIBRARY_CATALOG, SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { Button, Result } from "antd";
import { Navigate, useLocation, useParams } from "react-router";
import React from "react";

/**
 * The file manager of the library in the URL: /files/series ("Series Files" in the menu) and /files/films ("Film
 * Files"). /files, or a library that does not exist, goes to the series one. The open folder follows the library
 * (/files/series/Show/Stagione 1), and ?file= shows a file of it (useFolderAddress of CoreBundle).
 *
 * The server says which libraries exist (GET /api/file-roots: the films one only when it is configured) and whether
 * their folders can be reached; the page of one that cannot says so, in place of its file manager.
 *
 * The key of the FileManager is the library: another library is another file manager, mounted from scratch, so that its
 * folder, its selection and its clipboard never pass from one to the other (nothing is moved between them here).
 *
 * Only anime admins change the files (readOnly for the others).
 */
export default function FilesPage() {
    const api = useBackendApi();
    const isAdmin = useIsAnimeAdmin();
    const { library } = useParams();
    const { search } = useLocation();
    const [libraries, setLibraries] = React.useState(null);
    const [loading, setLoading] = React.useState(true);

    const load = React.useCallback(() => {
        setLoading(true);
        api
            .withErrorHandling()
            .files()
            .roots()
            .then(res => setLibraries(res.data))
            // The message is already shown; what was loaded before stays
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [api]);

    React.useEffect(() => load(), [load]);

    if (library === undefined) {
        return <Navigate to={{ pathname: `/files/${SERIES_LIBRARY}`, search }} replace />;
    }
    if (libraries === null) {
        return (
            <SpinComponent loading={loading}>
                <Result
                    status="warning"
                    style={{ margin: "auto" }}
                    title="The libraries could not be loaded"
                    extra={<Button onClick={load}>Try again</Button>}
                />
            </SpinComponent>
        );
    }

    const root = libraries.find(({ key }) => key === library);
    if (!root) {
        return <Navigate to="/files" replace />;
    }
    if (!root.available) {
        return (
            <Result
                status="warning"
                style={{ margin: "auto" }}
                title={`${LIBRARY_CATALOG[library]?.label ?? library}: folder not reachable`}
                subTitle="It does not exist or cannot be read right now: is its disk mounted?"
                extra={<Button onClick={load} loading={loading}>Try again</Button>}
            />
        );
    }

    return (
        <FileManager
            key={library}
            apiUrl={library === FILMS_LIBRARY ? api.fmFilmUrl() : api.fmUrl()}
            address={`/files/${library}`}
            readOnly={!isAdmin}
        />
    );
}
