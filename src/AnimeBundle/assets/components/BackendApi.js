import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * @typedef {Object} TrackerMediaAPI
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} animeTitle
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} mangaTitle
 */

/**
 * @typedef {Object} DownloadsAPI
 * @property {(params: Object) => Promise<axios.AxiosResponse<any>>} table
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(data: Object) => Promise<axios.AxiosResponse<any>>} add
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} retry
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} switchProvider
 */

/**
 * @typedef {Object} ListAnimeSearchResult an anime of a tracker's cached list, with its season folder if it has one
 * @property {number} id
 * @property {string} title
 * @property {string} title_en English title ("" when the tracker has none)
 * @property {string} media_type tv, movie, ova, ona, special, tv_special...
 * @property {number} num_episodes
 * @property {?string} folder folder of its season folder, null when it has none
 * @property {?number} episode_offset offset of its season folder, null when it has none
 */

/**
 * @typedef {Object} ListAnimeAPI
 * @property {(tracker: string, params: Object) => Promise<axios.AxiosResponse<any>>} table
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(tracker: string) => Promise<axios.AxiosResponse<any>>} refresh
 * @property {(tracker: string, q: string) => Promise<axios.AxiosResponse<{results: ListAnimeSearchResult[]}>>} search
 *           anime of the tracker's cached list whose title or English title contains q (case-insensitive), or whose
 *           id is q when q is all digits; at most 20, ordered by title. An empty q answers no result.
 */

/**
 * @typedef {Object} ListMangaAPI
 * @property {(tracker: string, params: Object) => Promise<axios.AxiosResponse<any>>} table
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(tracker: string) => Promise<axios.AxiosResponse<any>>} refresh
 */

/**
 * @typedef {Object} ReorganizationIssue
 * @property {string} code
 * @property {string} message
 */

/**
 * @typedef {Object} ReorganizationFile one file on disk of a download (the episode, or a ".part"/".ytdl" of it)
 * @property {string} source_folder
 * @property {string} source_name
 * @property {string} target_folder
 * @property {string} target_name
 * @property {number} size bytes
 */

/**
 * @typedef {Object} ReorganizationRow what happens to one download
 * @property {number} download_id
 * @property {?string} state download state
 * @property {?string} provider
 * @property {?string} original_episode episode on the provider page (a string: "07", "12-13"...)
 * @property {?string} current_episode
 * @property {?string} target_episode
 * @property {?string} current_folder
 * @property {?string} current_file
 * @property {string} target_folder
 * @property {?string} target_file
 * @property {'present'|'partial'|'missing'|'no_file'|'running'} source_status
 * @property {'none'|'move'|'rename'|'move_rename'|'db_only'} action
 * @property {ReorganizationFile[]} files
 * @property {ReorganizationIssue[]} errors
 * @property {ReorganizationIssue[]} warnings
 */

/**
 * @typedef {Object} ReorganizationPlan preview (or executed plan) of a season folder operation
 * @property {{kind: 'create'|'edit'|'delete_keep'|'delete_temp', tracker: string, tracker_id: number, folder: ?string, offset: ?number, plexmatch_title: ?string, plexmatch_replace: boolean}} request
 *           folder and offset are null for deletes; plexmatch_title is the title written (null: nothing written)
 * @property {?{folder: ?string, offset: ?number}} current the association as it is now (null when it does not exist)
 * @property {string} fingerprint sent back to execute exactly this preview
 * @property {boolean} can_apply false while there is any blocking error
 * @property {{downloads: number, files: number, errors: number, warnings: number, none: number, move: number, rename: number, move_rename: number, db_only: number}} summary
 * @property {ReorganizationIssue[]} errors errors not tied to one download
 * @property {ReorganizationIssue[]} warnings warnings not tied to one download
 * @property {ReorganizationRow[]} rows one per download of the anime
 * @property {?{folder: string, path: string, action: 'create'|'keep'|'replace'|'skip'|'unavailable', existing: ?string, proposed: ?string, reason: ?string}} plexmatch
 *           the ".plexmatch" of the series folder (null for deletes)
 * @property {?{tracker: string, chain: {id: number, title: string, format: ?string, start_date: ?string, url: string}[], chosen_id: ?number, title: ?string, source: 'association'|'chain'|'none', error: ?string}} [season_one]
 *           season 1 suggested for the ".plexmatch" (previews only, while writing is on)
 */

/**
 * Create/edit bodies: {id (create only), folder, episode_offset, plexmatch_write, plexmatch_title, plexmatch_replace},
 * plus "fingerprint" of the preview to execute.
 * Delete bodies: {mode: 'keep'|'temp'}, plus "fingerprint" to execute.
 * Previews and executions answer a ReorganizationPlan. An execution answers 409 {detail, preview} when the library
 * changed since the preview or the plan has errors, 409 {detail} when the library is busy or an operation waits for
 * its recovery, 500 {detail} when moving failed.
 *
 * @typedef {Object} SeasonFoldersAPI
 * @property {(tracker: string, params: Object) => Promise<axios.AxiosResponse<any>>} table
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 *           the season folder of an anime ({id, tracker, folder, episode_offset, created}); 404 when it has none
 * @property {(tracker: string, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} preview
 * @property {(tracker: string, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} add
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} editPreview
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} edit
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} deletePreview
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} delete
 */

