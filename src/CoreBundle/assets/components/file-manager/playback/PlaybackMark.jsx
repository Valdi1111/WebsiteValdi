import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import PlaybackProgress from "@CoreBundle/components/playback/PlaybackProgress";
import React from "react";

/**
 * How much of a video or an audio of the open folder the user played: nothing when it was never started.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 */
export default function PlaybackMark({ entry }) {
    const { positions, isMobile } = useFileManager();
    const saved = React.useSyncExternalStore(positions.subscribe, () => positions.get(entry.id));
    // On a phone the tooltip would stay open over the drawer of the preview
    return saved && <PlaybackProgress saved={saved} type={entry.type} tooltip={!isMobile}/>;
}
