import { errorDetail } from "@CoreBundle/api-utils";

// PHP takes 256 MB in one request (upload_max_filesize). Much less, so that little is sent again when a part fails
const PART_SIZE = 32 * 1024 * 1024;
// Seconds before each new try of a part
const RETRIES = [1, 2, 4, 8, 16];
// A file on its way keeps one of the few PHP processes of the server busy: with a folder of episodes sent all together
// the rest of the site would wait for the end
const AT_ONCE = 2;

const waiting = new Set();
let running = 0;

function next() {
    while (running < AT_ONCE && waiting.size > 0) {
        const [send] = waiting;
        waiting.delete(send);
        running++;
        send().finally(() => {
            running--;
            next();
        });
    }
}

const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, "0")).join("");

/**
 * A part that fails is sent again, unless the server refused it (a name in use, the disk not mounted): it would do so again.
 */
async function withRetries(send, signal) {
    for (const seconds of RETRIES) {
        try {
            return await send();
        } catch (error) {
            const status = error.response?.status;
            if (signal.aborted || (status && (status < 500 || status === 503))) {
                throw error;
            }
        }
        await new Promise(resolve => setTimeout(resolve, seconds * 1000));
        signal.throwIfAborted();
    }
    return send();
}

async function upload(api, folderId, file, data, onProgress, signal) {
    const progress = sent => onProgress({ percent: file.size ? Math.min(sent / file.size, 1) * 100 : 100 });
    if (file.size <= PART_SIZE) {
        await api.fmUpload(folderId, { ...data, file }, { signal, onUploadProgress: ({ loaded }) => progress(loaded) });
        return;
    }

    const id = newId();
    try {
        for (let offset = 0; offset < file.size; offset += PART_SIZE) {
            const part = file.slice(offset, offset + PART_SIZE);
            await withRetries(() => api.fmUploadPart(
                folderId,
                { ...data, upload: id, offset, size: file.size, file: part },
                { signal, onUploadProgress: ({ loaded }) => progress(offset + Math.min(loaded, part.size)) },
            ), signal);
        }
    } catch (error) {
        // What the server has so far. If this fails too, it goes away with an upload of the next days
        api.fmUploadCancel(folderId, { ...data, upload: id }).catch(() => {});
        throw error;
    }
}

/**
 * Sends a file to a folder, for the `customRequest` of the antd Upload: a small one in one request, a large one in parts,
 * with the progress of the whole file. Two files are sent at a time, the others wait for their turn.
 *
 * @param {import("@CoreBundle/components/file-manager/FileManagerApi").FileManagerAPI} api
 * @param {string} folderId
 * @param {Object} options of customRequest. `data` has the name of the file (`original_path`), with its folders when a
 *        folder is uploaded
 * @returns {{abort: () => void}} what antd calls when the file is removed from the list, or the list is closed
 */
export default function uploadFile(api, folderId, { file, data, onProgress, onSuccess, onError }) {
    const controller = new AbortController();
    const send = () => upload(api, folderId, file, data, onProgress, controller.signal).then(
        () => onSuccess(),
        error => {
            if (!controller.signal.aborted) {
                onError(error, { detail: errorDetail(error) });
            }
        },
    );
    waiting.add(send);
    next();
    return {
        abort: () => {
            waiting.delete(send);
            controller.abort();
        },
    };
}
