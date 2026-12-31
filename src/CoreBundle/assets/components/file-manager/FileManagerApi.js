import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * @typedef {Object} MessageData
 * @property {string} key - Unique identifier for the message (used by AntD `message`)
 * @property {string} loadingContent - Text to display while the operation is loading
 * @property {string} successContent - Text to display when the operation succeeds
 * @property {string} [errorContent] - Optional text to display if the operation fails
 * @property {number} [duration=2.5] - Duration (in seconds) for success/error messages. Defaults to 2.5
 */

/**
 * @typedef {Object} FileManagerAPI
 * @property {(id?: string) => Promise<axios.AxiosResponse<any>>} fmInfo with the space of the disk of the folder `id`
 * @property {(id?: string|number, depth?: int, ignoreLastLevelLeaves?: boolean) => Promise<axios.AxiosResponse<any>>} fmFolders
 * @property {(id?: string|number) => Promise<axios.AxiosResponse<any>>} fmFiles
 * @property {(id: string, q: ?string, tags: number[], signal?: AbortSignal) => Promise<axios.AxiosResponse<any>>} fmSearch
 *           below a folder, a text, some tags or both: {entries, total, truncated, incomplete, missing}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} fmMeta
 * @property {(id: string|number, download?: boolean) => Promise<axios.AxiosResponse<any>>} fmDirect
 * @property {(id: string|number, download?: boolean) => Promise<axios.AxiosResponse<any>>} fmDirectHead
 * @property {(id: string|number, download?: boolean) => string} fmDirectUrl
 * @property {(file: {id: string, size: number, date: number}) => string} fmThumbnailUrl of an image or a video, as the
 *           server lists it: a file that changes has a new address, so the browser can keep the picture
 * @property {(id: string|number, name: string|number) => Promise<axios.AxiosResponse<any>>} fmMakeFile
 * @property {(id: string|number, name: string|number) => Promise<axios.AxiosResponse<any>>} fmMakeFolder
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} fmDeleteFile
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} fmDeleteFolder
 * @property {(id: string|number, name: string|number) => Promise<axios.AxiosResponse<any>>} fmRenameFile
 * @property {(id: string|number, name: string|number) => Promise<axios.AxiosResponse<any>>} fmRenameFolder
 * @property {(action: 'copy'|'move', files: string[], to: string) => Promise<axios.AxiosResponse<any>>} fmPaste files into a
 *           folder: {moved: [{id, file}], refused: [{id, reason}], queued}, the worker does what is `queued`
 * @property {(id: string) => Promise<axios.AxiosResponse<any>>} fmExtract a .zip file next to it: the worker does it
 * @property {(id: string, data: {file: Blob, original_path: string}, config?: axios.AxiosRequestConfig) => Promise<axios.AxiosResponse<any>>} fmUpload
 *           a whole file into the folder `id`
 * @property {(id: string, data: {file: Blob, original_path: string, upload: string, offset: number, size: number}, config?: axios.AxiosRequestConfig) => Promise<axios.AxiosResponse<any>>} fmUploadPart
 *           a part of a large file (uploadFile)
 * @property {(id: string, data: {original_path: string, upload: string}) => Promise<axios.AxiosResponse<any>>} fmUploadCancel
 * @property {(size?: string, type?: string, name?: string) => string} fmIconUrl
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} fmDownload
 * @property {(id: string|number) => Promise<axios.AxiosResponse<string>>} fmTextGet
 * @property {(id: string|number, content: string) => Promise<axios.AxiosResponse<any>>} fmTextPost
 * @property {(id: string) => Promise<axios.AxiosResponse<any>>} fmPosition where the user left a video: {position, duration}
 * @property {(id: string) => Promise<axios.AxiosResponse<any>>} fmPositions of the files of a folder: [{id, position, duration}]
 * @property {() => Promise<axios.AxiosResponse<any>>} fmRecent the files the user opened last, the newest first: entries
 *           with position, duration and opened_at
 * @property {(id: string) => Promise<axios.AxiosResponse<any>>} fmAddRecent
 * @property {(id: string) => Promise<axios.AxiosResponse<any>>} fmRemoveRecent its position goes too
 * @property {() => Promise<axios.AxiosResponse<any>>} fmClearRecent
 * @property {(id: string, position: number, duration: number) => Promise<Response>} fmSavePosition also while the page is
 *           being closed
 *
 * @property {() => Promise<axios.AxiosResponse<any>>} fmTags all the tags, by name: [{id, name, color, count}]
 * @property {(files: string[], change: {add?: string[], remove?: number[]}) => Promise<axios.AxiosResponse<any>>} fmChangeTags
 *           names of tags to add to the files and folders, and ids of tags to take off them:
 *           {tags: [all of them], files: [{key, tags}]}
 * @property {(tag: number, change: {name: string, color: string}) => Promise<axios.AxiosResponse<any>>} fmEditTag answers with
 *           all the tags, as fmDeleteTag does
 * @property {(tag: number) => Promise<axios.AxiosResponse<any>>} fmDeleteTag
 *
 * @property {() => FileManagerAPI} [withErrorHandling]
 * @property {(messageData: MessageData) => FileManagerAPI} [withLoadingMessage]
 */

