import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import { createLibrariesApi } from "@CoreBundle/components/libraries/librariesApi";
import axios from "axios";

/**
 * The libraries themselves: the only calls that need no library.
 *
 * @typedef {import("@CoreBundle/components/libraries/librariesApi").LibrariesAPI & BooksLibrariesAPI} LibrariesAPI the
 *          libraries have books_count and shelves_count; delete is 409 while the library has any
 *
 * @typedef {Object} BooksLibrariesAPI
 * @property {(bookId: string|number) => Promise<axios.AxiosResponse<any>>} ofBook {library_id}
 * @property {(shelfId: string|number) => Promise<axios.AxiosResponse<any>>} ofShelf {library_id}
 */

/**
 * @typedef {Object} ShelvesAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} get {shelves: ShelfSummary[], not_in_shelves: ShelfSummary,
 *           upcoming_volumes: [{title, date, shelf: {id, name}}]}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getOne the shelf with its series, its cover and the
 *           progress of the user (README §4.3)
 * @property {(id: string|number, withSubShelves?: boolean) => Promise<axios.AxiosResponse<any>>} getBooks {shelf, groups,
 *           books_count}, where shelf is the one of getOne()
 * @property {(path: string) => Promise<axios.AxiosResponse<any>>} preview what a shelf on a folder would hold:
 *           {path, name, name_available, books: [{id, title, url, cover_url, shelf}], unregistered_count}
 * @property {(path:string, name: string) => Promise<axios.AxiosResponse<any>>} add
 * @property {(id: string|number, data: {name: string, ranobedb_id: ?number, original_url: ?string, translation_group: ?string}) => Promise<axios.AxiosResponse<any>>} edit
 *           answers the shelf, as the ones below; without ranobedb_id the series is found by the name of the shelf
 * @property {(id: string|number, mangabakaId: ?number) => Promise<axios.AxiosResponse<any>>} match null: no match
 * @property {(id: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} editMetadata every field, with `locked`
 * @property {(id: string|number, data: {folder: string, ranobedb_id: ?number, original_url: ?string, translation_group: ?string}) => Promise<axios.AxiosResponse<any>>} editPart
 *           a sub-folder, by its name. It answers its group as getBooks() does, without the books, as the next two;
 *           without ranobedb_id the series is the one of the titles of its books
 * @property {(id: string|number, folder: string, mangabakaId: ?number) => Promise<axios.AxiosResponse<any>>} matchPart null: no match
 * @property {(id: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} editPartMetadata as editMetadata(), with `folder`
 * @property {(id: string|number, cover: number) => Promise<axios.AxiosResponse<any>>} chooseCover one of getCovers()
 * @property {(id: string|number, file: File) => Promise<axios.AxiosResponse<any>>} uploadCover
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} resetCover back to the one of a book
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getCovers {covers: [{id, url, label}]} on MangaBaka
 * @property {(q: string) => Promise<axios.AxiosResponse<any>>} searchSeries {results}: novels of MangaBaka
 * @property {(q: string) => Promise<axios.AxiosResponse<any>>} searchRanobeDb {results}: series of RanobeDB
 * @property {() => Promise<axios.AxiosResponse<any>>} getTranslationGroups {translation_groups: string[]}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getRelinkCandidates {candidates: [{id, title,
 *           path, files_count, matches}]}, the folders that a missing shelf can be now; the id is the path
 * @property {(id: string|number, folder: string) => Promise<axios.AxiosResponse<any>>} relink {id}
 * @property {() => Promise<axios.AxiosResponse<any>>} checkReleases queues a check for new volumes of the library, which
 *           the panel in the header then shows; not a second one while it waits or runs
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} delete
 */

/**
 * The notes of the user in every book of the library; the ones of one book are in BooksAPI. The params are {q, color}.
 *
 * @typedef {Object} NotesAPI
 * @property {(params: {q?: string, color?: string, limit: number, offset: number}) => Promise<axios.AxiosResponse<any>>} get
 *           {groups: [{book: {id, title, creator, cover_url}, notes}], notes_count, total_count}
 * @property {(params: {q?: string, color?: string}) => string} exportUrl the Markdown file
 */

