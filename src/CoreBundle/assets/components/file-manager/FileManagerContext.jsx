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
 * @property {(folder: Object, fileName?: ?string) => Object} [addressOf] where a link of the page to a folder goes
 * @property {(entry: Object) => void} [openFolderOf] opens the folder a file is in, with the file highlighted
 * @property {(file: Object) => void} [showFile] opens the folder a file is in, with the file highlighted and in the preview
 * @property {?string} [query] the text being searched, null without one
 * @property {number[]} [tagFilter] the ids of the tags being searched
 * @property {boolean} [searching] whether the results of a search are shown, in place of the tree and the table
 * @property {boolean} [searchInFolder] whether only in the open folder
 * @property {(changes: {query?: ?string, tags?: number[], inFolder?: boolean}) => void} [search] starts a search or changes
 *           the one that there is
 * @property {() => void} [closeSearch]
 * @property {import("@CoreBundle/components/file-manager/search/useFileSearch").FileSearch} [searchResults]
 * @property {string|null} [selectedFile]
 * @property {(key: string|null) => void} [setSelectedFile]
 * @property {import("@CoreBundle/components/file-manager/files/clipboard").FileClipboard|null} [clipboard]
 * @property {(data: Object|null) => void} [setClipboard]
 * @property {(id: string, renamed?: Object|null) => void} [entryChanged] every action that deletes (no `renamed`) or
 *           renames a file or a folder calls it, so that the clipboard, the results of the search and the address never
 *           hold a path that is gone
 * @property {Array.<Object>} [folders]
 * @property {() => Promise<axios.AxiosResponse<any>>} [reloadFolders]
 * @property {Array.<Object>} [files]
 * @property {(options?: {quiet?: boolean}) => Promise<?Array.<Object>>} [reloadFiles] loads the open folder again (the one
 *           open when it is called): resolves to its files, or to null when they could not be loaded or a newer request
 *           took their place. With `quiet` the table keeps its rows meanwhile. During a search it only marks them as old:
 *           they are loaded when the folder is shown again
 * @property {boolean} [filesLoading]
 * @property {import("@CoreBundle/components/file-manager/playback/usePositions").Positions} [positions] where the user
 *           left the videos of the open folder
 * @property {import("@CoreBundle/components/file-manager/tags/fileTags").FileTag[]} [tags] all the tags of the file manager
 * @property {(tags: Object[]) => void} [setTags]
 * @property {() => void} [reloadTags]
 * @property {(entries: Object[], change: {add: string[], remove: number[]}) => Promise<void>} [changeTags] names to add and
 *           ids to take off, on every place that shows the entries. It shows the error itself when it fails
 * @property {(entries: Object[]) => void} [editTags] opens the drawer with the tags of the entries
 * @property {() => void} [manageTags] opens the drawer with all the tags
 * @property {boolean} [treeDrawerOpen]
 * @property {(data: boolean) => void} [setTreeDrawerOpen]
 * @property {boolean} [showTree]
 * @property {(data: boolean | ((prev: boolean) => boolean)) => void} [setShowTree]
 * @property {boolean} [showPreview]
 * @property {(data: boolean) => void} [setShowPreview]
 * @property {"list"|"grid"} [view] how the files are shown (useFilesView)
 * @property {(view: "list"|"grid") => void} [setView]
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