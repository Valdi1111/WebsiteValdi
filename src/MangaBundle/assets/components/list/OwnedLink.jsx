import { formatCount } from "@CoreBundle/format-utils";
import { libraryPaths } from "@MangaBundle/utils/paths";
import { Link } from "react-router";
import React from "react";

/**
 * "12 volumes", "3 volumes, 40 chapters": how much the user owns of an entry of the list. It leads to the series, or to
 * the shelf on the site of the books for who can open it.
 *
 * @param {{kind: string, id: ?number, library_id: ?number, volumes: number, chapters: number, url: ?string}} owned Owned
 */
export default function OwnedLink({ owned }) {
    const { kind, id, library_id: libraryId, volumes, chapters, url } = owned;
    const text = [
        (volumes > 0 || chapters === 0) && formatCount(volumes, "volume"),
        chapters > 0 && formatCount(chapters, "chapter"),
    ].filter(Boolean).join(", ");
    // The row around it opens the detail
    const stop = event => event.stopPropagation();

    if (kind === "series") {
        return <Link to={libraryPaths(libraryId).series(id)} onClick={stop}>{text}</Link>;
    }
    return url ? <a href={url} onClick={stop}>{text}</a> : text;
}
