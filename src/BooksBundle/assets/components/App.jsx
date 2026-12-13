import FileManager from "@CoreBundle/components/file-manager/FileManager";
import MainLayout from "@BooksBundle/components/library/MainLayout";
import BookLayout from "@BooksBundle/components/books/BookLayout";
import LibraryAll from "@BooksBundle/pages/LibraryAll";
import LibraryShelves from "@BooksBundle/pages/LibraryShelves";
import LibraryShelf from "@BooksBundle/pages/LibraryShelf";
import BookId from "@BooksBundle/pages/BookId";
import BookEdit from "@BooksBundle/pages/BookEdit";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import BackendApiContext from "@BooksBundle/components/BackendApiContext";
import createBackendApi from "@BooksBundle/components/BackendApi";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { API_URL, ROOT_URL } from "@BooksBundle/constants";
import { BrowserRouter, Navigate, Route, Routes } from "react-router";
import { App as AntdApp } from "antd";
import React from "react";

export default function App() {
    const [libraryId, setLibraryId] = React.useState(1);
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, libraryId, app), [libraryId]);
    const isBooksAdmin = useIsBooksAdmin();

    return <BackendApiContext value={api}>
        <BrowserRouter basename={ROOT_URL}>
            <Routes>
                <Route path="/" element={<Navigate to="/library/all"/>}/>
                <Route path="/library/all" element={
                    <MainLayout>
                        <LibraryAll/>
                    </MainLayout>
                }/>
                {/* The old page of the books in no shelf, kept for bookmarks: now a pseudo-shelf */}
                <Route path="/library/not-in-shelves" element={<Navigate to="/library/shelves/none" replace/>}/>
                <Route path="/library/shelves" element={
                    <MainLayout>
                        <LibraryShelves/>
                    </MainLayout>
                }/>
                <Route path="/library/shelves/:shelfId" element={
                    <MainLayout>
                        <LibraryShelf/>
                    </MainLayout>
                }/>
                <Route path="/books/:bookId" element={
                    <BookLayout>
                        <BookId/>
                    </BookLayout>
                }/>
                {/* The EPUB editor, books admins only (README §6.6) */}
                <Route path="/books/:bookId/edit" element={<BookEdit/>}/>
                <Route path="/files" element={
                    <MainLayout>
                        <FileManager apiUrl={api.fmUrl()} readOnly={!isBooksAdmin}/>
                    </MainLayout>
                }/>
                <Route path="*" element={
                    <MainLayout>
                        <NotFoundComponent redirectPath="/library/all" redirectText="Back Home"/>
                    </MainLayout>
                }/>
            </Routes>
        </BrowserRouter>
    </BackendApiContext>;

}