/**
 * @typedef {Object} SeasonFolderOperation a season folder operation of the journal
 * @property {number} id
 * @property {'create'|'edit'|'delete_keep'|'delete_temp'} kind
 * @property {string} tracker
 * @property {number} tracker_id
 * @property {'prepared'|'db_saved'|'done'|'rolled_back'|'abandoned'} state prepared: undone by the recovery; db_saved: completed; abandoned: given up by hand
 * @property {string} created
 * @property {?string} finished
 * @property {?string} error
 * @property {number} files number of files of the operation
 */

/**
 * @typedef {Object} SeasonFolderOperationsAPI
 * @property {() => Promise<axios.AxiosResponse<{pending: ?SeasonFolderOperation}>>} pending
 *           the operation left half done, if any
 * @property {() => Promise<axios.AxiosResponse<{operation: ?SeasonFolderOperation, problems: string[]}>>} recover
 *           completes or undoes it (admin)
 */

/**
 * @typedef {'moved'|'file_missing'|'folder_missing'|'partial'|'association_differs'|'records_stale'|'misaligned'|'duplicate'|'blocking_file'} LibraryCheckClass
 *           what is wrong with a download record (the keys of LibraryCheckReport.counts)
 */

/**
 * @typedef {Object} LibraryCheckCandidate a file on disk that could be the file of a record
 * @property {string} folder
 * @property {string} file
 * @property {number} offset the offset that turns the provider name of the record into this name
 * @property {number} size bytes
 * @property {string} mtime ISO date of the last change of the file
 * @property {boolean} proposed explained by the relink proposal of the series
 */

/**
 * @typedef {Object} LibraryCheckRecord a download record with at least one issue
 * @property {number} id
 * @property {string} state download state
 * @property {string} provider
 * @property {?string} folder
 * @property {?string} file
 * @property {?string} episode
 * @property {?string} original_episode episode on the provider page
 * @property {?string} original_file file name given by the provider
 * @property {'present'|'partial'|'missing'} file_status
 * @property {boolean} folder_exists
 * @property {{class: LibraryCheckClass, message: string}[]} issues one or more, with the reason
 * @property {?{folder: string, file: string, episode: string}} expected where the record should be (null when not relevant)
 * @property {LibraryCheckCandidate[]} candidates
 * @property {number[]} duplicate_of ids of the other records on the same file (class duplicate)
 * @property {?{folder: string, file: string, association: 'current'|'proposed'}} blocking class blocking_file: the
 *           file with no record at the name the reorganization would compute with that association
 */

/**
 * @typedef {Object} LibraryCheckSeries the records of one anime (trigger tracker + id) or, without a trigger tracker,
 *           of one provider anime page; only series with at least one class or note are reported
 * @property {string} key unique key
 * @property {?string} tracker null for downloads without a trigger tracker
 * @property {?number} tracker_id
 * @property {?string} provider set only when tracker is null
 * @property {?string} anime_page set only when tracker is null: the provider anime page URL
 * @property {string} title
 * @property {boolean} in_list whether the anime is in the cached list of the tracker
 * @property {?{folder: string, offset: number}} season_folder the current season folder, null when none
 * @property {LibraryCheckClass[]} classes distinct classes of its records
 * @property {?{proposal: ?{folder: string, offset: number, explained: number, missing: number}, alternatives: {folder: string, offset: number, explained: number}[]}} relink
 *           null when no record has candidates; proposal is null on a tie (alternatives lists the tied pairs) or
 *           on weak evidence (alternatives is empty)
 * @property {?{kind: 'association_differs'|'records_stale', folder: string, offset: number, create: boolean, files_to_move: number, records: number}} association
 *           the season folder that explains the present files, null when the series is aligned with its own
 * @property {({type: 'episode_numbers', offset: number, message: string}|{type: 'unowned_files', folder: string, count: number, names: string[]})[]} notes
 *           informative, not counted as problems (names: at most 20)
 * @property {LibraryCheckRecord[]} records only the records with at least one issue, ordered by id
 */

/**
 * @typedef {Object} LibraryCheckReport
 * @property {'ok'|'library_unreachable'|'operation_pending'} status
 * @property {?string} message explanation when status is not "ok" (then series is empty and counts are 0)
 * @property {string} checked_at ISO date
 * @property {number} duration_ms
 * @property {{folders: number, files: number, unowned_videos: number}} library what was read on disk
 * @property {number} downloads download records examined
 * @property {number} series_total series examined
 * @property {Object<LibraryCheckClass, number>} counts number of records per class (every class always present)
 * @property {LibraryCheckSeries[]} series sorted by title
 */

