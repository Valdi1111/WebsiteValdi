/**
 * The folder open in a file manager, written in the address of its page.
 *
 * The path goes in segments after the address of the file manager, so that it can be read: "/files" + "/Show/Season 1/"
 * is /files/Show/Season%201. A file adds ?file=<name> to the address of its folder, a search ?q=<text>, or ?tags=<ids> for
 * the files with some tags, or both, with &in=folder when it looks only in that folder and not in the whole file manager.
 *
 * One kind of path cannot go there: Caddy answers 404 to every address whose path contains ".php", before the
 * application sees it (docker/caddy/Caddyfile, scripts/setup-server.sh). Such a path goes in ?path= instead.
 *
 * The ids are the ones the server gives: "/a/b/" for a folder, "/a/b.txt" for a file, "/" for the root.
 */

export const ROOT_ID = "/";

const segmentsOf = id => id.split("/").filter(segment => segment !== "");
const folderId = segments => (segments.length === 0 ? ROOT_ID : `/${segments.join("/")}/`);

/**
 * @param {string} id of a file or a folder
 * @returns {string} the id of the folder it is in; the root is in itself
 */
export function parentId(id) {
    return folderId(segmentsOf(id).slice(0, -1));
}

/**
 * The folders to go through to reach an entry, from the root to the one it is in; none for the root
 *
 * @param {string} id
 * @returns {string[]}
 */
export function ancestorIds(id) {
    const segments = segmentsOf(id);
    return segments.map((_, depth) => folderId(segments.slice(0, depth)));
}

/**
 * @param {string} id of a folder
 * @returns {{id: string, key: string, title: string, type: string}} as the server lists it, without its date
 */
export function folderFromId(id) {
    const segments = segmentsOf(id);
    return {
        id: folderId(segments),
        key: `/${segments.join("/")}`,
        title: segments.at(-1) ?? "Root",
        type: "folder",
    };
}

/**
 * Whether `path` is the entry `id`, or is inside it when `id` is a folder
 *
 * @param {string} path
 * @param {string} id
 * @returns {boolean}
 */
export function isWithin(path, id) {
    return id.endsWith("/") ? path.startsWith(id) : path === id;
}

/**
 * An address typed by hand can hold a "%" that encodes nothing: it is taken as it is
 */
function decode(segment) {
    try {
        return decodeURIComponent(segment);
    } catch {
        return segment;
    }
}

/**
 * @param {string} text a search, as it is typed
 * @returns {string} with single spaces, as it goes in the address
 */
export function cleanText(text) {
    return text.trim().replace(/\s+/g, " ");
}

/**
 * The folder and the file an address leads to. It reads the raw pathname and not the parameters of the router, which
 * turn a "%2F" written in a name into a "/".
 *
 * @param {string} base address of the file manager, without a "/" at its end
 * @param {{pathname: string, search: string}} location
 * @returns {{folderId: string, fileName: ?string, query: ?string, tags: number[], inFolder: boolean}} the root for an
 *          address that is not below `base`. A search (a query, tags or both) has no file
 */
export function parseAddress(base, { pathname, search }) {
    const params = new URLSearchParams(search);
    const inPath = pathname.startsWith(`${base}/`)
        ? segmentsOf(pathname.slice(base.length).split("/").map(decode).join("/"))
        : [];
    const query = cleanText(params.get("q") ?? "") || null;
    const tags = [...new Set((params.get("tags") ?? "").split(",").map(Number))].filter(id => Number.isInteger(id) && id > 0);
    const searching = query !== null || tags.length > 0;
    return {
        folderId: folderId(inPath.length > 0 ? inPath : segmentsOf(params.get("path") ?? "")),
        fileName: searching ? null : params.get("file") || null,
        query,
        tags,
        inFolder: searching && params.get("in") === "folder",
    };
}

/**
 * @param {string} base
 * @param {string} link of a page of the site
 * @returns {?string} the id of the folder it opens, null when it is not of this file manager
 */
export function folderOfLink(base, link) {
    const [pathname, search = ""] = link.split("?");
    return pathname === base || pathname.startsWith(`${base}/`) ? parseAddress(base, { pathname, search }).folderId : null;
}

/**
 * The opposite of parseAddress()
 *
 * @param {string} base
 * @param {string} id of a folder
 * @param {{fileName?: ?string, query?: ?string, tags?: number[], inFolder?: boolean}} [show] a file of the folder, or a search
 * @returns {{pathname: string, search: string}}
 */
export function folderAddress(base, id, { fileName = null, query = null, tags = [], inFolder = false } = {}) {
    const path = segmentsOf(id).map(segment => `/${encodeURIComponent(segment)}`).join("");
    const inSearch = /\.php/i.test(id);
    const search = [
        inSearch && `path=${path}`,
        fileName !== null && `file=${encodeURIComponent(fileName)}`,
        query !== null && `q=${encodeURIComponent(query)}`,
        tags.length > 0 && `tags=${tags.join(",")}`,
        (query !== null || tags.length > 0) && inFolder && 'in=folder',
    ].filter(Boolean).join("&");
    return { pathname: inSearch ? base : base + path, search: search && `?${search}` };
}

/**
 * An address to send in a message: the characters that encodeURIComponent() leaves and that chats take for the end of
 * the link or for their own marks are encoded too ("Suzume (2022)" would lose its bracket)
 *
 * @param {string} url
 * @returns {string}
 */
export function shareable(url) {
    return url
        .replace(/[!'()*]/g, character => `%${character.charCodeAt(0).toString(16).toUpperCase()}`)
        .replace(/\.$/, "%2E");
}

/**
 * The nearest folder above `id` that is in the tree
 *
 * @param {{id: string, children: Object[]}[]} tree as GET /folders gives it, below its root
 * @param {string} id
 * @returns {string}
 */
export function nearestInTree(tree, id) {
    let nearest = ROOT_ID;
    let nodes = tree.find(node => node.id === ROOT_ID)?.children ?? [];
    for (const ancestor of ancestorIds(id).slice(1)) {
        const node = nodes.find(({ id: nodeId }) => nodeId === ancestor);
        if (!node) {
            break;
        }
        nearest = ancestor;
        nodes = node.children ?? [];
    }
    return nearest;
}

/**
 * @param {Object[]} tree
 * @param {string} id
 * @returns {boolean} whether the tree has the folder `id`
 */
export function isInTree(tree, id) {
    // Something inside it has it as its nearest folder
    return nearestInTree(tree, `${id}x`) === id;
}
