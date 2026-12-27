import React from "react";

/**
 * Where the user left the videos and the audios of the open folder, by id. It lives outside the state of the page: a
 * player saves its position every few seconds, and only the mark of its file has to change, not the whole table.
 *
 * @typedef {Object} Positions
 * @property {(id: string) => ?import("@CoreBundle/components/playback/playback").SavedPosition} get
 * @property {(id: string, saved: import("@CoreBundle/components/playback/playback").SavedPosition) => void} set
 * @property {(files: Array<{id: string, position: number, duration: number}>) => void} replace
 * @property {(listener: () => void) => (() => void)} subscribe for useSyncExternalStore()
 */

/** @returns {Positions} */
function createPositions() {
    let saved = new Map();
    const listeners = new Set();
    const notify = () => listeners.forEach(listener => listener());
    return {
        get: id => saved.get(id) ?? null,
        set: (id, position) => {
            saved.set(id, position);
            notify();
        },
        replace: files => {
            saved = new Map(files.map(({ id, position, duration }) => [id, { position, duration }]));
            notify();
        },
        subscribe: listener => {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
    };
}

const isPlayable = file => file.type === "video" || file.type === "audio";

/**
 * Loads the positions of a folder each time its files are loaded, when some of them can be played.
 *
 * @param {Object} api
 * @param {?string} folderId
 * @param {Object[]} files of the folder; none until they are here
 * @returns {Positions} always the same object
 */
export default function usePositions(api, folderId, files) {
    const [positions] = React.useState(createPositions);

    React.useEffect(() => {
        if (!files.some(isPlayable)) {
            return undefined;
        }
        let active = true;
        // Without them the files only miss their marks
        api.fmPositions(folderId).then(res => active && positions.replace(res.data), () => {});
        return () => {
            active = false;
        };
    }, [api, folderId, files, positions]);

    return positions;
}