/**
 * @typedef {Object} BooksAPI
 * @property {(params: {limit: number, offset: number, q?: string, sort?: string, order?: string, status?: string, shelf?: string, genre?: string, author?: string, series_status?: string, content_rating?: string, licensed?: string}) => Promise<axios.AxiosResponse<any>>} getAll
 *           one page of the library, searched, filtered and sorted on the server: {books, books_count, total_count, missing_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} getNotInShelf every book in no shelf, by first-level folder:
 *           {groups, books_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} findNew {files: [{path, folder, file, size, modified, shelf}]}
 * @property {() => Promise<axios.AxiosResponse<any>>} checkFiles looks for the file of every book and the folder of every
 *           shelf, and saves which ones are missing: {library_available, missing: [ids of the books without file]}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getRelinkCandidates {candidates: [{id, title,
 *           path}]}, the files that a missing book can be now; the id is the one of a book, or the path of a file that is
 *           not registered
 * @property {(id: string|number, target: string|number) => Promise<axios.AxiosResponse<any>>} relink {id}
 * @property {(id: string|number) => string} epubUrl
 * @property {(id: string|number) => string} coverUrl
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} markUnread
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} markRead
 * @property {(id: string|number, position: string, current: number, total: number, fraction: number, update?: boolean, anchor?: ?Object) => Promise<axios.AxiosResponse<any>>} updatePosition
 * @property {(id: string|number) => string} updatePositionUrl
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getMetadata with file_status: available, missing or library_unavailable
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getId with file_status
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getNext the next volume, a book as in getAll(), or null
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} delete
 * @property {(files: string[]) => Promise<axios.AxiosResponse<any>>} add queues the files, by path in the library, which
 *           the panel in the header then shows; to the list of the run that waits or goes on, if any
 * @property {(what: {books?: number[], shelf?: string, replace_locked?: boolean}) => Promise<axios.AxiosResponse<any>>} refreshMetadata
 *           queues some books, a shelf ("none": in no shelf) or, without either, the whole library, in the same way.
 *           replace_locked: also the locked fields of the shelves
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getBookmarks
 * @property {(id: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} addBookmark
 * @property {(id: string|number, bookmarkId: string|number) => Promise<axios.AxiosResponse<any>>} deleteBookmark
 * @property {(id: string|number, bookmarkId: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} editBookmark
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getNotes
 * @property {(id: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} addNote
 * @property {(id: string|number, noteId: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} editNote
 * @property {(id: string|number, noteId: string|number) => Promise<axios.AxiosResponse<any>>} deleteNote
 */

/**
 * The EPUB editor of a book (README §6). Paths are zip entry names ("OEBPS/Text/chapter1.xhtml"); each segment is
 * URL-encoded in the URLs.
 *
 * @typedef {Object} EditorAPI
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} open opens the editor (extracts the book): the state
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} state {book_id, dirty, modified_count, source_changed, package_error, files, without_anchor, ...}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} discard removes the working copy and the session
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} close {closed}: removed only when nothing is left to save
 * @property {(id: string|number, overwrite?: boolean) => Promise<axios.AxiosResponse<any>>} save {state, warnings}; 409 reason source_changed
 * @property {(id: string|number, path: string) => Promise<axios.AxiosResponse<ArrayBuffer>>} readFile the raw bytes; headers.etag
 * @property {(id: string|number, path: string, content: string, etag: string) => Promise<axios.AxiosResponse<any>>} writeFile {etag}; 409 reason etag_mismatch
 * @property {(id: string|number, path: string) => string} fileUrl URL of a file as it is
 * @property {(id: string|number) => string} closeUrl URL of "close", for navigator.sendBeacon() when the page is left
 * @property {(id: string|number, path: string) => string} previewUrl URL of a file for the preview iframe (fonts de-obfuscated)
 */

/**
 * @typedef {Object} BooksBundleAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} [getDashboard] {continue, libraries: {id, name, items}[]}, over
 *           every library
 * @property {() => string} [fmUrl]
 * @property {() => LibrariesAPI} [libraries]
 * @property {() => ShelvesAPI} [shelves]
 * @property {() => NotesAPI} [notes]
 * @property {() => BooksAPI} [books]
 * @property {() => EditorAPI} [editor]
 *
 * @property {() => BooksBundleAPI} [withErrorHandling]
 * @property {(messageData: MessageData) => BooksBundleAPI} [withLoadingMessage]
 */

