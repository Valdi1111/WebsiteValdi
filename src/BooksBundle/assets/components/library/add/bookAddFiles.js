import { DateTime } from "luxon";

/**
 * Pure helpers of "Add books" (BookAddDrawer): the files of GET …/find-new made ready for the views, the search, the
 * folder restriction, and the tree data of the two views ("Folders" and "Recent"). No React here: the components
 * render the nodes with `titleRender`, from the fields below.
 */

/**
 * @typedef {Object} NewFile An unregistered EPUB file, as the views use it
 * @property {string} key tree key of the file node (FILE_KEY_PREFIX + path)
 * @property {string} path path in the library, e.g. "/Overlord/Extras/Overlord 15.epub"
 * @property {string} folder its folder, "/" at the library root, e.g. "/Overlord/Extras"
 * @property {string} file its name, e.g. "Overlord 15.epub"
 * @property {?number} size size in bytes; null when unknown
 * @property {?number} modifiedAt modification time (milliseconds since the epoch); null when unknown
 * @property {?{id: number, name: string}} shelf the shelf the file joins once registered
 * @property {string} searchText the path in lower case, for the search
 */

/**
 * @typedef {Object} TreeNode A node of the tree data of a view (antd Tree `treeData`)
 * @property {string} key
 * @property {"folder"|"day"|"file"} kind
 * @property {string} [name] folder name (folders)
 * @property {string} [path] folder path (folders)
 * @property {number} [level] depth of the folder, 1 for a first-level folder (folders)
 * @property {?{id: number, name: string}} [shelf] the shelf of the files below (first-level folders only)
 * @property {string} [label] "Today", "Yesterday", "Mon 8 Dec 2026"... (days)
 * @property {number} [count] number of files below (folders and days)
 * @property {NewFile} [file] the file (files)
 * @property {TreeNode[]} [children]
 */

// Tree keys: one namespace per kind of node, so a folder and a file never share a key
export const FILE_KEY_PREFIX = "f:";
export const FOLDER_KEY_PREFIX = "d:";
export const DAY_KEY_PREFIX = "day:";
const UNKNOWN_DAY = "unknown";

// Same order as localeCompare(b, undefined, {numeric: true, sensitivity: "base"}) ("Vol 2" before "Vol 10"), with
// one collator for the whole list instead of one per comparison
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });

/**
 * Compares two names (or paths) in natural order: numbers by value, letter case and accents aside
 *
 * @param {string} a
 * @param {string} b
 * @returns {number}
 */
export function compareNames(a, b) {
    return collator.compare(a, b);
}

/**
 * Whether a tree key is the key of a file node
 *
 * @param {string|number} key
 * @returns {boolean}
 */
export function isFileKey(key) {
    return typeof key === "string" && key.startsWith(FILE_KEY_PREFIX);
}

/**
 * The path of the file of a file node key
 *
 * @param {string} key
 * @returns {string}
 */
export function pathOfFileKey(key) {
    return key.slice(FILE_KEY_PREFIX.length);
}

/**
 * The files of GET …/find-new, ready for the views. Missing optional fields get their default (folder and name
 * from the path, null size, date and shelf); an entry without a path is dropped.
 *
 * @param {*} rawFiles the "files" of the answer
 * @returns {NewFile[]}
 */
export function prepareFiles(rawFiles) {
    if (!Array.isArray(rawFiles)) {
        return [];
    }
    return rawFiles
        .filter(raw => typeof raw?.path === "string" && raw.path !== "")
        .map(raw => {
            const path = raw.path;
            const slash = path.lastIndexOf("/");
            const modifiedAt = raw.modified ? Date.parse(raw.modified) : NaN;
            return {
                key: FILE_KEY_PREFIX + path,
                path,
                folder: typeof raw.folder === "string" && raw.folder !== "" ? raw.folder : (slash > 0 ? path.slice(0, slash) : "/"),
                file: typeof raw.file === "string" && raw.file !== "" ? raw.file : path.slice(slash + 1),
                size: Number.isFinite(raw.size) ? raw.size : null,
                modifiedAt: Number.isFinite(modifiedAt) ? modifiedAt : null,
                shelf: raw.shelf ?? null,
                searchText: path.toLowerCase(),
            };
        });
}

