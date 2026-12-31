import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * @typedef {Object} DownloadsSummaryRow one of the latest downloads of a series
 * @property {number} id
 * @property {string} provider
 * @property {?string} episode
 * @property {string} state download state
 * @property {?string} folder
 * @property {?string} file
 * @property {?string} created ISO date
 * @property {?string} completed ISO date
 * @property {?string} removed_at ISO date of the "removed" mark, null when not marked
 */

/**
 * @typedef {Object} DownloadsSummary the downloads of a series, for the detail drawer
 * @property {number} total
 * @property {Object<string, number>} by_state downloads per state (only the states that have some)
 * @property {DownloadsSummaryRow[]} recent the latest ones, highest id first (at most "limit")
 * @property {number} limit
 */

/**
 * @typedef {Object} TrackerMediaAPI
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} animeTitle
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<DownloadsSummary>>} animeDownloads
 *           every download that has a tracker row for the anime (also the ones triggered by another tracker); the
 *           anime does not need to be in the cached list; 404 for an unknown tracker
 */

/**
 * @typedef {Object} DownloadRequestBody body of POST /downloads (admin)
 * @property {string} url absolute URL of a provider episode page
 * @property {boolean} [all] every episode of the page (else only the episode of the URL)
 * @property {boolean} [filter] only anime that are in a cached tracker list ("Only anime in my lists")
 * @property {boolean} [manual] a user asked for this download. Without it the request is an automatic download, which
 *           (with filter) also needs one of the list statuses of the Settings page
 * @property {boolean} [save] false: a preview, nothing is saved or queued; true: the download is done
 * @property {string[]} [episode_urls] only these episodes (the `episode_url` of preview rows, exact match); every
 *           episode of the page is then looked at (`all` is ignored). At least 1, at most 500
 */

/**
 * @typedef {Object} DownloadRequestRow what the request does (or would do, in a preview) to one episode of the page
 * @property {?string} episode_url the provider episode page (relative path): the key of a row; null only for a retry or switch
 * @property {?string} provider_episode episode number on the page ("3", "12.5", "01-02")
 * @property {string} outcome see DOWNLOAD_OUTCOME_CATALOG
 * @property {?string} message the reason, in English, when there is one
 * @property {boolean} selectable whether the row can be chosen for the download
 * @property {boolean} default_selected whether the row starts chosen
 * @property {?boolean} no_season_folder only for an outcome that writes a file (created, waiting_link, retried,
 *           redownload): true when the anime of the trigger tracker has no season folder (the file goes to the temp
 *           folder), false when it has one; null for the other outcomes and without a trigger tracker
 * @property {{id: number, provider: string, episode: ?string}[]} retired downloads of the provider the series left
 *           that this episode refuses
 * @property {Object} download the download as GET /downloads/{id} gives it (id null when not saved). In a preview its
 *           state is simulated: the row's result is the outcome, never this state
 */

/**
 * @typedef {Object} DownloadRequestAnswer answer of POST /downloads
 * @property {DownloadRequestRow[]} results one row per episode of the page that was looked at
 * @property {string[]} missing chosen episode_urls the page does not have (any more): the preview is out of date.
 *           Always empty without episode_urls
 */

/**
 * @typedef {Object} DownloadsAPI
 * @property {(params: Object) => Promise<axios.AxiosResponse<any>>} table
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(data: DownloadRequestBody) => Promise<axios.AxiosResponse<DownloadRequestAnswer>>} add
 *           previews (save false) or does a download request; 400 unsupported URL, anime not in the lists or
 *           negative episode, 409 library busy, 422 invalid body, 502 provider page unreadable
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} retry
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} switchProvider
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} cancel
 *           stops a queued, waiting or running download (its worker within a few seconds); 409 when there is nothing to stop
 * @property {(id: string|number, deleteFile: boolean) => Promise<axios.AxiosResponse<{ok: true}>>} delete
 *           deletes the record of a download that is not running, and its file when asked; 409 with the reason
 * @property {() => Promise<axios.AxiosResponse<DownloadsLive>>} live
 *           how many downloads run right now (GET /downloads/live, every reader of the downloads): the counter of the
 *           menu (DownloadsLiveProvider)
 */

