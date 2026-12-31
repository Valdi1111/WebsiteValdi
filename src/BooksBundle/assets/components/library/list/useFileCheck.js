import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { formatCount } from "@CoreBundle/format-utils";
import { App } from "antd";
import React from "react";

const MESSAGE_KEY = 'books-file-check';

/**
 * "Check files" of the library pages (admins): the server looks for the file of every registered book and saves which ones
 * are missing, and a message says how many. The lists never look at the disk by themselves. When the library cannot be
 * reached, the message says so and nothing changes: the files are probably fine.
 *
 * @param {() => void} reload loads the list of the page again, after a check
 * @returns {{checking: boolean, checkFiles: (shown?: number[]) => void}} shown: the ids of the books of a page that shows
 *          only a part of the library, to say how many of them are missing
 */
export default function useFileCheck(reload) {
    const api = useBackendApi();
    const { message } = App.useApp();
    const [checking, setChecking] = React.useState(false);

    const checkFiles = React.useCallback((shown = null) => {
        const say = (type, content, duration = 6) => message.open({ key: MESSAGE_KEY, type, content, duration });

        setChecking(true);
        say('loading', "Checking the files...", 0);
        api
            .books()
            .checkFiles()
            .then(res => {
                const missing = new Set(res.data.missing);
                reload();
                if (!res.data.library_available) {
                    say('warning', "The library cannot be reached: its disk may not be mounted. No book was checked.");
                } else if (missing.size === 0) {
                    say('success', "Every book has its file");
                } else if (shown === null) {
                    say('warning', `${formatCount(missing.size, 'book')} without file: marked "Not on the disk" in the list`);
                } else {
                    const here = shown.filter(id => missing.has(id)).length;
                    say('warning', `${formatCount(here, 'book')} without file here, ${missing.size.toLocaleString()} in the whole library`);
                }
            }, err => {
                console.error("Could not check the files:", err);
                say('error', err.response?.data?.detail || "The files could not be checked");
            })
            .finally(() => setChecking(false));
    }, [api, message, reload]);

    return { checking, checkFiles };
}
