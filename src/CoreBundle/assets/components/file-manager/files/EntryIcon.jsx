import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { FolderFilled } from "@ant-design/icons";
import React from "react";

/**
 * The icon of a file, by its type and extension, or of a folder
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 * @param {number} [size] px
 */
export default function EntryIcon({ entry, size = 24 }) {
    const { api } = useFileManager();
    return entry.type === "folder"
        ? <FolderFilled style={{ fontSize: size, color: "#faad14", flexShrink: 0 }} />
        : <img
            src={api.fmIconUrl("small", entry.type, entry.extension)}
            alt=""
            style={{ width: size, height: size, objectFit: "contain", flexShrink: 0 }}
        />;
}
