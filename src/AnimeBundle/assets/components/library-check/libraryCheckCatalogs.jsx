import { Tag, Tooltip } from "antd";
import React from "react";

/**
 * Catalogs and small helpers of the library check page (see LibraryCheckPage).
 */

/**
 * What is wrong with a download record (the "class" of a record issue, and the keys of the report "counts"), in the
 * order the counters are shown. The color follows the severity: red when the file is gone with nothing that could
 * be it, orange/volcano/magenta/gold when something must be fixed or checked by hand, blue/cyan when the files are
 * fine and only the season folder or the records are behind.
 */
export const LIBRARY_CHECK_CLASS_CATALOG = {
    moved: {
        text: "Moved",
        color: "orange",
        description: "The file is not at its place, but files that could be it were found elsewhere (see the candidates of the record). Relinking them will come in a later update: for now the report only shows them.",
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

/**
 * Duration of the check: "850 ms", "1.2 s", "1 min 5 s"
 */
export function formatDuration(ms) {
    if (ms === null || ms === undefined) {
        return "-";
    }
    if (ms < 1000) {
        return `${ms} ms`;
    }
    if (ms < 60000) {
        return `${(ms / 1000).toFixed(1)} s`;
    }
    const seconds = Math.round(ms / 1000);
    return `${Math.floor(seconds / 60)} min ${seconds % 60} s`;
}