/**
 * @typedef {Object} LibraryCheckAPI
 * @property {() => Promise<axios.AxiosResponse<LibraryCheckReport>>} run
 *           compares the download records with the files on disk and answers the report (read-only, admin)
 */

/**
 * @typedef {Object} AnimeBundleAPI
 * @property {() => string} [fmUrl]
 * @property {(id: string) => string} [fmDirectUrl]
 * @property {() => TrackerMediaAPI} [tracker]
 * @property {() => DownloadsAPI} [downloads]
 * @property {() => ListAnimeAPI} [listAnime]
 * @property {() => ListMangaAPI} [listManga]
 * @property {() => SeasonFoldersAPI} [seasonFolders]
 * @property {() => SeasonFolderOperationsAPI} [seasonFolderOperations]
 * @property {() => LibraryCheckAPI} [libraryCheck]
 *
 * @property {() => AnimeBundleAPI} [withErrorHandling]
 * @property {(messageData: MessageData) => AnimeBundleAPI} [withLoadingMessage]
 */

/** @type {AnimeBundleAPI} */
export default function (apiUrl, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.fmUrl = () => axiosInstance.getUri({ url: `/files` });
    api.fmDirectUrl = (id) => axiosInstance.getUri({ url: `/files/direct`, params: { id } });

    api._tracker = {};
    api._tracker.animeTitle = async (tracker, id) => axiosInstance.get(`/${tracker}/anime-title/${id}`);
    api._tracker.mangaTitle = async (tracker, id) => axiosInstance.get(`/${tracker}/manga-title/${id}`);

    api._downloads = {};
    api._downloads.table = async (params) => axiosInstance.get(`/downloads/table`, { params });
    api._downloads.getId = async (id) => axiosInstance.get(`/downloads/${id}`);
    api._downloads.add = async (data) => axiosInstance.post(`/downloads`, data);
    api._downloads.retry = async (id) => axiosInstance.post(`/downloads/${id}/retry`);
    api._downloads.switchProvider = async (id) => axiosInstance.post(`/downloads/${id}/switch-provider`);

    api._listAnime = {};
    api._listAnime.table = async (tracker, params) => axiosInstance.get(`/${tracker}/list-anime/table`, { params });
    api._listAnime.getId = async (tracker, id) => axiosInstance.get(`/${tracker}/list-anime/${id}`);
    api._listAnime.refresh = async (tracker) => axiosInstance.post(`/${tracker}/list-anime/refresh`);
    api._listAnime.search = async (tracker, q) => axiosInstance.get(`/${tracker}/list-anime/search`, { params: { q } });

    api._listManga = {};
    api._listManga.table = async (tracker, params) => axiosInstance.get(`/${tracker}/list-manga/table`, { params });
    api._listManga.getId = async (tracker, id) => axiosInstance.get(`/${tracker}/list-manga/${id}`);
    api._listManga.refresh = async (tracker) => axiosInstance.post(`/${tracker}/list-manga/refresh`);

    api._seasonFolders = {};
    api._seasonFolders.table = async (tracker, params) => axiosInstance.get(`/${tracker}/season-folders/table`, { params });
    api._seasonFolders.getId = async (tracker, id) => axiosInstance.get(`/${tracker}/season-folders/${id}`);
    api._seasonFolders.preview = async (tracker, data) => axiosInstance.post(`/${tracker}/season-folders/preview`, data);
    api._seasonFolders.add = async (tracker, data) => axiosInstance.post(`/${tracker}/season-folders`, data);
    api._seasonFolders.editPreview = async (tracker, id, data) => axiosInstance.post(`/${tracker}/season-folders/${id}/preview`, data);
    api._seasonFolders.edit = async (tracker, id, data) => axiosInstance.put(`/${tracker}/season-folders/${id}`, data);
    api._seasonFolders.deletePreview = async (tracker, id, data) => axiosInstance.post(`/${tracker}/season-folders/${id}/delete-preview`, data);
    // A POST: some proxies drop the body of a DELETE
    api._seasonFolders.delete = async (tracker, id, data) => axiosInstance.post(`/${tracker}/season-folders/${id}/delete`, data);

    api._seasonFolderOperations = {};
    api._seasonFolderOperations.pending = async () => axiosInstance.get(`/season-folder-operations/pending`);
    api._seasonFolderOperations.recover = async () => axiosInstance.post(`/season-folder-operations/pending/recover`);

    api._libraryCheck = {};
    api._libraryCheck.run = async () => axiosInstance.get(`/library-check`);

    return {
        ...api,
        tracker: () => api._tracker,
        downloads: () => api._downloads,
        listAnime: () => api._listAnime,
        listManga: () => api._listManga,
        seasonFolders: () => api._seasonFolders,
        seasonFolderOperations: () => api._seasonFolderOperations,
        libraryCheck: () => api._libraryCheck,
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
