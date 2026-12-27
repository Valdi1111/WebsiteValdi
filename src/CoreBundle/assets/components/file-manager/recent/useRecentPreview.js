import React from "react";

// Long enough to leave out the files that are only clicked on, one after the other
const LOOKED_AT_AFTER = 2000;

/**
 * Adds the file in the preview to the recent ones, once it was looked at for a moment. A video or an audio is added when it
 * is played (trackPlayback).
 *
 * @param {Object} api
 * @param {?import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} file
 */
export default function useRecentPreview(api, file) {
    const id = file && !["folder", "video", "audio"].includes(file.type) ? file.id : null;
    React.useEffect(() => {
        if (id === null) {
            return undefined;
        }
        const timer = setTimeout(() => api.fmAddRecent(id).catch(() => {}), LOOKED_AT_AFTER);
        return () => clearTimeout(timer);
    }, [api, id]);
}
