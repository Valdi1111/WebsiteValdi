import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import EntryIcon from "@CoreBundle/components/file-manager/files/EntryIcon";
import { fetchThumbnail, isLoaded, loadImage, loadThumbnail } from "@CoreBundle/components/file-manager/files/thumbnailQueue";
import React from "react";

/**
 * The thumbnail of an image or a video, as large as the box around it allows. Its icon until the picture is here, and
 * for good when there is none; always the icon for the other files and the folders.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 * @param {number} size of the icon, in px
 */
export default function EntryThumbnail({ entry, size }) {
    const { api } = useFileManager();
    // The server makes no thumbnail of a drawing, which the browser shows at any size
    const isDrawing = entry.type === "image" && entry.extension.toLowerCase() === "svg";
    let url = null;
    if (entry.type === "image" || entry.type === "video") {
        url = isDrawing ? api.fmDirectUrl(entry.id) : api.fmThumbnailUrl(entry);
    }

    const [shown, setShown] = React.useState(() => isLoaded(url) ? url : null);
    React.useEffect(() => {
        if (url !== null && !isLoaded(url)) {
            return loadThumbnail(url, isDrawing ? loadImage : fetchThumbnail, () => setShown(url));
        }
        setShown(url);
    }, [url, isDrawing]);

    return url !== null && shown === url
        ? <img src={url} alt="" draggable={false} style={{ maxWidth: "100%", maxHeight: "100%", objectFit: "contain" }}/>
        : <EntryIcon entry={entry} size={size}/>;
}