/**
 * @param {string} apiUrl
 * @param {?number} libraryId the library of every call but libraries() and getDashboard(); null outside the pages of a library
 * @param {{message: Object}} app
 * @returns {BooksBundleAPI}
 */
export default function (apiUrl, libraryId, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.getDashboard = async () => axiosInstance.get('/dashboard');

    api.fmUrl = () => axiosInstance.getUri({ url: `/libraries/${libraryId}/files` });

    api._libraries = createLibrariesApi(axiosInstance);
    api._libraries.ofBook = async (bookId) => axiosInstance.get(`/books/${bookId}/library`);
    api._libraries.ofShelf = async (shelfId) => axiosInstance.get(`/shelves/${shelfId}/library`);

    api._shelves = {};
    api._shelves.get = async () => axiosInstance.get(`/libraries/${libraryId}/shelves`);
    api._shelves.getOne = async (id) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}`);
    api._shelves.getBooks = async (id, withSubShelves = true) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}/books`, { params: { withSubShelves } });
    api._shelves.preview = async (path) => axiosInstance.get(`/libraries/${libraryId}/shelves/preview`, { params: { path } });
    api._shelves.add = async (path, name) => axiosInstance.post(`/libraries/${libraryId}/shelves`, { path, name });
    api._shelves.edit = async (id, data) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}`, data);
    api._shelves.match = async (id, mangabakaId) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/match`, { mangabaka_id: mangabakaId });
    api._shelves.editMetadata = async (id, data) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/metadata`, data);
    api._shelves.editPart = async (id, data) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/part`, data);
    api._shelves.matchPart = async (id, folder, mangabakaId) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/part/match`, { folder, mangabaka_id: mangabakaId });
    api._shelves.editPartMetadata = async (id, data) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/part/metadata`, data);
    api._shelves.getCovers = async (id) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}/covers`);
    api._shelves.chooseCover = async (id, cover) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}/cover`, { cover });
    api._shelves.uploadCover = async (id, file) => axiosInstance.postForm(`/libraries/${libraryId}/shelves/${id}/cover`, { file });
    api._shelves.resetCover = async (id) => axiosInstance.delete(`/libraries/${libraryId}/shelves/${id}/cover`);
    api._shelves.searchSeries = async (q) => axiosInstance.get('/metadata/search', { params: { q } });
    api._shelves.searchRanobeDb = async (q) => axiosInstance.get('/ranobedb/search', { params: { q } });
    api._shelves.getTranslationGroups = async () => axiosInstance.get('/translation-groups');
    api._shelves.getRelinkCandidates = async (id) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}/relink`);
    api._shelves.relink = async (id, target) => axiosInstance.post(`/libraries/${libraryId}/shelves/${id}/relink`, { target });
    api._shelves.checkReleases = async () => axiosInstance.post(`/libraries/${libraryId}/shelves/check-releases`);
    api._shelves.delete = async (id) => axiosInstance.delete(`/libraries/${libraryId}/shelves/${id}`);

    api._notes = {};
    api._notes.get = async (params) => axiosInstance.get(`/libraries/${libraryId}/notes`, { params });
    api._notes.exportUrl = (params) => axiosInstance.getUri({ url: `/libraries/${libraryId}/notes/export`, params });

    api._books = {};
    api._books.getAll = async (params) => axiosInstance.get(`/libraries/${libraryId}/books/all`, { params });
    api._books.getNotInShelf = async () => axiosInstance.get(`/libraries/${libraryId}/books/not-in-shelves`);
    api._books.findNew = async () => axiosInstance.get(`/libraries/${libraryId}/books/find-new`)
    api._books.checkFiles = async () => axiosInstance.post(`/libraries/${libraryId}/books/file-status`);
    api._books.getRelinkCandidates = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/relink`);
    api._books.relink = async (id, target) => axiosInstance.post(`/libraries/${libraryId}/books/${id}/relink`, { target });
    api._books.epubUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/book.epub` });
    api._books.coverUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/cover` });
    api._books.markUnread = async (id) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/mark-unread`);
    api._books.markRead = async (id) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/mark-read`);
    // anchor: {text, prefix, section_href} of the position (utils/textAnchor.js)
    api._books.updatePosition = async (id, position, current, total, fraction, update = true, anchor = null) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/position`, {position, current, total, fraction, update, ...(anchor ?? {})});
    api._books.updatePositionUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/position` });
    api._books.getMetadata = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/metadata`);
    api._books.getId = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}`);
    api._books.getNext = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/next`);
    api._books.delete = async (id) => axiosInstance.delete(`/libraries/${libraryId}/books/${id}`);

    // Bookmarks endpoints
    api._books.getBookmarks = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/bookmarks`);
    api._books.addBookmark = async (id, data) => axiosInstance.post(`/libraries/${libraryId}/books/${id}/bookmarks`, data);
    api._books.deleteBookmark = async (id, bookmarkId) => axiosInstance.delete(`/libraries/${libraryId}/books/${id}/bookmarks/${bookmarkId}`);
    api._books.editBookmark = async (id, bookmarkId, data) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/bookmarks/${bookmarkId}`, data);

    // Notes endpoints
    api._books.getNotes = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/notes`);
    api._books.addNote = async (id, data) => axiosInstance.post(`/libraries/${libraryId}/books/${id}/notes`, data);
    api._books.editNote = async (id, noteId, data) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/notes/${noteId}`, data);
    api._books.deleteNote = async (id, noteId) => axiosInstance.delete(`/libraries/${libraryId}/books/${id}/notes/${noteId}`);

    // The server reads the metadata and the cover from the files: nothing is downloaded here
    api._books.add = async (files) => axiosInstance.post(`/libraries/${libraryId}/books`, { files });
    api._books.refreshMetadata = async (what) => axiosInstance.post(`/libraries/${libraryId}/metadata/refresh`, what);

    // EPUB editor: each segment of a path is encoded, the slashes stay
    const editorUrl = (id) => `/libraries/${libraryId}/books/${id}/editor`;
    const encodePath = (path) => path.split('/').map(encodeURIComponent).join('/');
    api._editor = {};
    api._editor.open = async (id) => axiosInstance.post(editorUrl(id));
    api._editor.state = async (id) => axiosInstance.get(editorUrl(id));
    api._editor.discard = async (id) => axiosInstance.delete(editorUrl(id));
    api._editor.close = async (id) => axiosInstance.post(`${editorUrl(id)}/close`);
    api._editor.save = async (id, overwrite = false) => axiosInstance.post(`${editorUrl(id)}/save`, { overwrite });
    api._editor.readFile = async (id, path) => axiosInstance.get(`${editorUrl(id)}/files/${encodePath(path)}`, { responseType: 'arraybuffer' });
    api._editor.writeFile = async (id, path, content, etag) => axiosInstance.put(
        `${editorUrl(id)}/files/${encodePath(path)}`,
        { content },
        { headers: { 'If-Match': `"${etag}"` } },
    );
    api._editor.fileUrl = (id, path) => axiosInstance.getUri({ url: `${editorUrl(id)}/files/${encodePath(path)}` });
    api._editor.closeUrl = (id) => axiosInstance.getUri({ url: `${editorUrl(id)}/close` });
    api._editor.previewUrl = (id, path) => axiosInstance.getUri({ url: `${editorUrl(id)}/preview/${encodePath(path)}` });
    // The tools of the editor (README §6.8) call their own routes under /editor through this one: path is what
    // follows /editor ("/problems"), already encoded (encodePath() for a file's path)
    api._editor.request = async (id, method, path, data = undefined, config = {}) => axiosInstance.request({ ...config, method, url: `${editorUrl(id)}${path}`, data });
    api._editor.encodePath = encodePath;

    return {
        ...api,
        libraries: () => api._libraries,
        shelves: () => api._shelves,
        notes: () => api._notes,
        books: () => api._books,
        editor: () => api._editor,
        withErrorHandling: () => createProxy(
            api,
            (promiseFn) => withErrorHandling(promiseFn, message)
        ),
        withLoadingMessage: (messageData) => createProxy(
            api,
            (promiseFn) => withLoadingMessage(promiseFn, message, messageData)
        ),
    };
};