/** @type {FileManagerAPI} */
export default function (apiUrl, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.fmInfo = async (id = '/') => axiosInstance.get(`/info`, { params: { id } });
    api.fmFolders = async (id = '/', depth = -1, ignoreLastLevelLeaves = false) => axiosInstance.get(`/folders`, { params: { id, depth, ignoreLastLevelLeaves } });
    api.fmFiles = async (id = '/') => axiosInstance.get(`/files`, { params: { id } });
    api.fmSearch = async (id, q, tags, signal) => axiosInstance.get(`/search`, { params: { id, q, tags: tags.join() || null }, signal });
    api.fmMeta = async (id) => axiosInstance.get(`/meta`, { params: { id } });
    api.fmDirect = async (id, download = false) => axiosInstance.get(`/direct`, { params: { id, download } });
    api.fmDirectHead = async (id, download = false) => axiosInstance.head(`/direct`, { params: { id, download } });
    api.fmDirectUrl = (id, download = false) => axiosInstance.getUri({ url: `/direct`, params: { id, download } });
    api.fmThumbnailUrl = ({ id, size, date }) => axiosInstance.getUri({ url: `/thumbnail`, params: { id, v: `${date}-${size}` } });
    api.fmMakeFile = async (id, name) => axiosInstance.post(`/make-file`, { id, name });
    api.fmMakeFolder = async (id, name) => axiosInstance.post(`/make-folder`, { id, name });
    api.fmDeleteFile = async (id) => axiosInstance.post(`/delete-file`, { id });
    api.fmDeleteFolder = async (id) => axiosInstance.post(`/delete-folder`, { id });
    api.fmRenameFile = async (id, name) => axiosInstance.post(`/rename-file`, { id, name });
    api.fmRenameFolder = async (id, name) => axiosInstance.post(`/rename-folder`, { id, name });
    api.fmPaste = async (action, files, to) => axiosInstance.post(`/paste`, { action, files, to });
    api.fmExtract = async (id) => axiosInstance.post(`/extract`, { id });
    api.fmUpload = async (id, data, config) => axiosInstance.postForm(`/upload`, data, { params: { id }, ...config });
    api.fmUploadPart = async (id, data, config) => axiosInstance.postForm(`/upload-part`, data, { params: { id }, ...config });
    api.fmUploadCancel = async (id, data) => axiosInstance.post(`/upload-cancel`, data, { params: { id } });
    api.fmIconUrl = (size = 'big', type = 'none', name = undefined) => axiosInstance.getUri({ url: `/icons/${size}/${type}/${name}.svg` });
    api.fmDownload = (id) => api.fmDirectHead(id, true).then(
        res => {
            const disposition = res.headers.get("Content-Disposition");
            let filename = "file";
            if (disposition && disposition.includes("filename=")) {
                filename = disposition.match(/filename="?([^"]+)"?/)[1];
            }
            const link = document.createElement('a');
            link.href = api.fmDirectUrl(id, true);
            link.download = filename;
            link.click();
            link.remove();
        },
    );
    api.fmTextGet = async (id) => axiosInstance.get(`/text`, { params: { id }, responseType: 'text' });
    api.fmTextPost = async (id, content) => axiosInstance.post(`/text`, { id, content });
    api.fmPosition = async (id) => axiosInstance.get(`/position`, { params: { id } });
    api.fmPositions = async (id) => axiosInstance.get(`/positions`, { params: { id } });
    api.fmRecent = async () => axiosInstance.get(`/recent`);
    api.fmAddRecent = async (id) => axiosInstance.post(`/recent`, { id });
    api.fmRemoveRecent = async (id) => axiosInstance.post(`/recent/remove`, { id });
    api.fmClearRecent = async () => axiosInstance.post(`/recent/clear`);
    api.fmTags = async () => axiosInstance.get(`/tags`);
    api.fmChangeTags = async (files, change) => axiosInstance.post(`/tags/change`, { files, ...change });
    api.fmEditTag = async (tag, change) => axiosInstance.post(`/tags/edit`, { tag, ...change });
    api.fmDeleteTag = async (tag) => axiosInstance.post(`/tags/delete`, { tag });
    // fetch() and not axios, for keepalive: the request goes on when the page is closed
    api.fmSavePosition = async (id, position, duration) => fetch(axiosInstance.getUri({ url: `/position` }), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, position, duration }),
        keepalive: true,
    });

    return {
        ...api,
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