/**
 * The terms of a search: lower case, split on white space
 *
 * @param {string} query
 * @returns {string[]} empty when there is nothing to search
 */
export function searchTerms(query) {
    return String(query ?? "").trim().toLowerCase().split(/\s+/).filter(Boolean);
}

/**
 * A library folder path without trailing slashes and with a leading one ("Overlord/" → "/Overlord")
 *
 * @param {?string} folder
 * @returns {?string} null for none or for the library root (no restriction)
 */
export function normalizeFolder(folder) {
    if (typeof folder !== "string") {
        return null;
    }
    const trimmed = folder.trim().replace(/\/+$/, "");
    if (trimmed === "") {
        return null;
    }
    return trimmed.startsWith("/") ? trimmed : `/${trimmed}`;
}

/**
 * Whether a folder is the given one or below it ("/Overlord/Extras" is in "/Overlord", "/Overlord 2" is not)
 *
 * @param {string} folder
 * @param {string} scope a normalized folder (normalizeFolder)
 * @returns {boolean}
 */
export function isInFolder(folder, scope) {
    return folder === scope || folder.startsWith(`${scope}/`);
}

/**
 * The files shown: at or below the restriction folder (when there is one), and whose path contains every search
 * term (letter case aside)
 *
 * @param {NewFile[]} files
 * @param {?string} scope a normalized folder (normalizeFolder), null for the whole library
 * @param {string[]} terms searchTerms()
 * @returns {NewFile[]} the same array when nothing filters it
 */
export function filterFiles(files, scope, terms) {
    if (scope === null && terms.length === 0) {
        return files;
    }
    return files.filter(file =>
        (scope === null || isInFolder(file.folder, scope)) && terms.every(term => file.searchText.includes(term))
    );
}

/**
 * The tree node of a file. It is not selectable: a click on its title toggles its checkbox.
 *
 * @param {NewFile} file
 * @returns {TreeNode}
 */
function fileNode(file) {
    return { key: file.key, kind: "file", file, isLeaf: true, selectable: false };
}

/**
 * The "Folders" view: one node per folder, nested at every depth, with the number of files below it; the files
 * under their folder, those at the library root at the top level. Folders come before files, both in natural order
 * (compareNames). A first-level folder carries the shelf its files join (the shelf of the first file that has one).
 *
 * @param {NewFile[]} files
 * @returns {{treeData: TreeNode[], groupKeys: string[]}} the nodes, and the keys of every folder node
 */
export function buildFolderTree(files) {
    const newFolder = (name, path, level) => ({ name, path, level, count: 0, shelf: null, folders: new Map(), files: [] });
    const root = newFolder("", "", 0);

    files.forEach(file => {
        let folder = root;
        file.folder.split("/").filter(Boolean).forEach(segment => {
            let child = folder.folders.get(segment);
            if (!child) {
                child = newFolder(segment, `${folder.path}/${segment}`, folder.level + 1);
                folder.folders.set(segment, child);
            }
            child.count += 1;
            if (child.level === 1 && child.shelf === null && file.shelf) {
                child.shelf = file.shelf;
            }
            folder = child;
        });
        folder.files.push(file);
    });

    const groupKeys = [];
    const nodesOf = folder => [
        ...[...folder.folders.values()]
            .sort((a, b) => compareNames(a.name, b.name))
            .map(child => {
                const key = FOLDER_KEY_PREFIX + child.path;
                groupKeys.push(key);
                return {
                    key,
                    kind: "folder",
                    name: child.name,
                    path: child.path,
                    level: child.level,
                    count: child.count,
                    shelf: child.level === 1 ? child.shelf : null,
                    children: nodesOf(child),
                };
            }),
        ...folder.files
            .slice()
            .sort((a, b) => compareNames(a.file, b.file) || compareNames(a.path, b.path))
            .map(fileNode),
    ];

    return { treeData: nodesOf(root), groupKeys };
}

