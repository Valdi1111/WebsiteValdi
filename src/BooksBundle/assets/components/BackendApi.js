import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * @typedef {Object} LibrariesAPI
 */

/**
 * @typedef {Object} ShelvesAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} get {shelves: ShelfSummary[], not_in_shelves: ShelfSummary}
 * @property {(id: string|number, withSubShelves?: boolean) => Promise<axios.AxiosResponse<any>>} getBooks {shelf, groups, books_count}
 * @property {(path:string, name: string) => Promise<axios.AxiosResponse<any>>} add
 * @property {(id: string|number, name: string) => Promise<axios.AxiosResponse<any>>} edit
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} delete
 */

/**
 * @typedef {Object} BooksAPI
 * @property {(params: {limit: number, offset: number, q?: string, sort?: string, order?: string, status?: string, shelf?: string}) => Promise<axios.AxiosResponse<any>>} getAll
 *           one page of the library, searched, filtered and sorted on the server: {books, books_count, total_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} getNotInShelf every book in no shelf, by first-level folder:
 *           {groups, books_count}
 * @property {() => Promise<axios.AxiosResponse<any>>} findNew {files: [{path, folder, file, size, modified, shelf}]}
 * @property {(id: string|number) => string} epubUrl
 * @property {(id: string|number) => string} coverUrl
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} markUnread
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} markRead
 * @property {(id: string|number, position: string, current: number, total: number, fraction: number, update?: boolean, anchor?: ?Object) => Promise<axios.AxiosResponse<any>>} updatePosition
 * @property {(id: string|number) => string} updatePositionUrl
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getMetadata
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getId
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
 * @typedef {Object} BooksBundleAPI
 * @property {() => string} [fmUrl]
 * @property {(path: string) => string} [epubUrl]
 * @property {() => LibrariesAPI} [libraries]
 * @property {() => ShelvesAPI} [shelves]
 * @property {() => BooksAPI} [books]
 *
 * @property {() => BooksBundleAPI} [withErrorHandling]
 * @property {(messageData: MessageData) => BooksBundleAPI} [withLoadingMessage]
 */

/** @type {BooksBundleAPI} */
export default function (apiUrl, libraryId, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.fmUrl = () => axiosInstance.getUri({ url: `/libraries/${libraryId}/files` });
    api.epubUrl = (url) => axiosInstance.getUri({ url: `/libraries/${libraryId}/epub${url}` });

    api._shelves = {};
    api._shelves.get = async () => axiosInstance.get(`/libraries/${libraryId}/shelves`);
    api._shelves.getBooks = async (id, withSubShelves = true) => axiosInstance.get(`/libraries/${libraryId}/shelves/${id}/books`, { params: { withSubShelves } });
    api._shelves.add = async (path, name) => axiosInstance.post(`/libraries/${libraryId}/shelves`, { path, name });
    api._shelves.edit = async (id, name) => axiosInstance.put(`/libraries/${libraryId}/shelves/${id}`, { name });
    api._shelves.delete = async (id) => axiosInstance.delete(`/libraries/${libraryId}/shelves/${id}`);

    api._books = {};
    api._books.getAll = async (params) => axiosInstance.get(`/libraries/${libraryId}/books/all`, { params });
    api._books.getNotInShelf = async () => axiosInstance.get(`/libraries/${libraryId}/books/not-in-shelves`);
    api._books.findNew = async () => axiosInstance.get(`/libraries/${libraryId}/books/find-new`)
    api._books.epubUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/book.epub` });
    api._books.coverUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/cover` });
    api._books.markUnread = async (id) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/mark-unread`);
    api._books.markRead = async (id) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/mark-read`);
    // anchor: {text, prefix, section_href} of the position (utils/textAnchor.js)
    api._books.updatePosition = async (id, position, current, total, fraction, update = true, anchor = null) => axiosInstance.put(`/libraries/${libraryId}/books/${id}/position`, {position, current, total, fraction, update, ...(anchor ?? {})});
    api._books.updatePositionUrl = (id) => axiosInstance.getUri({ url: `/libraries/${libraryId}/books/${id}/position` });
    api._books.getMetadata = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}/metadata`);
    api._books.getId = async (id) => axiosInstance.get(`/libraries/${libraryId}/books/${id}`);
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

    return {
        ...api,
        shelves: () => api._shelves,
        books: () => api._books,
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
