import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { tagsOf } from "@CoreBundle/components/file-manager/tags/fileTags";
import TagDot from "@CoreBundle/components/file-manager/tags/TagDot";
import { Tag } from "antd";
import React from "react";
import "./FileTags.css";

const SHOWN = 3;

/**
 * The first tags of a file or a folder in a list, and how many more there are: the colors alone, or the names too where
 * there is room for them (FileTags.css). All the names are in the tooltip, which is the one of the browser: a list can
 * have thousands of these.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 */
export default function EntryTags({ entry }) {
    const { tags } = useFileManager();
    const own = tagsOf(tags, entry.tags);
    if (own.length === 0) {
        return null;
    }

    const label = `Tags: ${own.map(({ name }) => name).join(', ')}`;
    return <span className="fm-tags" role="img" aria-label={label} title={label}>
        {own.slice(0, SHOWN).map(({ id, name, color }) => <React.Fragment key={id}>
            <TagDot color={color}/>
            <Tag className="fm-tag-chip" color={color}>{name}</Tag>
        </React.Fragment>)}
        {own.length > SHOWN && <span className="fm-tags-more">+{own.length - SHOWN}</span>}
    </span>;
}