/**
 * @typedef {Object} DownloadsLive answer of GET /downloads/live
 * @property {?number} running the "downloading" downloads whose lock a worker holds right now (an interrupted one does
 *           not count); null when the library was busy and could not be checked: keep the previous value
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
 *           each row has "missing": {count, episodes, own, disk_read}, the missing episodes of the anime from the download
 *           records (disk_read: from the files too, with the "Not on disk" filter); null for an anime that is not
 *           downloaded automatically (by its list status) and for a film
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<{missing: ?EpisodesMissing}>>} missing
 *           the missing episodes of the anime, with or without season folder, from its downloads and their files; null
 *           for an anime that is not in the list or not downloaded automatically
 * @property {(tracker: string, id: string|number, url?: ?string) => Promise<axios.AxiosResponse<MissingEpisodesSearch>>} searchMissing
 *           looks for the missing episodes of the anime on its provider page (admin): the page of its latest accepted
 *           download, or `url`. One page read, no download link resolved, nothing saved. 400 for a URL of no provider,
 *           404 when the anime has no season folder and is not in the list, 422 for an invalid URL; a page that cannot be
 *           used is an answer
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(tracker: string) => Promise<axios.AxiosResponse<{refresh: Object}>>} refresh
 *           queues a refresh of the cached list (admin): its state, or the one of the refresh already waiting or running
 * @property {(tracker: string, q: string) => Promise<axios.AxiosResponse<{results: ListAnimeSearchResult[]}>>} search
 *           anime of the tracker's cached list whose title or English title contains q (case-insensitive), or whose
 *           id is q when q is all digits; at most 20, ordered by title. An empty q answers no result.
 */

/**
 * @typedef {Object} ReorganizationIssue
 * @property {string} code
 * @property {string} message
 */

/**
 * @typedef {Object} ReorganizationFile one file on disk of a download (the episode, or a ".part"/".ytdl" of it)
 * @property {'series'|'films'} source_library the library of source_folder
 * @property {string} source_folder
 * @property {string} source_name
 * @property {'series'|'films'} target_library the library of target_folder (a film moves from the series library to
 *           the films one)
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
 * @property {'series'|'films'} current_library the library of current_folder
 * @property {?string} current_folder
 * @property {?string} current_file
 * @property {'series'|'films'} target_library the library of target_folder
 * @property {string} target_folder
 * @property {?string} target_file
 * @property {'present'|'partial'|'missing'|'no_file'|'running'} source_status
 * @property {'none'|'move'|'rename'|'move_rename'|'db_only'} action
 * @property {ReorganizationFile[]} files
 * @property {ReorganizationIssue[]} errors
 * @property {ReorganizationIssue[]} warnings
 */

/**
 * @typedef {Object} ReorganizationUnownedFile a video file without record: where it goes when it is chosen
 * @property {'series'|'films'} source_library
 * @property {string} source_folder
 * @property {string} source_name
 * @property {'series'|'films'} target_library
 * @property {string} target_folder
 * @property {string} target_name
 * @property {number} size bytes
 * @property {?string} episode the number in its name, null when there is none
 * @property {?string} target_episode
 * @property {boolean} selectable false for a name that is not UTF-8: it cannot be sent back
 * @property {boolean} selected
 * @property {ReorganizationIssue[]} errors empty when it is not selected
 * @property {ReorganizationIssue[]} warnings on a file that is not selected: why the server left it out
 */

/**
 * @typedef {Object} ReorganizationPlan preview (or executed plan) of a season folder operation
 * @property {{kind: 'create'|'edit'|'delete_keep'|'delete_temp', tracker: string, tracker_id: number, library: 'series'|'films', folder: ?string, offset: ?number, parts: boolean, plexmatch_title: ?string, plexmatch_replace: boolean, unowned_files: ?string[]}} request
 *           folder and offset are null for deletes; plexmatch_title is the title written (null: nothing written);
 *           library: the library of the folder; parts: a film in parts (films library only)
 * @property {?{library: 'series'|'films', folder: ?string, offset: ?number, parts: boolean}} current the association as
 *           it is now (null when it does not exist)
 * @property {string} fingerprint sent back to execute exactly this preview
 * @property {boolean} can_apply false while there is any blocking error
 * @property {{downloads: number, files: number, errors: number, warnings: number, none: number, move: number, rename: number, move_rename: number, db_only: number, unowned_files: number}} summary
 *           errors, warnings and files count the chosen files without record too (unowned_files says how many)
 * @property {ReorganizationIssue[]} errors errors not tied to one download (e.g. folder_not_allowed, also for a bad
 *           name of a folder to create; library_unreachable: the disk is not mounted, nothing is created)
 * @property {ReorganizationIssue[]} warnings warnings not tied to one download (e.g. folder_created: "Will be
 *           created: …"; series_folder_created: the series folder itself is new; folder_case: a new folder differs
 *           only by case from an existing one; episode_overlap: episode numbers of the anime already used in the
 *           folder by another anime or a file without record, also on each row that clashes; parts_suggested: a
 *           film with several downloads not marked as in parts; parts_differ: parts whose names differ by more than
 *           "part<N>"). Errors of the films library: cross_device (the two libraries are on two disks: files cannot
 *           move between them), part_number (a part whose provider episode is not a number)
 * @property {ReorganizationRow[]} rows one per download of the anime
 * @property {ReorganizationUnownedFile[]} unowned_files the video files without record of the folder an edit leaves or
 *           renumbers; [] for the other operations
 * @property {string[]} folders_to_create folders the operation creates, top-down ("/Show" before "/Show/Stagione 1"),
 *           in the library of the request; [] when the target folder exists, and for deletes
 * @property {?{folder: string, path: string, action: 'create'|'keep'|'replace'|'skip'|'unavailable', existing: ?string, proposed: ?string, reason: ?string}} plexmatch
 *           the ".plexmatch" of the series folder (null for deletes and for the films library)
 * @property {?{tracker: string, chain: {id: number, title: string, format: ?string, start_date: ?string, url: string}[], chosen_id: ?number, title: ?string, source: 'association'|'chain'|'none', error: ?string}} [season_one]
 *           season 1 suggested for the ".plexmatch" (previews only, while writing is on)
 */

