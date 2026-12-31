import { hasUnknownTags } from "@CoreBundle/components/file-manager/tags/fileTags";
import React from "react";

/**
 * All the tags of a file manager, by name. They are loaded with the page, and again when a file has one that is not
 * among them.
 *
 * @param {Object} api
 * @param {Object[]} files of the open folder
 * @returns {{
 *     tags: import("@CoreBundle/components/file-manager/tags/fileTags").FileTag[],
 *     setTags: (tags: import("@CoreBundle/components/file-manager/tags/fileTags").FileTag[]) => void,
 *     reloadTags: () => void,
 * }} `setTags`: with the ones of an answer of the server. The functions are stable
 */
export default function useFileTags(api, files) {
    const [tags, setTags] = React.useState([]);
    const loading = React.useRef(false);

    const reloadTags = React.useCallback(() => {
        loading.current = true;
        // Without them the files only miss their tags
        api.fmTags().then(res => setTags(res.data), () => {}).finally(() => {
            loading.current = false;
        });
    }, [api]);

    React.useEffect(reloadTags, [reloadTags]);

    React.useEffect(() => {
        if (!loading.current && hasUnknownTags(tags, files)) {
            reloadTags();
        }
    }, [files]);

    return { tags, setTags, reloadTags };
}
