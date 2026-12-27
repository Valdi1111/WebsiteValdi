import CoverCard from "@MangaBundle/components/CoverCard";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { formatCount } from "@CoreBundle/format-utils";
import { CheckOutlined, EditOutlined, ReadOutlined, UndoOutlined } from "@ant-design/icons";
import { Typography } from "antd";
import { useNavigate } from "react-router";
import React from "react";

/**
 * A volume or a chapter in the page of its series. The cover opens the reader, where the user left it.
 *
 * Memoized: selecting a part renders its card only.
 *
 * @param {Object} props
 * @param {Object} props.part Part
 * @param {boolean} props.repeated another part of the same folder has the same label: the name of the file tells them apart
 * @param {(part: Object, read: boolean) => void} props.onMark must be stable, as the next two
 * @param {?(part: Object) => void} props.onEdit null for who is not an admin
 * @param {(id: number, options: {range: boolean}) => void} props.onSelect
 * @param {boolean} props.selecting
 * @param {boolean} props.selected
 */
function PartCard({ part, repeated, onMark, onEdit, onSelect, selecting, selected }) {
    const navigate = useNavigate();
    const { paths } = useLibrary();
    const { id, label, path, name, folder, error, page_count: count, progress } = part;
    const read = Boolean(progress?.finished);
    const place = repeated ? [folder, name].filter(Boolean).join('/') : folder;
    const pages = progress && !read ? `Page ${progress.page} / ${count}` : formatCount(count, 'page');

    const menu = [
        !error && { key: 'read', label: 'Read', icon: <ReadOutlined/>, onClick: () => navigate(paths.part(id)) },
        read
            ? { key: 'unread', label: 'Mark as unread', icon: <UndoOutlined/>, onClick: () => onMark(part, false) }
            : { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, onClick: () => onMark(part, true) },
        onEdit && { key: 'edit', label: 'Edit', icon: <EditOutlined/>, onClick: () => onEdit(part) },
    ].filter(Boolean);

    // A card cuts its lines, and the names often differ only at their end
    const placeStyle = repeated ? { whiteSpace: 'normal', overflowWrap: 'anywhere' } : undefined;

    return <CoverCard
        to={error ? null : paths.part(id)}
        coverUrl={error ? null : part.cover_url}
        title={label}
        hint={path || undefined}
        subtitle={<>{error ? 'Cannot be read' : pages}{place && <><br/><span style={placeStyle}>{place}</span></>}</>}
        fraction={progress ? progress.page / Math.max(count, 1) : 0}
        read={read}
        icon={error ? null : <ReadOutlined/>}
        menu={menu}
        selecting={selecting}
        selected={selected}
        onSelect={range => onSelect(id, { range })}
    >
        {error && <Typography.Text type="danger" style={{ fontSize: 12 }}>{error}</Typography.Text>}
    </CoverCard>;
}

export default React.memo(PartCard);
