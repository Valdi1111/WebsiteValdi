import EntryThumbnail from "@CoreBundle/components/file-manager/files/EntryThumbnail";
import FilesTableRowDropdown from "@CoreBundle/components/file-manager/files/FilesTableRowDropdown";
import PlaybackMark from "@CoreBundle/components/file-manager/playback/PlaybackMark";
import EntryTags from "@CoreBundle/components/file-manager/tags/EntryTags";
import { formatBytes, formatDateFromTimestamp } from "@CoreBundle/format-utils";
import { MoreOutlined } from "@ant-design/icons";
import { Button, Checkbox, Empty, Flex, Spin, theme as antdTheme } from "antd";
import React from "react";
import "./FilesGrid.css";

const NOTHING = new Set();
const stop = event => event.stopPropagation();

/**
 * One file or folder. Far from the view only its name is there, which the browser can still search in the page.
 */
const FileCard = React.memo(function FileCard({ entry, near, shown, selected, selectable, onSelect, onClick, onDoubleClick }) {
    const card = <div
        className={["fm-card", shown && "is-shown", selected && "is-selected"].filter(Boolean).join(" ")}
        title={entry.title}
        onClick={event => onClick(entry, event)}
        onDoubleClick={event => onDoubleClick(entry, event)}
    >
        <div className="fm-card-picture">
            {near && <EntryThumbnail entry={entry} size={56}/>}
            {near && <div className="fm-card-mark"><PlaybackMark entry={entry}/></div>}
            {near && <div className="fm-card-tags"><EntryTags entry={entry}/></div>}
        </div>
        <div className="fm-card-name">{entry.title}</div>
        <div className="fm-card-info">
            {near && (entry.type === "folder" ? formatDateFromTimestamp(entry.date) : formatBytes(entry.size))}
        </div>
        {near && selectable && <Checkbox
            className="fm-card-checkbox"
            checked={selected}
            onClick={stop}
            onDoubleClick={stop}
            onChange={event => onSelect(entry, event.nativeEvent)}
            aria-label={`Select ${entry.title}`}
        />}
        {near && <div className="fm-card-menu" onClick={stop} onDoubleClick={stop}>
            <FilesTableRowDropdown row={entry} trigger={["click"]}>
                <Button
                    type="text"
                    size="small"
                    icon={<MoreOutlined style={{ fontSize: 18 }}/>}
                    aria-label={`Actions on ${entry.title}`}
                />
            </FilesTableRowDropdown>
        </div>}
    </div>;

    return <li data-row-key={entry.id}>
        {near ? <FilesTableRowDropdown row={entry}>{card}</FilesTableRowDropdown> : card}
    </li>;
});

/**
 * The rows of the files table as cards with thumbnails, under its header: FilesTable gives the rows, sorted and filtered,
 * the selection and what a click does, so both views work the same.
 *
 * Thumbnails, menus and checkboxes are only on the cards near the view: a folder can have thousands of files.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry[]} rows
 * @param {boolean} loading
 * @param {?string} shownId the file in the preview
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {boolean} selectable with the checkboxes
 * @param {(entry: Object, event: Object, rows: Object[]) => void} onClick
 * @param {(entry: Object, event: Object) => void} onDoubleClick
 */
export default function FilesGrid({ rows, loading, shownId, selection, selectable, onClick, onDoubleClick }) {
    const { token } = antdTheme.useToken();
    const box = React.useRef(null);
    const [near, setNear] = React.useState(NOTHING);

    React.useEffect(() => {
        let ids = NOTHING;
        const observer = new IntersectionObserver(changes => {
            ids = new Set(ids);
            changes.forEach(({ target, isIntersecting }) => ids[isIntersecting ? "add" : "delete"](target.dataset.rowKey));
            setNear(ids);
        }, { root: box.current, rootMargin: "300px 0px" });
        box.current.querySelectorAll("li[data-row-key]").forEach(card => observer.observe(card));
        return () => observer.disconnect();
    }, [rows]);

    // The cards are memoized, so what they call never changes
    const latest = React.useRef();
    latest.current = { rows, onClick, onDoubleClick };
    const handleClick = React.useCallback((entry, event) => latest.current.onClick(entry, event, latest.current.rows), []);
    const handleDoubleClick = React.useCallback((entry, event) => latest.current.onDoubleClick(entry, event), []);
    const { toggle } = selection;
    const handleSelect = React.useCallback(
        (entry, event) => toggle(entry.id, { range: event.shiftKey, shown: latest.current.rows.map(row => row.id) }),
        [toggle],
    );

    return <div
        ref={box}
        className="fm-grid-box"
        style={{
            "--fm-card-border": token.colorBorderSecondary,
            "--fm-card-active": token.colorPrimaryBorder,
            "--fm-card-picture": token.colorFillQuaternary,
            "--fm-card-info": token.colorTextSecondary,
        }}
    >
        {rows.length === 0 && <Flex align="center" justify="center" style={{ padding: 48 }}>
            {loading ? <Spin/> : <Empty image={Empty.PRESENTED_IMAGE_SIMPLE}/>}
        </Flex>}
        <ul className="fm-grid">
            {rows.map(entry => <FileCard
                key={entry.id}
                entry={entry}
                near={near.has(entry.id)}
                shown={entry.id === shownId}
                selected={selection.keys.has(entry.id)}
                selectable={selectable}
                onSelect={handleSelect}
                onClick={handleClick}
                onDoubleClick={handleDoubleClick}
            />)}
        </ul>
    </div>;
}