/**
 * Create/edit bodies: {id (create only), library ('series' by default, 'films'), folder, episode_offset (0 for
 * films), parts (films only), plexmatch_write, plexmatch_title, plexmatch_replace, unowned_files (edit only: names of
 * the files without record that move with the season; null: the ones of the anime)}, plus "fingerprint" of the preview
 * to execute.
 * Delete bodies: {mode: 'keep'|'temp'}, plus "fingerprint" to execute.
 * Previews and executions answer a ReorganizationPlan. An execution answers 409 {detail, preview} when the library
 * changed since the preview or the plan has errors, 409 {detail} when the library is busy or an operation waits for
 * its recovery, 500 {detail} when moving failed.
 *
 * @typedef {Object} SeasonFoldersAPI
 * @property {(tracker: string, params: Object) => Promise<axios.AxiosResponse<any>>} table
 *           each row has "missing": {count, episodes, own, disk_read} (episodes missing from the folder, their ranges, how
 *           many of them belong to the anime of the row, whether the files were looked at too: only with the "Not on
 *           disk" filter); null for a film or the temp folder
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getId
 *           the season folder of an anime ({id, tracker, folder, episode_offset, created}); 404 when it has none.
 *           It is also the lookup of the season folder buttons (findSeasonFolder): keep it cheap
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<SeasonFolderDetails>>} details
 *           what the season folder detail shows; 404 when the anime has no season folder
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<SeasonFolderSuggestions>>} suggestions
 *           folder and offset suggestions of the create/edit dialog, for an anime with or without a season folder
 *           (read-only; the first call can take a few seconds: the tracker is read, then cached for a day); 403 for a
 *           non-admin, 404 for an unknown tracker
 * @property {(tracker: string, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} preview
 * @property {(tracker: string, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} add
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} editPreview
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} edit
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} deletePreview
 * @property {(tracker: string, id: string|number, data: Object) => Promise<axios.AxiosResponse<ReorganizationPlan>>} delete
 */

/**
 * @typedef {Object} SeasonFolderDetails the season folder detail
 * @property {{id: number, tracker: string, folder: string, episode_offset: number, created: string}} season
 * @property {?string} title from the cached list, null when the anime is not in the list any more
 * @property {{id: number, title: ?string, episode_offset: number}[]} shared the other season folders of the same
 *           tracker with exactly the same folder, by offset then id
 * @property {{folder: ?string, status: 'present'|'missing'|'unavailable'|'unreachable', content: ?string}} plexmatch
 *           the ".plexmatch" of the series folder (the parent of the season folder; null when there is none):
 *           unavailable when the season folder is at the library root or in the temp folder, unreachable when the
 *           library cannot be read; content only when present (at most 64 KB)
 * @property {EpisodesMissing} missing the episodes missing from the folder
 * @property {DownloadsSummary} downloads the downloads whose trigger tracker is this anime
 */

/**
 * @typedef {Object} EpisodesMissing the episodes missing from a season folder, or of an anime without one
 * @property {?('film'|'temp')} skipped why the folder is not looked at, null when it is
 * @property {boolean} disk_read false: the library could not be read, so this comes from the download records only
 * @property {?number} first the lowest known episode, null when no episode of the folder has a number
 * @property {?number} last the highest known episode
 * @property {number} count how many episodes are missing (rows with "hole")
 * @property {string} episodes the same as ranges ("8, 11-16")
 * @property {MissingEpisodesRow[]} rows every episode that is not available, by number
 */

