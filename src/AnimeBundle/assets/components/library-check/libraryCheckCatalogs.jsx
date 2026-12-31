import { Tag, Tooltip } from "antd";
import React from "react";

/**
 * Catalogs and small helpers of the library check page (see LibraryCheckPage).
 */

/**
 * What is wrong with a download record (the "class" of a record issue, and the keys of the report "counts"), in the
 * order the counters are shown. The color follows the severity: red when the file is gone with nothing that could
 * be it, orange/volcano/magenta/gold when something must be fixed or checked by hand, blue/cyan when the files are
 * fine and only the season folder or the records are behind, purple for "removed", which is informative: the file
 * is gone on purpose (a record marked as removed gets no file_missing, folder_missing or moved).
 */
export const LIBRARY_CHECK_CLASS_CATALOG = {
    moved: {
        text: "Moved",
        color: "orange",
        description: "The file is not at its place, but files that could be it were found elsewhere (see the candidates of the record). \"Relink...\" points the records to those files, with a preview first; \"Mark as removed...\" is for a file that is gone on purpose all the same.",
    },
    file_missing: {
        text: "File missing",
        color: "red",
        description: "The download is completed, but its file is not on disk and no other file could be it. Its folder exists.",
    },
    folder_missing: {
        text: "Folder missing",
        color: "red",
        description: "The download is completed, but its file is not on disk, no other file could be it, and its folder does not exist either.",
    },
    partial: {
        text: "Partial",
        color: "orange",
        description: "The download is completed, but only partial download pieces (.part, ...) are on disk: Retry in the download details resumes it.",
    },
    association_differs: {
        text: "Association differs",
        color: "blue",
        description: "The files are all on disk, but another season folder or offset explains them: see the proposal of the series.",
    },
    records_stale: {
        text: "Records stale",
        color: "cyan",
        description: "Folder and file names already match the current season folder; only the episode numbers of the records are old. Applying the current season folder again changes the records only.",
    },
    misaligned: {
        text: "Misaligned",
        color: "gold",
        description: "The files are on disk, but no season folder and offset explains them all: check them by hand, with the reason given for each record.",
    },
    duplicate: {
        text: "Duplicate",
        color: "volcano",
        description: "Two or more records point to the same file. It must be fixed by hand: the season folder reorganization refuses it too.",
    },
    blocking_file: {
        text: "Blocking file",
        color: "magenta",
        description: "A file with no record sits at the name the reorganization would compute for this record: the season folder drawer would refuse with \"already exists on disk\".",
    },
    removed: {
        text: "Removed",
        color: "purple",
        description: "Marked as removed: the file is gone on purpose. The download keeps its state; Redownload gets it back, Unmark clears the mark.",
    },
};

/**
 * The classes of a report, in catalog order, followed by any class the catalog does not know (shown by its key)
 *
 * @param {?Object<string, number>} counts the report counts
 * @returns {string[]}
 */
export function libraryCheckClasses(counts) {
    const known = Object.keys(LIBRARY_CHECK_CLASS_CATALOG);
    const unknown = Object.keys(counts ?? {}).filter(cls => !known.includes(cls));
    return [...known, ...unknown];
}

/**
 * Label, color and description of a class; a class the catalog does not know keeps its key and no description
 */
export function libraryCheckClassConfig(cls) {
    return LIBRARY_CHECK_CLASS_CATALOG[cls] ?? { text: cls, color: "default", description: null };
}

/**
 * Whether a record has an issue of one of the given classes
 *
 * @param {LibraryCheckRecord} record
 * @param {string[]} classes
 */
export function recordHasClass(record, classes) {
    return (record.issues ?? []).some(issue => classes.includes(issue.class));
}

/**
 * The classes whose records can be relinked: "moved" (candidates found, one may be proposed) and the missing files
 * with no candidate, which can only be pointed to a file picked by hand ("Choose another file...": e.g. an OVA
 * renamed by hand in "Stagione 0"). The server decides in its preview whether each row can really be relinked.
 */
export const RELINK_CLASSES = ["moved", "file_missing", "folder_missing"];

/**
 * The records of a series offered in the Relink drawer, ordered by id
 *
 * @param {LibraryCheckSeries} series
 * @returns {LibraryCheckRecord[]}
 */
export function relinkRecords(series) {
    return (series.records ?? []).filter(record => recordHasClass(record, RELINK_CLASSES));
}

/**
 * The actions on the "removed" mark of the downloads (mark, unmark, redownload): the classes of the records each one
 * is offered for, the texts of its button and drawer, and what it does. The server decides in its preview which of the
 * selected records are eligible, and says why the others are not.
 *
 * "mark" is offered for the moved records too, because a candidate is only a file with a fitting name: the file of the
 * record may be gone all the same. Relink stays their usual fix, so the drawer does not tick them.
 */
