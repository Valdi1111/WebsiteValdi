import { folderFromId, parentId, ROOT_ID } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import EntryIcon from "@CoreBundle/components/file-manager/files/EntryIcon";
import EntryThumbnail from "@CoreBundle/components/file-manager/files/EntryThumbnail";
import FilesTableRowDropdown from "@CoreBundle/components/file-manager/files/FilesTableRowDropdown";
import EntryTags from "@CoreBundle/components/file-manager/tags/EntryTags";
import { FROM_PAGE } from "@CoreBundle/components/file-manager/useFolderAddress";
import { withoutAccents } from "@CoreBundle/components/file-manager/search/searchText";
import { formatBytes, formatDateFromTimestamp } from "@CoreBundle/format-utils";
import { MoreOutlined } from "@ant-design/icons";
import { Button, Checkbox, theme as antdTheme, Typography } from "antd";
import React from "react";
import Highlighter from "react-highlight-words";
import { Link } from "react-router";

/**
 * A file or a folder found by the search: its icon, its name, the folder it is in (a link that opens it, with the file
 * highlighted), size and date, and the menu of a table row. A right click opens the menu too. The words searched are
 * marked in the name and in the folder, since the folders above count too. When the files are shown as a grid, an image or
 * a video has its thumbnail in place of the icon.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 * @param {string[]} words the words searched
 * @param {boolean} shown it is the one in the preview
 * @param {boolean} selectable with a checkbox
 * @param {boolean} selected
 * @param {(event: Object) => void} onSelect
 * @param {(event: Object) => void} onClick
 * @param {(event: Object) => void} onDoubleClick
 */
export default function SearchResultCard({ entry, words, shown, selectable, selected, onSelect, onClick, onDoubleClick }) {
    const { addressOf, view } = useFileManager();
    const { token } = antdTheme.useToken();

    const isFolder = entry.type === 'folder';
    const folder = folderFromId(parentId(entry.id));
    const path = folder.id === ROOT_ID ? 'Root' : folder.key.slice(1).replaceAll('/', ' / ');
    const stop = event => event.stopPropagation();

    const marked = text => <Highlighter
        searchWords={words}
        autoEscape
        sanitize={withoutAccents}
        // One character for each letter, or the marks would be out of place
        textToHighlight={text.normalize('NFC')}
        highlightStyle={{ background: token.controlItemBgActiveHover, color: 'inherit', borderRadius: 3 }}
    />;

    return <FilesTableRowDropdown row={entry} inResults>
        <li
            className={['fm-result', shown && 'is-shown', selected && 'is-selected'].filter(Boolean).join(' ')}
            onClick={onClick}
            onDoubleClick={onDoubleClick}
        >
            {selectable && <Checkbox
                checked={selected}
                onClick={stop}
                onChange={onSelect}
                aria-label={`Select ${entry.title}`}
            />}
            {view === 'grid'
                ? <div className="fm-result-picture"><EntryThumbnail entry={entry} size={28}/></div>
                : <EntryIcon entry={entry} size={28}/>}
            <div className="fm-result-text">
                <button type="button" className="fm-result-name" title={entry.title}>
                    {marked(entry.title)}
                </button>
                <Link
                    className="fm-result-path"
                    to={addressOf(folder, isFolder ? null : entry.title)}
                    state={FROM_PAGE}
                    title={`Open folder: ${path}`}
                    onClick={stop}
                    onDoubleClick={stop}
                >
                    <bdi dir="ltr">{folder.id === ROOT_ID ? path : marked(path)}</bdi>
                </Link>
                <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12, lineHeight: 1.5 }}>
                    {!isFolder && `${formatBytes(entry.size)} · `}{formatDateFromTimestamp(entry.date)}{' '}
                    <EntryTags entry={entry}/>
                </Typography.Text>
            </div>
            <div onClick={stop} onDoubleClick={stop}>
                <FilesTableRowDropdown row={entry} trigger={['click']} inResults>
                    <Button
                        type="text"
                        size="small"
                        icon={<MoreOutlined style={{ fontSize: 18 }}/>}
                        aria-label={`Actions on ${entry.title}`}
                    />
                </FilesTableRowDropdown>
            </div>
        </li>
    </FilesTableRowDropdown>;
}