/**
 * @typedef {Object} MissingEpisodesRow consecutive episodes that are not available for the same reason
 * @property {string} episodes "8", or "11-16"
 * @property {number} count
 * @property {'never_downloaded'|'failed'|'cancelled'|'file_missing'|'in_progress'|'removed'|'not_out'} reason not_out: after
 *           the last episode known to be out, and the list does not say that the anime has finished airing
 * @property {boolean} hole whether they count as missing (not in progress, removed on purpose or perhaps not out)
 * @property {?number} anime_id the anime they belong to when more share the folder (by its download, else by the
 *           offsets); null when no anime of the folder starts that low
 * @property {?number} download_id the download that has them, null when never downloaded
 * @property {?string} state the state of that download
 */

/**
 * @typedef {Object} MissingEpisodesSearch the episodes never downloaded of an anime, looked for on its provider page
 * @property {'ready'|'nothing_missing'|'library_unreachable'|'no_page'|'unreadable'|'other_anime'} status whether the
 *           page could be used
 * @property {?string} message why it could not, in English
 * @property {?string} provider
 * @property {?string} page_url the page that was read
 * @property {string} missing the missing episodes looked for, as ranges
 * @property {string} not_out the episodes that may not be out yet, looked for too, as ranges
 * @property {{episode_url: string, provider_episode: string, episodes: string}[]} episodes the episodes of the page
 *           that fill them (episode_url is the one of a preview row)
 * @property {string} found the ones of both that the page has, as ranges
 * @property {string} not_found the missing ones it does not have, as ranges
 * @property {number} listed how many episodes the page lists
 * @property {boolean} partial the anime has other episodes, in another language than the one of the page (AnimeUnity)
 */

/**
 * @typedef {'current'|'related'|'file_name'} SeasonFolderSuggestionSource where a series folder comes from: the
 *           anime's own season folder (edit), the season folder of an earlier part of the series on the tracker
 *           (prequels and parents), or the provider file name of the anime's first download
 */

/**
 * @typedef {Object} SeasonFolderSuggestion one folder and offset to fill the form with (nothing is applied by it)
 * @property {'continue'|'existing'|'new_season'|'new_series'} kind continue: an existing season folder that already
 *           has other episodes (other anime, files without record), the anime continues after them; existing: an
 *           existing season folder with nothing else in it (offset 0); new_season: a season folder that does not
 *           exist yet in an existing series folder (offset 0); new_series: a series folder and its season folder that
 *           do not exist yet (offset 0). The operation creates the missing folders
 * @property {string} folder the season folder, normalized ("/Show/Stagione 3"); one suggestion per folder
 * @property {number} season the number of the "Stagione N" folder
 * @property {number} offset the episode offset to put in the form (continue: 0 when the provider already continues
 *           the numbering)
 * @property {?string} after_episode continue only: the highest episode number already used in the folder ("22",
 *           "12.5"); null for the other kinds
 * @property {?('no_downloads'|'no_episode_number'|'first_episode')} confirm why the offset is only a guess, null
 *           when it is not: no_downloads: the anime has no download yet; no_episode_number: none of its provider
 *           episodes is a number; first_episode: its first provider episode is not where the numbering would start
 * @property {SeasonFolderSuggestionSource} series_source the source of its series folder (the parent of folder)
 */

/**
 * @typedef {Object} SeasonFolderSuggestions answer of GET /{tracker}/anime/{id}/season-folder-suggestions
 * @property {?string} first_episode the lowest provider episode of the anime's downloads, null without downloads
 * @property {?string} provider_name the series name taken from the provider file name, null without downloads
 * @property {{folder: string, source: SeasonFolderSuggestionSource, exists: boolean, anime: ?{id: number, title: ?string}}[]} series_folders
 *           the series folders looked at, most trusted first; anime: the earlier part whose season folder gave a
 *           "related" one (null for the other sources)
 * @property {SeasonFolderSuggestion[]} suggestions in the order to show; each belongs to the series folder that is
 *           the parent of its folder
 * @property {?string} tracker_error why the tracker could not be read completely (some or all "related" series
 *           folders may then be missing), null when it was read
 * @property {?string} unreachable why the library disk cannot be read (series_folders and suggestions are then
 *           empty), null when it can
 * @property {boolean} films_enabled whether there is a films library (ANIME_FILM_FOLDER)
 * @property {'series'|'films'} library the library the dialog starts on: the season folder's, else "films" for a
 *           movie on the tracker or in the cached list (when there is a films library), else "series"
 * @property {?{folder: string, title: string, year: ?string, exists: boolean, parts: boolean}} film the
 *           "Title (Year)" folder of the anime in the films library (year null: the tracker gave none), whether it
 *           exists, and whether it starts as a film in parts; null without a films library or a title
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
 * @typedef {'moved'|'file_missing'|'folder_missing'|'partial'|'association_differs'|'records_stale'|'misaligned'|'duplicate'|'blocking_file'|'removed'} LibraryCheckClass
 *           what is wrong with a download record (the keys of LibraryCheckReport.counts); "removed" is informative:
 *           the record is marked as removed (its file is gone on purpose), and it no longer gets file_missing,
 *           folder_missing or moved
 */

