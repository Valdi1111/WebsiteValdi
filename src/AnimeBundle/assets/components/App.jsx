import FileManager from "@CoreBundle/components/file-manager/FileManager";
import VideoPlayer from "@CoreBundle/components/VideoPlayer";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import DownloadsTable from "@AnimeBundle/components/downloads/DownloadsTable";
import SeasonFoldersTable from "@AnimeBundle/components/season-folders/SeasonFoldersTable";
import LibraryCheckPage from "@AnimeBundle/components/library-check/LibraryCheckPage";
import ListAnimeTable from "@AnimeBundle/components/list-anime/ListAnimeTable";
import ListMangaTable from "@AnimeBundle/components/list-manga/ListMangaTable";
import MainLayout from "@AnimeBundle/components/MainLayout";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import BackendApiContext from "@AnimeBundle/components/BackendApiContext";
import createBackendApi from "@AnimeBundle/components/BackendApi";
import { TrackerProvider } from "@AnimeBundle/components/TrackerContext";
import DetailDrawerProvider from "@AnimeBundle/components/detail/DetailDrawerProvider";
import { isAnimeAdmin } from "@AnimeBundle/components/useIsAnimeAdmin";
import { API_URL, ROOT_URL } from "@AnimeBundle/constants";
import { BrowserRouter, Navigate, Route, Routes } from "react-router";
import { App as AntdApp } from "antd";
import React from "react";

/**
 * A page only anime admins may open (its API is admin only): a spinner while the user is loading, then the page for
 * admins and a redirect to Downloads for everyone else (also when the user could not be loaded)
 */
function AnimeAdminOnly({ children }) {
    const { user, loading } = useCurrentUser();
    if (!user && loading) {
        return <SpinComponent loading />;
    }
    return isAnimeAdmin(user) ? children : <Navigate to="/downloads" replace />;
}

/**
 * The anime app: the backend API, the tracker selected in the pages, the router, and the detail drawer
 * (DetailDrawerProvider) above the routes, so that every page opens its details in the same drawer.
 */
export default function App() {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, app), []);

    return (
        <BackendApiContext value={api}>
            <TrackerProvider>
                <BrowserRouter basename={ROOT_URL}>
                    <DetailDrawerProvider>
                        <Routes>
                            <Route path="/" element={<Navigate to="/downloads"/>}/>
                            <Route path="/downloads" element={
                                <MainLayout>
                                    <DownloadsTable/>
                                </MainLayout>
                            }/>
                            <Route path="/season-folders" element={
                                <MainLayout>
                                    <SeasonFoldersTable/>
                                </MainLayout>
                            }/>
                            <Route path="/library-check" element={
                                <MainLayout>
                                    <AnimeAdminOnly>
                                        <LibraryCheckPage/>
                                    </AnimeAdminOnly>
                                </MainLayout>
                            }/>
                            <Route path="/list-anime" element={
                                <MainLayout>
                                    <ListAnimeTable/>
                                </MainLayout>
                            }/>
                            <Route path="/list-manga" element={
                                <MainLayout>
                                    <ListMangaTable/>
                                </MainLayout>
                            }/>
                            <Route path="/files" element={
                                <MainLayout>
                                    <FileManager apiUrl={api.fmUrl()}/>
                                </MainLayout>
                            }/>
                            <Route path="/videos" element={
                                <VideoPlayer apiUrl={api.fmDirectUrl}/>
                            }/>
                            <Route path="*" element={
                                <MainLayout>
                                    <NotFoundComponent redirectPath="/downloads" redirectText="Back Home"/>
                                </MainLayout>
                            }/>
                        </Routes>
                    </DetailDrawerProvider>
                </BrowserRouter>
            </TrackerProvider>
        </BackendApiContext>
    );
}
