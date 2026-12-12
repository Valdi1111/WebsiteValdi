import { Tag, Tooltip } from "antd";
import React from "react";

/**
 * The two libraries of the anime files (the "library" of a season folder, a download, a candidate...): the series
 * one (ANIME_BASE_FOLDER, with the temp folder) and the films one (ANIME_FILM_FOLDER, optional). A folder is relative
 * to the root of its library, so the same path in the two libraries is two places: the films library is always named
 * next to its paths.
 */
export const SERIES_LIBRARY = "series";
export const FILMS_LIBRARY = "films";

export const LIBRARY_CATALOG = {
    [SERIES_LIBRARY]: { label: "Series library", short: "Series" },
    [FILMS_LIBRARY]: { label: "Films library", short: "Films" },
};

/**
 * "folder/file", without doubling the slash of the root folder
 */
function join(folder, file) {
    if (!folder) {
        return file ?? "";
    }
    if (!file) {
        return folder;
    }
    return folder.endsWith("/") ? `${folder}${file}` : `${folder}/${file}`;
}

/**
 * A folder (or a file in it) as text: as it is in the series library (or when the library is unknown), prefixed with
 * "Films library: " in the films one (the server writes its messages the same way).
 *
 * @param {?string} library
 * @param {?string} folder
 * @param {?string} [file]
 */
export function libraryPath(library, folder, file = null) {
    const path = join(folder, file);
    return library === FILMS_LIBRARY ? `${LIBRARY_CATALOG[FILMS_LIBRARY].label}: ${path}` : path;
}

/**
 * Whether two places differ: another library or another folder
 */
export function placeDiffers(libraryA, folderA, libraryB, folderB) {
    return (libraryA ?? SERIES_LIBRARY) !== (libraryB ?? SERIES_LIBRARY) || (folderA ?? "") !== (folderB ?? "");
}

/**
 * A small "Films" tag before a path of the films library; nothing for the series library (the usual one).
 *
 * @param {?string} library
 */
export function LibraryTag({ library, style }) {
    if (library !== FILMS_LIBRARY) {
        return null;
    }
    return (
        <Tooltip title="In the films library (ANIME_FILM_FOLDER), not in the series one">
            <Tag color="purple" variant="filled" style={{ marginInlineEnd: 4, ...style }}>{LIBRARY_CATALOG[FILMS_LIBRARY].short}</Tag>
        </Tooltip>
    );
}