/**
 * @typedef {Object} LibraryCheckCandidate a file on disk that could be the file of a record
 * @property {'series'|'films'} library
 * @property {string} folder
 * @property {string} file
 * @property {number} offset the offset that turns the provider name of the record into this name
 * @property {number} size bytes
 * @property {string} mtime ISO date of the last change of the file
 * @property {boolean} proposed explained by the relink proposal of the series
 * @property {boolean} parts named as a part of a film in parts ("<name>_part<N>", offset 0)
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
 * @property {?string} removed_at ISO date of the "removed" mark, null when the record is not marked
 * @property {{class: LibraryCheckClass, message: string}[]} issues one or more, with the reason
 * @property {'series'|'films'} library the library of folder
 * @property {?{library: 'series'|'films', folder: string, file: string, episode: string}} expected where the record should be (null when not relevant)
 * @property {LibraryCheckCandidate[]} candidates
 * @property {number[]} duplicate_of ids of the other records on the same file (class duplicate)
 * @property {?{library: 'series'|'films', folder: string, file: string, association: 'current'|'proposed'}} blocking class blocking_file: the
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
 * @property {?{library: 'series'|'films', folder: string, offset: number, parts: boolean}} season_folder the current season folder, null when none
 * @property {LibraryCheckClass[]} classes distinct classes of its records
 * @property {?{proposal: ?{library: 'series'|'films', folder: string, offset: number, parts: boolean, explained: number, missing: number}, alternatives: {library: 'series'|'films', folder: string, offset: number, parts: boolean, explained: number}[]}} relink
 *           null when no record has candidates; proposal is null on a tie (alternatives lists the tied pairs) or
 *           on weak evidence (alternatives is empty)
 * @property {?{kind: 'association_differs'|'records_stale', library: 'series'|'films', folder: string, offset: number, parts: boolean, create: boolean, files_to_move: number, records: number}} association
 *           the season folder that explains the present files, null when the series is aligned with its own (also
 *           when records and files already fit it but the season folder is missing or elsewhere: then the series has
 *           the note association_fits instead of an issue on its records)
 * @property {({type: 'episode_numbers', offset: number, message: string}|{type: 'unowned_files', library: 'series'|'films', folder: string, count: number, names: string[]}|{type: 'association_fits', message: string})[]} notes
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
 * @typedef {Object} LibraryFixIssue an error or a warning of a library fix preview
 * @property {string} code
 * @property {string} message
 */

/**
 * @typedef {Object} RelinkTarget the file chosen for one record (a row of a relink request)
 * @property {number} download_id
 * @property {string} folder
 * @property {string} file
 */

/**
 * @typedef {Object} RelinkPiece a leftover piece of the old download of a record (".part", ".ytdl"...), deleted after
 *           the relink
 * @property {'series'|'films'} library
 * @property {string} folder
 * @property {string} file
 * @property {number} size bytes
 */

/**
 * @typedef {Object} RelinkPlanRow what the relink does to one record
 * @property {number} download_id
 * @property {string} series_key
 * @property {string} state download state now
 * @property {string} state_after "completed" (also for created/error records, which get a completed "relink" attempt)
 * @property {'series'|'films'} library now
 * @property {?string} folder now
 * @property {?string} file now
 * @property {'missing'|'partial'} file_status now (partial only for created/error records)
 * @property {'series'|'films'} target_library the library of the chosen file
 * @property {string} target_folder
 * @property {string} target_file
 * @property {?number} target_size bytes, null when the target does not exist
 * @property {?string} target_mtime ISO date, null when the target does not exist
 * @property {?number} offset the offset whose computed name is exactly the target (0 also for the part name of a
 *           film in parts); null for a manual pick
 * @property {RelinkPiece[]} pieces deleted from disk after the relink
 * @property {LibraryFixIssue[]} errors download_not_found, state, not_missing, target_invalid, target_missing,
 *           target_owned, same_target
 * @property {LibraryFixIssue[]} warnings manual, becomes_completed
 */