/**
 * The keys of the folder nodes from the first level down to the given folder ("/A/B" → "d:/A", "d:/A/B"): what to
 * expand to show it
 *
 * @param {?string} folder a normalized folder (normalizeFolder)
 * @returns {string[]}
 */
export function folderKeysTo(folder) {
    if (folder === null) {
        return [];
    }
    const keys = [];
    let path = "";
    folder.split("/").filter(Boolean).forEach(segment => {
        path += `/${segment}`;
        keys.push(FOLDER_KEY_PREFIX + path);
    });
    return keys;
}

/**
 * Newest first, files without a date last; the same date by path in natural order
 */
function compareRecent(a, b) {
    if (a.modifiedAt !== b.modifiedAt) {
        if (a.modifiedAt === null) {
            return 1;
        }
        if (b.modifiedAt === null) {
            return -1;
        }
        return b.modifiedAt - a.modifiedAt;
    }
    return compareNames(a.path, b.path);
}

/**
 * The label of a day group: "Today", "Yesterday", else e.g. "Mon 8 Dec 2026"
 *
 * @param {string} isoDate the day (browser time zone), or UNKNOWN_DAY
 * @param {DateTime} today the start of today
 * @returns {string}
 */
function dayLabel(isoDate, today) {
    if (isoDate === UNKNOWN_DAY) {
        return "Unknown date";
    }
    const day = DateTime.fromISO(isoDate);
    // Rounded: a day across a daylight saving change lasts 23 or 25 hours
    const daysAgo = Math.round(today.diff(day, "days").days);
    if (daysAgo === 0) {
        return "Today";
    }
    if (daysAgo === 1) {
        return "Yesterday";
    }
    return day.setLocale("en-US").toFormat("ccc d LLL yyyy");
}

/**
 * The "Recent" view: the files newest first (by modification time, those without one last), grouped by day in the
 * browser's time zone, one parent node per day
 *
 * @param {NewFile[]} files
 * @param {number} now the current time (milliseconds), for "Today" and "Yesterday"
 * @returns {{treeData: TreeNode[], groupKeys: string[]}} the nodes, and the keys of every day node
 */
export function buildRecentTree(files, now = Date.now()) {
    const today = DateTime.fromMillis(now).startOf("day");
    const groups = [];
    let current = null;
    files.slice().sort(compareRecent).forEach(file => {
        const day = file.modifiedAt === null ? UNKNOWN_DAY : DateTime.fromMillis(file.modifiedAt).toISODate();
        if (current === null || current.day !== day) {
            current = { day, files: [] };
            groups.push(current);
        }
        current.files.push(file);
    });

    const treeData = groups.map(group => ({
        key: DAY_KEY_PREFIX + group.day,
        kind: "day",
        label: dayLabel(group.day, today),
        count: group.files.length,
        children: group.files.map(fileNode),
    }));
    return { treeData, groupKeys: treeData.map(node => node.key) };
}

/**
 * Time of a file on its own, for the "Recent" view where the day is the group: "14:03"
 *
 * @param {number} milliseconds
 * @returns {string}
 */
export function formatFileTime(milliseconds) {
    return DateTime.fromMillis(milliseconds).toFormat("HH:mm");
}

/**
 * Date and time of a file: "8 Dec 2026, 14:03"
 *
 * @param {number} milliseconds
 * @returns {string}
 */
export function formatFileDateTime(milliseconds) {
    return DateTime.fromMillis(milliseconds).setLocale("en-US").toFormat("d LLL yyyy, HH:mm");
}
