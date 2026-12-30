import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import RelinkDrawer from "@CoreBundle/components/libraries/RelinkDrawer";
import { formatCount } from "@CoreBundle/format-utils";
import React from "react";

/**
 * "Relink" of a shelf whose folder was renamed: the other folders at the root of the library.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {{id: number, name: string, path: string}} props.shelf the missing one
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {() => void} props.onSaved
 */
export default function RelinkShelfDrawer({ shelf, onSaved, ...props }) {
    const api = useBackendApi();
    const { refresh } = useActivities();
    const load = () => api.shelves().getRelinkCandidates(shelf.id).then(({ data }) => data.candidates.map(({ id, title, path, files_count: files, matches }) => ({
        id,
        title,
        note: `${path}, ${formatCount(files, 'file')}, ${matches.toLocaleString()} in common`,
    })));

    return <RelinkDrawer
        title={`Relink “${shelf.name}”`}
        path={shelf.path}
        note="The folder is gone from the disk. The shelf goes on with the chosen one, and each of its books with the same file there. When that folder has a shelf already, that one goes from the site, and its books pass to this one. What is not found there stays missing."
        load={load}
        relink={target => api.shelves().relink(shelf.id, target)}
        onSaved={() => {
            // The metadata of its books are read again by the worker
            refresh();
            onSaved();
        }}
        {...props}
    />;
}