/**
 * @typedef {Object} RelinkPlan preview of a relink: only the folder and the file of each record change (and the state
 *           of the records that never completed here); no file is moved or renamed, only the leftover pieces are deleted
 * @property {string} fingerprint sent back to execute exactly this preview
 * @property {boolean} can_apply at least one row and no error anywhere
 * @property {{rows: number, become_completed: number, pieces: number, manual: number}} summary
 * @property {LibraryFixIssue[]} errors not tied to one row: library_unreachable, operation_pending, no_rows
 * @property {LibraryFixIssue[]} warnings not tied to one row: mixed_offsets
 * @property {RelinkPlanRow[]} rows
 */

/**
 * @typedef {Object} RelinkResult what a relink did
 * @property {{download_id: number, library: 'series'|'films', folder: string, file: string, state: string}[]} applied
 * @property {string[]} warnings e.g. a leftover piece that could not be deleted
 * @property {{series_key: string, tracker: ?string, tracker_id: ?number, title: string, association: ?{kind: string, library: 'series'|'films', folder: string, offset: number, parts: boolean, create: boolean, files_to_move: number, records: number}}[]} next
 *           per relinked series, the season folder that now fits (from a fresh check), or none
 */

/**
 * @typedef {Object} UnownedFiles the video files of a folder that no record uses (the manual pick of a relink)
 * @property {'series'|'films'} library
 * @property {string} folder
 * @property {boolean} exists whether the folder exists
 * @property {{file: string, size: number, mtime: string}[]} files
 */

/**
 * @typedef {'mark'|'unmark'|'redownload'} RemovedAction what to do with the "removed" mark of the records
 */

/**
 * @typedef {Object} RemovedPlanRow one record of a removed mark preview
 * @property {number} download_id
 * @property {string} series_key
 * @property {string} state
 * @property {?string} folder
 * @property {?string} file
 * @property {?string} file_status
 * @property {?string} removed_at ISO date of the mark, null when not marked
 * @property {boolean} eligible whether the action applies to it
 * @property {?string} reason why it is not eligible
 * @property {LibraryFixIssue[]} warnings retry_pending (mark), may_fail and folder_missing (redownload)
 */

/**
 * @typedef {Object} RemovedPlan preview of mark / unmark / redownload
 * @property {RemovedAction} action
 * @property {string} fingerprint sent back to execute exactly this preview
 * @property {boolean} can_apply at least one eligible row and no global error
 * @property {{eligible: number, excluded: number}} summary
 * @property {LibraryFixIssue[]} errors not tied to one row (library_unreachable...)
 * @property {RemovedPlanRow[]} rows
 */

/**
 * @typedef {Object} RemovedResult what mark / unmark / redownload did
 * @property {RemovedAction} action
 * @property {number[]} applied ids of the records changed
 * @property {{download_id: number, outcome: string, message: ?string}[]} [results] redownload only: the outcome of
 *           each retry, as POST /downloads/{id}/retry answers it
 */

/**
 * Library check and its fixes (admin). The fixes follow the season folder pattern: a preview answers a plan with a
 * fingerprint, the execution sends the previewed inputs plus that fingerprint; it answers 400 without a fingerprint,
 * 409 {detail, preview} when the plan changed or has errors, 409 {detail} when the library is busy.
 *
 * @typedef {Object} LibraryCheckAPI
 * @property {() => Promise<axios.AxiosResponse<LibraryCheckReport>>} run
 *           compares the download records with the files on disk and answers the report (read-only, admin)
 * @property {(data: {rows: RelinkTarget[]}) => Promise<axios.AxiosResponse<RelinkPlan>>} relinkPreview
 *           what pointing each record to its chosen file would do
 * @property {(data: {rows: RelinkTarget[], fingerprint: string}) => Promise<axios.AxiosResponse<RelinkResult>>} relink
 *           executes exactly the previewed relink
 * @property {(folder: string, library?: 'series'|'films') => Promise<axios.AxiosResponse<UnownedFiles>>} unownedFiles
 *           the video files of a folder that no record uses
 * @property {(data: {action: RemovedAction, ids: number[]}) => Promise<axios.AxiosResponse<RemovedPlan>>} removedPreview
 *           which records the action applies to, and why the others are excluded
 * @property {(data: {action: RemovedAction, ids: number[], fingerprint: string}) => Promise<axios.AxiosResponse<RemovedResult>>} removed
 *           executes exactly the previewed action
 */

