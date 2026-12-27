import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * The libraries themselves: the only calls that need no library.
 *
 * @typedef {Object} LibrariesAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} getAll [{id, name, books_count, shelves_count, base_path?}], by
 *           name; base_path only for the books admins
 * @property {() => Promise<axios.AxiosResponse<any>>} manage {libraries, unavailable, roots, ignored_roots, folders}
 *           (books admins, like the four below)
 * @property {(folder: string) => Promise<axios.AxiosResponse<any>>} folders {folders: [{path, contains_library}]}: the
 *           folders of the server right inside one, for a new library
 * @property {(name: string, folder: string) => Promise<axios.AxiosResponse<any>>} add {id}
 * @property {(id: string|number, name: string) => Promise<axios.AxiosResponse<any>>} rename
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} delete 409 while it has books or shelves
 * @property {(bookId: string|number) => Promise<axios.AxiosResponse<any>>} ofBook {library_id}
 * @property {(shelfId: string|number) => Promise<axios.AxiosResponse<any>>} ofShelf {library_id}
 */

/**
 * @typedef {Object} ShelvesAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} get {shelves: ShelfSummary[], not_in_shelves: ShelfSummary,
 *           upcoming_volumes: [{title, date, shelf: {id, name}}], release_check: ?ReleaseCheck}
 * @property {(id: string|number, withSubShelves?: boolean) => Promise<axios.AxiosResponse<any>>} getBooks {shelf, groups, books_count}
 * @property {(path: string) => Promise<axios.AxiosResponse<any>>} preview what a shelf on a folder would hold:
 *           {path, name, name_available, books: [{id, title, url, cover_url, shelf}], unregistered_count}
 * @property {(path:string, name: string) => Promise<axios.AxiosResponse<any>>} add
 * @property {(id: string|number, name: string, ranobedbId: ?number) => Promise<axios.AxiosResponse<any>>} edit null: the
 *           series is found by the name of the shelf
 * @property {() => Promise<axios.AxiosResponse<any>>} checkReleases queues a check for new volumes of the library: the
 *           ReleaseCheck (useReleaseCheck.js), the one already waiting or running if any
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
 * @property {(params: {limit: number, offset: number, q?: string, sort?: string, order?: string, status?: string, shelf?: string}) => Promise<axios.AxiosResponse<any>>} getAll
 *           one page of the library, searched, filtered and sorted on the server: {books, books_count, total_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} getNotInShelf every book in no shelf, by first-level folder:
 *           {groups, books_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} findNew {files: [{path, folder, file, size, modified, shelf}]}
 * @property {() => Promise<axios.AxiosResponse<any>>} fileStatus {library_available, missing: [ids of the books without file]}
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
 * @property {(url: string) => Promise<axios.AxiosResponse<any>>} create
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} recreate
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
 * @param {?number} libraryId the library of every call but libraries(); null outside the pages of a library
 * @param {{message: Object}} app
 * @returns {BooksBundleAPI}
 */
export default function (apiUrl, libraryId, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.fmUrl = () => axiosInstance.getUri({ url: `/libraries/${libraryId}/files` });

    api._libraries = {};
    api._libraries.getAll = async () => axiosInstance.get('/libraries');
    api._libraries.manage = async () => axiosInstance.get('/libraries/manage');
    api._libraries.folders = async (folder) => axiosInstance.get('/libraries/folders', { params: { folder } });
    api._libraries.add = async (name, folder) => axiosInstance.post('/libraries', { name, folder });
    api._libraries.rename = async (id, name) => axiosInstance.put(`/libraries/${id}`, { name });
    api._libraries.delete = async (id) => axiosInstance.delete(`/libraries/${id}`);
    api._libraries.ofBook = async (bookId) => axiosInstance.get(`/books/${bookId}/library`);
    api._libraries.ofShelf = async (shelfId) => axiosInstance.get(`/shelves/${shelfId}/library`);

    api._shelves = {};
    api._shelves.get = async () => axiosInstance.get(`/libraries/${libraryId}/shelves`);
    api._shelves.getBooks = async (id, withSubShelves = true) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}/books`, { params: { withSubShelves } });
    api._shelves.preview = async (path) => axiosInstance.get(`/libraries/${libraryId}/shelves/preview`, { params: { path } });
    api._shelves.add = async (path, name) => axiosInstance.post(`/libraries/${libraryId}/shelves`, { path, name });
    api._shelves.edit = async (id, name, ranobedbId) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}`, { name, ranobedb_id: ranobedbId });
    api._shelves.checkReleases = async () => axiosInstance.post(`/libraries/${libraryId}/shelves/check-releases`);
    api._shelves.delete = async (id) => axiosInstance.delete(`/libraries/${libraryId}/shelves/${id}`);

    api._notes = {};
    api._notes.get = async (params) => axiosInstance.get(`/libraries/${libraryId}/notes`, { params });
    api._notes.exportUrl = (params) => axiosInstance.getUri({ url: `/libraries/${libraryId}/notes/export`, params });

    api._books = {};
    api._books.getAll = async (params) => axiosInstance.get(`/libraries/${libraryId}/books/all`, { params });
    api._books.getNotInShelf = async () => axiosInstance.get(`/libraries/${libraryId}/books/not-in-shelves`);
    api._books.findNew = async () => axiosInstance.get(`/libraries/${libraryId}/books/find-new`)
    api._books.fileStatus = async () => axiosInstance.get(`/libraries/${libraryId}/books/file-status`);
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

    // The server reads the metadata and the cover from the file: nothing is downloaded here
    api._books.create = async (url) => axiosInstance.post(`/libraries/${libraryId}/books`, { url });
    api._books.recreate = async (id) => axiosInstance.put(`/libraries/${libraryId}/books/${id}`);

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
