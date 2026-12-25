import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { formatCount } from "@CoreBundle/format-utils";
import { App } from "antd";
import React from "react";

const MESSAGE_KEY = 'books-file-check';

/**
 * "Check files" of the library pages (admins): asks the server which registered books have no file any more, and says
 * how many. The lists never look at the disk by themselves, so the result lasts until the page is left or checked
 * again. When the library cannot be reached, one message says so and no book is marked: their files are probably fine.
 *
 * @returns {{missingFiles: Set<number>, checking: boolean, checkFiles: (shown?: number[]) => void,
 *            forgetMissing: (ids: number[]) => void}} missingFiles: the ids of the books without file, of the whole
 *          library; shown: the ids of the books of a page that shows only a part of the library, to say how many of
 *          them are missing; forgetMissing: takes out books whose file was read since (or that were deleted)
 */
export default function useFileCheck() {
    const api = useBackendApi();
    const { message } = App.useApp();
    const [missingFiles, setMissingFiles] = React.useState(() => new Set());
    const [checking, setChecking] = React.useState(false);

    const checkFiles = React.useCallback((shown = null) => {
        const say = (type, content, duration = 6) => message.open({ key: MESSAGE_KEY, type, content, duration });

        setChecking(true);
        say('loading', "Checking the files...", 0);
        api
            .books()
            .fileStatus()
            .then(res => {
                const missing = new Set(res.data.missing);
                setMissingFiles(missing);
                if (!res.data.library_available) {
                    say('warning', "The library cannot be reached: its disk may not be mounted. No book was checked.");
                } else if (missing.size === 0) {
                    say('success', "Every book has its file");
                } else if (shown === null) {
                    say('warning', `${formatCount(missing.size, 'book')} without file: marked "File missing" in the list`);
                } else {
                    const here = shown.filter(id => missing.has(id)).length;
                    say('warning', `${formatCount(here, 'book')} without file here, ${missing.size.toLocaleString()} in the whole library`);
                }
            }, err => {
                console.error("Could not check the files:", err);
                say('error', err.response?.data?.detail || "The files could not be checked");
            })
            .finally(() => setChecking(false));
    }, [api, message]);

    const forgetMissing = React.useCallback(ids => setMissingFiles(previous => (
        ids.some(id => previous.has(id)) ? new Set([...previous].filter(id => !ids.includes(id))) : previous
    )), []);

    return { missingFiles, checking, checkFiles, forgetMissing };
}