/**
 * A library with a file manager (series: fmUrl(), films: fmFilmUrl()).
 *
 * @typedef {Object} FileRoot
 * @property {'series'|'films'} key
 * @property {boolean} available false when its folder does not exist or cannot be read (an unmounted disk)
 */

/**
 * @typedef {Object} FilesAPI
 * @property {() => Promise<axios.AxiosResponse<FileRoot[]>>} roots
 *           the libraries of the file manager pages: the films one only when it is configured
 */

/**
 * @typedef {Object} AnimeSettings the choices of the Settings page
 * @property {string} main_tracker key of TRACKER_CATALOG
 * @property {string} main_provider key of PROVIDER_CATALOG
 * @property {Object<string, ?string>} tracker_users user name by tracker, null when the one of .env applies
 * @property {Object<string, string[]>} download_statuses by tracker, the list statuses (ANIME_STATUS_CATALOG) whose new
 *           episodes are downloaded automatically
 */

/**
 * @typedef {Object} AnimeConfiguration what the configuration files and the code decide; a secret is only a boolean
 * @property {Object<string, {url: string, api_url: string, default_user: ?string, client_id: boolean, client_secret: boolean}>} trackers
 * @property {{animeworld: {url: string, api_url: string, client_id: boolean, api_key: boolean}, animeunity: {url: string}}} providers
 * @property {{series: string, temp: string, films: ?string}} folders temp is relative to the series one; films is null
 *           without a films library
 * @property {string} yt_dlp path of the program
 * @property {{task: string, trigger: string, next_run_at: ?string}[]} schedule the commands, their cron expressions and
 *           their next runs (ISO dates)
 * @property {{download_delays: number[], link_delay: number, link_retries: number}} retries delays in seconds
 */

/**
 * @typedef {Object} MissingAnime an anime of the main tracker that misses episodes, with its own ones only
 * @property {number} id
 * @property {?string} title null when the anime is not in the list any more, as the status
 * @property {?string} status key of ANIME_STATUS_CATALOG
 * @property {number} count how many episodes are missing
 * @property {number} not_out how many others may not be out yet
 * @property {{reason: string, count: number, episodes: string}[]} reasons the missing ones by reason (the ones of
 *           MissingEpisodesRow that count as missing), the episodes as ranges
 */

/**
 * @typedef {Object} Sequel a sequel of an anime completed or being watched, which is not in the list
 * @property {number} id
 * @property {string} title
 * @property {?string} format key of FORMAT_CATALOG
 * @property {?string} start_date "YYYY-MM-DD", "YYYY-MM" or "YYYY", null when it is not known
 * @property {string} url its page on the tracker
 * @property {string[]} after the titles of the anime of the list that it follows
 * @property {boolean} hidden
 */

/**
 * @typedef {Object} DashboardAPI the cards of the Dashboard page (admin), always for the main tracker of the settings
 * @property {() => Promise<axios.AxiosResponse<{tracker: string, disk_read: boolean, rows: MissingAnime[]}>>} missingEpisodes
 *           disk_read false: the library could not be read, so the rows come from the download records only
 * @property {() => Promise<axios.AxiosResponse<{tracker: string, read: boolean, rows: Sequel[]}>>} sequels read false:
 *           the sequels of no anime were read yet
 * @property {(tracker: string, id: number) => Promise<axios.AxiosResponse<void>>} hideSequel
 * @property {(tracker: string, id: number) => Promise<axios.AxiosResponse<void>>} restoreSequel
 */

/**
 * @typedef {Object} SettingsAPI the Settings page (admin)
 * @property {() => Promise<axios.AxiosResponse<{settings: AnimeSettings, configuration: AnimeConfiguration}>>} get
 * @property {(data: AnimeSettings) => Promise<axios.AxiosResponse<{settings: AnimeSettings, refreshed: string[]}>>} save
 *           every choice at once; "refreshed" has the trackers whose lists are being read again. 400 when the main
 *           tracker has no user name, 422 for an unknown value
 */

