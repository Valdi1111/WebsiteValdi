import { TrackerProvider } from "@AnimeBundle/components/TrackerContext";
import FileManager from "@CoreBundle/components/file-manager/FileManager";
import MainLayout from "@MangaBundle/components/MainLayout";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import BackendApiContext from "@MangaBundle/components/BackendApiContext";
import createBackendApi from "@MangaBundle/components/BackendApi";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { API_URL, ROOT_URL } from "@MangaBundle/constants";
import Library from "@MangaBundle/pages/Library";
import ListPage from "@MangaBundle/pages/ListPage";
import ReaderPage from "@MangaBundle/pages/ReaderPage";
import SeriesPage from "@MangaBundle/pages/SeriesPage";
import { paths } from "@MangaBundle/utils/paths";
import { BrowserRouter, Route, Routes } from "react-router";
import { App as AntdApp } from "antd";
import React from "react";

export default function App() {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, app), []);
    const isMangaAdmin = useIsMangaAdmin();

    return <BackendApiContext value={api}>
        <BrowserRouter basename={ROOT_URL}>
            <Routes>
                <Route path={paths.library} element={
                    <MainLayout>
                        <Library/>
                    </MainLayout>
                }/>
                <Route path={paths.series(':seriesId')} element={
                    <MainLayout>
                        <SeriesPage/>
                    </MainLayout>
                }/>
                <Route path={paths.part(':partId')} element={<ReaderPage/>}/>
                <Route path={paths.list} element={
                    <MainLayout>
                        <TrackerProvider>
                            <ListPage/>
                        </TrackerProvider>
                    </MainLayout>
                }/>
                {/* Below it the folder, which the file manager reads */}
                <Route path={`${paths.files}/*`} element={
                    <MainLayout>
                        <FileManager apiUrl={api.fmUrl()} address={paths.files} readOnly={!isMangaAdmin}/>
                    </MainLayout>
                }/>
                <Route path="*" element={
                    <MainLayout>
                        <NotFoundComponent redirectPath="/" redirectText="Back Home"/>
                    </MainLayout>
                }/>
            </Routes>
        </BrowserRouter>
    </BackendApiContext>;

}