export const REMOVED_ACTION_CATALOG = {
    mark: {
        classes: ["file_missing", "folder_missing", "moved"],
        button: "Mark as removed...",
        buttonTooltip: "The files of these downloads are gone on purpose: mark them, so they stop being reported as missing and are not downloaded again by themselves. A preview comes first.",
        title: "Mark as removed",
        okText: "Mark as removed",
        confirmTitle: "Mark these downloads as removed?",
        loadingContent: "Marking the downloads as removed...",
        successContent: "Downloads marked as removed",
        doneText: "marked as removed",
        description: [
            "The file is gone on purpose. The download keeps its state; the same episode is not downloaded again by itself. Nothing is deleted from disk.",
            "Only the downloads whose file is still missing are marked. A pending automatic retry of a failed download is stopped. Redownload gets an episode back later; Unmark clears the mark.",
        ],
        staleText: "Downloads were marked as removed after this check. Run the check again to see the library as it is now.",
        failedText: "Marking downloads as removed failed after this check, or found the library changed. Run the check again to see the library as it is now.",
    },
    unmark: {
        classes: ["removed"],
        button: "Unmark...",
        buttonTooltip: "Clear the \"removed\" mark of these downloads. A preview comes first.",
        title: "Unmark",
        okText: "Unmark",
        confirmTitle: "Clear the removed mark of these downloads?",
        loadingContent: "Clearing the removed mark...",
        successContent: "Removed mark cleared",
        doneText: "unmarked",
        description: [
            "Clears the removed mark. The download keeps its state; nothing is downloaded and nothing changes on disk.",
            "If its file is still missing, the next check reports it as missing again. Use it when the file is back on disk, or when the mark was a mistake.",
        ],
        staleText: "The removed mark of some downloads was cleared after this check. Run the check again to see the library as it is now.",
        failedText: "Clearing the removed mark failed after this check, or found the library changed. Run the check again to see the library as it is now.",
    },
    redownload: {
        classes: ["removed"],
        button: "Redownload...",
        buttonTooltip: "Queue these removed downloads again, into their old folder with their old name. A preview comes first.",
        title: "Redownload",
        okText: "Redownload",
        confirmTitle: "Download these episodes again?",
        loadingContent: "Queuing the downloads again...",
        successContent: "Downloads queued again",
        doneText: "queued again",
        description: [
            "Queues the download again; for old episodes the provider page may be gone.",
            "The file is downloaded into its old folder with its old name (a missing folder is created again). The removed mark stays until the download completes: a failed redownload stays marked and can be tried again.",
        ],
        staleText: "Removed downloads were queued again after this check. Run the check again once they are downloaded to see the library as it is now.",
        failedText: "Queuing removed downloads again failed after this check, or found the library changed. Run the check again to see the library as it is now.",
    },
};

/**
 * The records of a series an action on the "removed" mark is offered for, ordered by id. A moved record can be marked
 * only when it is completed: the others are mostly downloads that never completed here, which the server refuses.
 *
 * @param {LibraryCheckSeries} series
 * @param {'mark'|'unmark'|'redownload'} action
 * @returns {LibraryCheckRecord[]}
 */
export function removedActionRecords(series, action) {
    const classes = REMOVED_ACTION_CATALOG[action]?.classes ?? [];
    return (series.records ?? []).filter(record => recordHasClass(record, classes)
        && (action !== "mark" || record.state === "completed" || !recordHasClass(record, ["moved"])));
}

/**
 * Why a report stopped before checking anything (its "status" when it is not "ok"); the server "message" says more
 */
export const LIBRARY_CHECK_STATUS_CATALOG = {
    library_unreachable: {
        type: "error",
        title: "The library could not be read",
    },
    operation_pending: {
        type: "warning",
        title: "A season folder operation is waiting for its recovery",
    },
};

/**
 * Tag of a class, with its meaning in the tooltip, and the number of records when given
 */
export function LibraryCheckClassTag({ value, count = null, style }) {
    const config = libraryCheckClassConfig(value);
    const tag = (
        <Tag color={config.color} style={{ marginInlineEnd: 0, ...style }}>
            {config.text}{count !== null ? `: ${count}` : ""}
        </Tag>
    );
    return config.description ? <Tooltip title={config.description}>{tag}</Tooltip> : tag;
}

/**
 * "folder/file", without doubling the slash of the root folder
 */
export function joinPath(folder, file) {
    if (!folder) {
        return file ?? "";
    }
    if (!file) {
        return folder;
    }
    return folder.endsWith("/") ? `${folder}${file}` : `${folder}/${file}`;
}
