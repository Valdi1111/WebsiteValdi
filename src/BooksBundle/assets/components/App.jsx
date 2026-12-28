import BookLayout from "@BooksBundle/components/books/BookLayout";
import BackendApiContext from "@BooksBundle/components/BackendApiContext";
import createBackendApi from "@BooksBundle/components/BackendApi";
import LibraryApi from "@BooksBundle/components/libraries/LibraryApi";
import { AllBooksRedirect, BookRedirect, ShelfRedirect } from "@BooksBundle/components/libraries/redirects";
import { site } from "@BooksBundle/components/libraries/site";
import MainLayout, { HomeLayout } from "@BooksBundle/components/library/MainLayout";
import BookId from "@BooksBundle/pages/BookId";
import BookEdit from "@BooksBundle/pages/BookEdit";
import Home from "@BooksBundle/pages/Home";
import LibraryAll from "@BooksBundle/pages/LibraryAll";
import LibraryFiles from "@BooksBundle/pages/LibraryFiles";
import LibraryNotes from "@BooksBundle/pages/LibraryNotes";
import LibraryShelf from "@BooksBundle/pages/LibraryShelf";
import LibraryShelves from "@BooksBundle/pages/LibraryShelves";
import LibrariesProvider from "@CoreBundle/components/libraries/LibrariesProvider";
import LibraryRoute from "@CoreBundle/components/libraries/LibraryRoute";
import { LibraryRedirect, UnknownAddress } from "@CoreBundle/components/libraries/redirects";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import { API_URL, ROOT_URL } from "@BooksBundle/constants";
import { BrowserRouter, Navigate, Route, Routes } from "react-router";
import { App as AntdApp } from "antd";
import React from "react";

/**
 * Every page but the home page is below its library (libraryPaths.js, README §1); the other addresses without one
 * redirect. Outside LibraryRoute the API client has no library: only its libraries() and getDashboard() can be used.
 */
export default function App() {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(API_URL, null, app), []);

    return <BackendApiContext value={api}>
        <BrowserRouter basename={ROOT_URL}>
            <LibrariesProvider site={site} api={api.libraries()}>
                <Routes>
                    <Route path="/libraries/:libraryId" element={<LibraryRoute Api={LibraryApi}/>}>
                        <Route index element={<Navigate to="all" replace/>}/>
                        <Route path="all" element={
                            <MainLayout>
                                <LibraryAll/>
                            </MainLayout>
                        }/>
                        <Route path="shelves" element={
                            <MainLayout>
                                <LibraryShelves/>
                            </MainLayout>
                        }/>
                        <Route path="shelves/:shelfId" element={
                            <MainLayout>
                                <LibraryShelf/>
                            </MainLayout>
                        }/>
                        <Route path="notes" element={
                            <MainLayout>
                                <LibraryNotes/>
                            </MainLayout>
                        }/>
                        {/* Below it the folder, which the file manager reads */}
                        <Route path="files/*" element={
                            <MainLayout>
                                <LibraryFiles/>
                            </MainLayout>
                        }/>
                        <Route path="books/:bookId" element={
                            <BookLayout>
                                <BookId/>
                            </BookLayout>
                        }/>
                        {/* The EPUB editor, books admins only (README §6.6) */}
                        <Route path="books/:bookId/edit" element={<BookEdit/>}/>
                        <Route path="*" element={
                            <MainLayout>
                                <NotFoundComponent redirectPath="/" redirectText="Back Home"/>
                            </MainLayout>
                        }/>
                    </Route>
                    <Route path="/" element={
                        <HomeLayout>
                            <Home/>
                        </HomeLayout>
                    }/>
                    {/* The addresses without a library: the navbar of the home page, bookmarks, the shortcuts of the PWA */}
                    <Route path="/library/all" element={<AllBooksRedirect/>}/>
                    <Route path="/library/shelves" element={<LibraryRedirect to={paths => paths.shelves}/>}/>
                    <Route path="/library/shelves/none" element={<LibraryRedirect to={paths => paths.shelf('none')}/>}/>
                    <Route path="/library/shelves/:shelfId" element={<ShelfRedirect/>}/>
                    <Route path="/library/not-in-shelves" element={<LibraryRedirect to={paths => paths.shelf('none')}/>}/>
                    <Route path="/library/notes" element={<LibraryRedirect to={paths => paths.notes}/>}/>
                    <Route path="/files" element={<LibraryRedirect to={paths => paths.files}/>}/>
                    <Route path="/books/:bookId" element={<BookRedirect/>}/>
                    <Route path="/books/:bookId/edit" element={<BookRedirect edit/>}/>
                    <Route path="*" element={<UnknownAddress/>}/>
                </Routes>
            </LibrariesProvider>
        </BrowserRouter>
    </BackendApiContext>;

}
