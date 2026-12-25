import axios from "axios";
import React from "react";

/**
 * @typedef {Object} FileManagerContext
 * @property {FileManagerAPI} [api]
 * @property {Object|null} [info]
 * @property {(data: Object|null) => void} [setInfo]
 * @property {{id: string, key: string, title: string, type: string}} [selectedFolder] the open folder, the one of the
 *           address of the page (useFolderAddress)
 * @property {(folder: {id: string}) => void} [setSelectedFolder] opens a folder: a new entry in the browser's history
 * @property {?{id: ?string}} [linkedFile] the file the address asked for, once it was looked for (id null: not there)
 * @property {(entry: Object) => string} [linkTo] the absolute address of a file or a folder (useCopyLink)
 * @property {string|null} [selectedFile]
 * @property {(key: string|null) => void} [setSelectedFile]
 * @property {import("@CoreBundle/components/file-manager/files/clipboard").FileClipboard|null} [clipboard]
 * @property {(data: Object|null) => void} [setClipboard]
 * @property {(id: string, renamed?: Object|null) => void} [entryChanged] every action that deletes (no `renamed`) or
 *           renames a file or a folder calls it, so that the clipboard and the address never hold a path that is gone
 * @property {Array.<Object>} [folders]
 * @property {() => Promise<axios.AxiosResponse<any>>} [reloadFolders]
 * @property {Array.<Object>} [files]
 * @property {() => Promise<?Array.<Object>>} [reloadFiles] loads the open folder again (the one open when it is called):
 *           resolves to its files, or to null when they could not be loaded or a newer request took their place
 * @property {boolean} [filesLoading]
 * @property {boolean} [treeDrawerOpen]
 * @property {(data: boolean) => void} [setTreeDrawerOpen]
 * @property {boolean} [showTree]
 * @property {(data: boolean | ((prev: boolean) => boolean)) => void} [setShowTree]
 * @property {boolean} [showPreview]
 * @property {(data: boolean) => void} [setShowPreview]
 * @property {boolean} [readOnly]
 * @property {(action: import("@CoreBundle/components/selection/useBulkAction").BulkAction) => void} [runBulkAction] the
 *           dialog of an action on many files (useFileActions)
 */

/**
 * Create a context typed as API.
 * The initial value is cast to `any` because React requires a default,
 * but the real value will be provided by the Provider at runtime.
 *
 * @type {React.Context<FileManagerContext>}
 */
export const FileManagerContext = React.createContext({});
FileManagerContext.displayName = 'FileManagerContext';

/**
 * Custom hook to access the backend API context.
 * This ensures that the returned value is correctly typed as API.
 *
 * @returns {FileManagerContext} The backend API object with all methods
 */
export function useFileManager() {
    const ctx = React.useContext(FileManagerContext);
    if (!ctx) {
        throw new Error("useFileManager must be used inside <FileManager>");
    }
    return ctx;
}

/**
 * Export the Provider so that the API can be injected
 * into the component tree at the top level
 */
export default FileManagerContext.Provider;