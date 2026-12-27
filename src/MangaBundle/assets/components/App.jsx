import { TrackerProvider } from "@AnimeBundle/components/TrackerContext";
import LibrariesProvider from "@CoreBundle/components/libraries/LibrariesProvider";
import LibraryRoute from "@CoreBundle/components/libraries/LibraryRoute";
import { UnknownAddress } from "@CoreBundle/components/libraries/redirects";
import MainLayout from "@MangaBundle/components/MainLayout";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import BackendApiContext from "@MangaBundle/components/BackendApiContext";
import createBackendApi from "@MangaBundle/components/BackendApi";
import LibraryApi from "@MangaBundle/components/libraries/LibraryApi";
import { FilesRedirect, HomeRedirect, PartRedirect, SeriesRedirect } from "@MangaBundle/components/libraries/redirects";
import { site } from "@MangaBundle/components/libraries/site";
import { API_URL, ROOT_URL } from "@MangaBundle/constants";
import FilesPage from "@MangaBundle/pages/FilesPage";
import Library from "@MangaBundle/pages/Library";
import ListPage from "@MangaBundle/pages/ListPage";
import ReaderPage from "@MangaBundle/pages/ReaderPage";
import SeriesPage from "@MangaBundle/pages/SeriesPage";
import { LIST_PATH } from "@MangaBundle/utils/paths";
import { BrowserRouter, Route, Routes } from "react-router";
import { App as AntdApp } from "antd";
import React from "react";

/**
 * Every page but the list is below its library (utils/paths.js); the addresses without one redirect. Outside
 * LibraryRoute the API client has no library: only the libraries, the list and the releases can be used.
 */
export default function App() {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, null, app), []);

    return <BackendApiContext value={api}>
        <BrowserRouter basename={ROOT_URL}>
            <LibrariesProvider site={site} api={api.libraries}>
                <Routes>
                    <Route path="/libraries/:libraryId" element={<LibraryRoute Api={LibraryApi}/>}>
                        <Route index element={
                            <MainLayout>
                                <Library/>
                            </MainLayout>
                        }/>
                        <Route path="series/:seriesId" element={
                            <MainLayout>
                                <SeriesPage/>
                            </MainLayout>
                        }/>
                        <Route path="parts/:partId" element={<ReaderPage/>}/>
                        {/* Below it the folder, which the file manager reads */}
                        <Route path="files/*" element={
                            <MainLayout>
                                <FilesPage/>
                            </MainLayout>
                        }/>
                        <Route path="*" element={
                            <MainLayout>
                                <NotFoundComponent redirectPath="/" redirectText="Back Home"/>
                            </MainLayout>
                        }/>
                    </Route>
                    <Route path={LIST_PATH} element={
                        <MainLayout>
                            <TrackerProvider>
                                <ListPage/>
                            </TrackerProvider>
                        </MainLayout>
                    }/>
                    {/* The addresses without a library: bookmarks, the navbar of the list */}
                    <Route path="/" element={<HomeRedirect/>}/>
                    <Route path="/files/*" element={<FilesRedirect/>}/>
                    <Route path="/series/:seriesId" element={<SeriesRedirect/>}/>
                    <Route path="/parts/:partId" element={<PartRedirect/>}/>
                    <Route path="*" element={<UnknownAddress/>}/>
                </Routes>
            </LibrariesProvider>
        </BrowserRouter>
    </BackendApiContext>;

}