/**
 * @typedef {Object} AnimeBundleAPI
 * @property {() => string} [fmUrl]
 * @property {() => string} [fmFilmUrl] the file manager of the films library
 * @property {() => TrackerMediaAPI} [tracker]
 * @property {() => DownloadsAPI} [downloads]
 * @property {() => ListAnimeAPI} [listAnime]
 * @property {() => SeasonFoldersAPI} [seasonFolders]
 * @property {() => SeasonFolderOperationsAPI} [seasonFolderOperations]
 * @property {() => LibraryCheckAPI} [libraryCheck]
 * @property {() => FilesAPI} [files]
 * @property {() => SettingsAPI} [settings]
 * @property {() => DashboardAPI} [dashboard]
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
    // The file manager of the films library (404 when there is none)
    api.fmFilmUrl = () => axiosInstance.getUri({ url: `/film-files` });

    api._tracker = {};
    api._tracker.animeTitle = async (tracker, id) => axiosInstance.get(`/${tracker}/anime-title/${id}`);
    api._tracker.animeDownloads = async (tracker, id) => axiosInstance.get(`/${tracker}/anime/${id}/downloads`);

    api._downloads = {};
    api._downloads.table = async (params) => axiosInstance.get(`/downloads/table`, { params });
    api._downloads.getId = async (id) => axiosInstance.get(`/downloads/${id}`);
    api._downloads.add = async (data) => axiosInstance.post(`/downloads`, data);
    api._downloads.retry = async (id) => axiosInstance.post(`/downloads/${id}/retry`);
    api._downloads.switchProvider = async (id) => axiosInstance.post(`/downloads/${id}/switch-provider`);
    api._downloads.cancel = async (id) => axiosInstance.post(`/downloads/${id}/cancel`);
    // A POST: some proxies drop the body of a DELETE
    api._downloads.delete = async (id, deleteFile) => axiosInstance.post(`/downloads/${id}/delete`, { delete_file: deleteFile });
    api._downloads.live = async () => axiosInstance.get(`/downloads/live`);

    api._listAnime = {};
    api._listAnime.table = async (tracker, params) => axiosInstance.get(`/${tracker}/list-anime/table`, { params });
    api._listAnime.getId = async (tracker, id) => axiosInstance.get(`/${tracker}/list-anime/${id}`);
    api._listAnime.refresh = async (tracker) => axiosInstance.post(`/${tracker}/list-anime/refresh`);
    api._listAnime.missing = async (tracker, id) => axiosInstance.get(`/${tracker}/anime/${id}/missing-episodes`);
    api._listAnime.searchMissing = async (tracker, id, url = null) => axiosInstance.post(`/${tracker}/anime/${id}/missing-episodes`, { url });
    api._listAnime.search = async (tracker, q) => axiosInstance.get(`/${tracker}/list-anime/search`, { params: { q } });

    api._seasonFolders = {};
    api._seasonFolders.table = async (tracker, params) => axiosInstance.get(`/${tracker}/season-folders/table`, { params });
    api._seasonFolders.getId = async (tracker, id) => axiosInstance.get(`/${tracker}/season-folders/${id}`);
    api._seasonFolders.details = async (tracker, id) => axiosInstance.get(`/${tracker}/season-folders/${id}/details`);
    api._seasonFolders.suggestions = async (tracker, id) => axiosInstance.get(`/${tracker}/anime/${id}/season-folder-suggestions`);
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
    api._libraryCheck.relinkPreview = async (data) => axiosInstance.post(`/library-check/relink/preview`, data);
    api._libraryCheck.relink = async (data) => axiosInstance.post(`/library-check/relink`, data);
    api._libraryCheck.unownedFiles = async (folder, library = "series") => axiosInstance.get(`/library-check/unowned-files`, { params: { folder, library } });
    api._libraryCheck.removedPreview = async (data) => axiosInstance.post(`/library-check/removed/preview`, data);
    api._libraryCheck.removed = async (data) => axiosInstance.post(`/library-check/removed`, data);

    api._files = {};
    api._files.roots = async () => axiosInstance.get(`/file-roots`);

    api._settings = {};
    api._settings.get = async () => axiosInstance.get(`/settings`);
    api._settings.save = async (data) => axiosInstance.put(`/settings`, data);

    api._dashboard = {};
    api._dashboard.missingEpisodes = async () => axiosInstance.get(`/dashboard/missing-episodes`);
    api._dashboard.sequels = async () => axiosInstance.get(`/dashboard/sequels`);
    api._dashboard.hideSequel = async (tracker, id) => axiosInstance.post(`/dashboard/sequels/${tracker}/${id}/hide`);
    api._dashboard.restoreSequel = async (tracker, id) => axiosInstance.post(`/dashboard/sequels/${tracker}/${id}/restore`);

    return {
        ...api,
        tracker: () => api._tracker,
        downloads: () => api._downloads,
        listAnime: () => api._listAnime,
        seasonFolders: () => api._seasonFolders,
        seasonFolderOperations: () => api._seasonFolderOperations,
        libraryCheck: () => api._libraryCheck,
        files: () => api._files,
        settings: () => api._settings,
        dashboard: () => api._dashboard,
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
