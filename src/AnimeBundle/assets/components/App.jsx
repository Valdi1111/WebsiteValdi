import VideoPlayer from "@CoreBundle/components/VideoPlayer";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import DownloadsTable from "@AnimeBundle/components/downloads/DownloadsTable";
import SeasonFoldersTable from "@AnimeBundle/components/season-folders/SeasonFoldersTable";
import LibraryCheckPage from "@AnimeBundle/components/library-check/LibraryCheckPage";
import FilesPage from "@AnimeBundle/components/files/FilesPage";
import ListAnimeTable from "@AnimeBundle/components/list-anime/ListAnimeTable";
import ListMangaTable from "@AnimeBundle/components/list-manga/ListMangaTable";
import SettingsPage from "@AnimeBundle/components/settings/SettingsPage";
import MainLayout from "@AnimeBundle/components/MainLayout";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import BackendApiContext from "@AnimeBundle/components/BackendApiContext";
import createBackendApi from "@AnimeBundle/components/BackendApi";
import { TrackerProvider } from "@AnimeBundle/components/TrackerContext";
import DetailDrawerProvider from "@AnimeBundle/components/detail/DetailDrawerProvider";
import DownloadFailureNotifier from "@AnimeBundle/components/downloads/live/DownloadFailureNotifier";
import DownloadsLiveProvider from "@AnimeBundle/components/downloads/live/DownloadsLiveProvider";
import { isAnimeAdmin } from "@AnimeBundle/components/useIsAnimeAdmin";
import { API_URL, ROOT_URL } from "@AnimeBundle/constants";
import { BrowserRouter, Navigate, Outlet, Route, Routes } from "react-router";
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
 * The anime app: the backend API, the tracker selected in the pages, the router, the live downloads and the detail
 * drawer above the routes.
 *
 * - DownloadsLiveProvider (the Mercure updates of the downloads: running counter of the menu, live progress, silent
 *   reloads, failures) is ABOVE DetailDrawerProvider: the detail drawer is rendered next to the routes inside
 *   DetailDrawerProvider, so the download detail in it reads the live state too.
 * - DetailDrawerProvider: every page opens its details in the same drawer.
 * - DownloadFailureNotifier (the admins' "Download gave up" notifications) is INSIDE DetailDrawerProvider, next to the
 *   routes: its "Open" button needs openDetail.
 *
 * @param {string[]} libraries keys of the libraries that exist (LIBRARY_CATALOG): each has its file manager in the menu
 */
export default function App({ libraries }) {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, app), []);

    return (
        <BackendApiContext value={api}>
            <TrackerProvider>
                <BrowserRouter basename={ROOT_URL}>
                    <DownloadsLiveProvider>
                        <DetailDrawerProvider>
                            <DownloadFailureNotifier/>
                            <Routes>
                                <Route path="/" element={<Navigate to="/downloads"/>}/>
                                {/* The pages with the menu, which stays while they change */}
                                <Route element={<MainLayout libraries={libraries}><Outlet/></MainLayout>}>
                                    <Route path="/downloads" element={<DownloadsTable/>}/>
                                    <Route path="/season-folders" element={<SeasonFoldersTable/>}/>
                                    <Route path="/library-check" element={
                                        <AnimeAdminOnly>
                                            <LibraryCheckPage/>
                                        </AnimeAdminOnly>
                                    }/>
                                    <Route path="/list-anime" element={<ListAnimeTable/>}/>
                                    <Route path="/list-manga" element={<ListMangaTable/>}/>
                                    {/* Below the library comes the folder, which the file manager reads */}
                                    <Route path="/files/:library?/*" element={<FilesPage/>}/>
                                    <Route path="/settings" element={
                                        <AnimeAdminOnly>
                                            <SettingsPage/>
                                        </AnimeAdminOnly>
                                    }/>
                                    <Route path="*" element={
                                        <NotFoundComponent redirectPath="/downloads" redirectText="Back Home"/>
                                    }/>
                                </Route>
                                <Route path="/videos" element={
                                    <VideoPlayer apiUrl={api.fmUrl()}/>
                                }/>
                            </Routes>
                        </DetailDrawerProvider>
                    </DownloadsLiveProvider>
                </BrowserRouter>
            </TrackerProvider>
        </BackendApiContext>
    );
}
