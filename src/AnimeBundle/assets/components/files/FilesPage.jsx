import FileManagerRoots from "@CoreBundle/components/file-manager/FileManagerRoots";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { FILMS_LIBRARY, LIBRARY_CATALOG, SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { PlaySquareOutlined, VideoCameraOutlined } from "@ant-design/icons";
import { Button, Result } from "antd";
import { Navigate, useNavigate, useParams } from "react-router";
import React from "react";

const LIBRARY_ICONS = {
    [SERIES_LIBRARY]: <PlaySquareOutlined />,
    [FILMS_LIBRARY]: <VideoCameraOutlined />,
};

/**
 * The "Files" page (/files, /files/series, /files/films): the file manager of the library in the URL, the series one
 * without any. The open folder follows the library in the URL (/files/series/Show/Stagione 1), and ?file= shows a file
 * of it (useFolderAddress of CoreBundle); choosing another library opens its root. The server says which libraries exist (GET /api/file-roots: the films one only when it is configured)
 * and whether their folders can be reached; without a films library there is no selector. A library that does not exist
 * goes back to /files.
 *
 * Only anime admins change the files (readOnly for the others).
 */
export default function FilesPage() {
    const api = useBackendApi();
    const isAdmin = useIsAnimeAdmin();
    const { library } = useParams();
    const navigate = useNavigate();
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
    if (library !== undefined && !libraries.some(({ key }) => key === library)) {
        return <Navigate to="/files" replace />;
    }

    return (
        <FileManagerRoots
            roots={libraries.map(({ key, available }) => ({
                key,
                available,
                label: LIBRARY_CATALOG[key]?.label ?? key,
                icon: LIBRARY_ICONS[key],
                apiUrl: key === FILMS_LIBRARY ? api.fmFilmUrl() : api.fmUrl(),
                address: `/files/${key}`,
            }))}
            activeKey={library ?? SERIES_LIBRARY}
            onChange={key => navigate(`/files/${key}`)}
            onRetry={load}
            retrying={loading}
            readOnly={!isAdmin}
        />
    );
}
