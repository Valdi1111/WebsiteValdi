import React from "react";

const STORAGE_KEY = "files.view";

/**
 * How the files are shown, as a list or as a grid with thumbnails: kept per browser (localStorage), the same for every
 * file manager of the site.
 *
 * @returns {["list"|"grid", (view: "list"|"grid") => void]}
 */
export default function useFilesView() {
    const [view, setView] = React.useState(() => localStorage.getItem(STORAGE_KEY) === "grid" ? "grid" : "list");

    const change = React.useCallback(next => {
        localStorage.setItem(STORAGE_KEY, next);
        setView(next);
    }, []);

    return [view, change];
}
