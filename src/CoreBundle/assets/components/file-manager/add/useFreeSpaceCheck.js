import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { formatBytes } from "@CoreBundle/format-utils";
import { App } from "antd";
import React from "react";

/**
 * Whether the files chosen together fit on the disk of the open folder, with the ones still on their way. The server
 * checks one file at a time: a folder too large for the disk would start, fill it and fail halfway.
 *
 * @param {Object[]} fileList of the antd Upload
 * @returns {(files: File[]) => Promise<boolean>} for its `beforeUpload`, which is called for each file with the same
 *          list: the server is asked once, and there is one message
 */
export default function useFreeSpaceCheck(fileList) {
    const { api, selectedFolder } = useFileManager();
    const { message } = App.useApp();
    const last = React.useRef({});

    const check = async files => {
        const uploading = fileList.filter(file => file.status === "uploading");
        const size = files.reduce((sum, file) => sum + file.size, 0)
            + uploading.reduce((sum, file) => sum + file.size * (1 - (file.percent ?? 0) / 100), 0);
        try {
            const { free } = (await api.fmInfo(selectedFolder.id)).data.stats;
            if (size > free) {
                message.error(`There is not enough free space on the disk: ${formatBytes(size)} to upload, ${formatBytes(free)} free.`);
                return false;
            }
        } catch {
            // The upload itself gives the reason
        }
        return true;
    };

    return files => {
        if (last.current.files !== files) {
            last.current = { files, fits: check(files) };
        }
        return last.current.fits;
    };
}
