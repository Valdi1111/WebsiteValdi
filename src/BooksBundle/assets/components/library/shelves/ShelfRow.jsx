import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { FolderOpenOutlined, InboxOutlined } from "@ant-design/icons";
import { Flex, Progress, Tag, theme as antdTheme, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {Object} ShelfSummary a row of GET …/shelves
 * @property {?number} id null for the books in no shelf
 * @property {?string} name
 * @property {?string} path
 * @property {number} books_count
 * @property {number} read_count
 * @property {number} reading_count
 * @property {number} folders_count
 * @property {?string} last_read
 * @property {?string} last_added
 * @property {?number} cover_book_id the first book that has a cover
 * @property {?string} cover_url its thumbnail, null until it is made
 * @property {number} new_volumes_count volumes of the series that came out after the last one of the shelf
 */

/**
 * "12 books · 2 folders"
 * @param {ShelfSummary} shelf
 */
function countsLabel(shelf) {
    const parts = [`${shelf.books_count} ${shelf.books_count === 1 ? 'book' : 'books'}`];
    if (shelf.folders_count > 0) {
        parts.push(`${shelf.folders_count} ${shelf.folders_count === 1 ? 'folder' : 'folders'}`);
    }
    return parts.join(' · ');
}

/**
 * "3 read · 1 reading", or "Not started"
 * @param {ShelfSummary} shelf
 */
function progressLabel(shelf) {
    const parts = [];
    if (shelf.read_count > 0) {
        parts.push(`${shelf.read_count} read`);
    }
    if (shelf.reading_count > 0) {
        parts.push(`${shelf.reading_count} reading`);
    }
    return parts.length ? parts.join(' · ') : 'Not started';
}

/**
 * One shelf of the shelves index: its cover (the first book that has one), name, new volumes, counts and what the user
 * has read of it, as a link to the shelf page. The books in no shelf get the same row, with an inbox icon.
 *
 * @param {ShelfSummary} shelf
 */
export default function ShelfRow({ shelf }) {
    const { token } = antdTheme.useToken();
    const { paths } = useLibrary();
    const [hover, setHover] = React.useState(false);
    const notInShelves = shelf.id === null;
    const percent = shelf.books_count ? Math.round(shelf.read_count / shelf.books_count * 100) : 0;

    return <Link
        to={paths.shelf(notInShelves ? 'none' : shelf.id)}
        onMouseEnter={() => setHover(true)}
        onMouseLeave={() => setHover(false)}
        style={{
            display: 'flex',
            gap: 12,
            alignItems: 'center',
            padding: 8,
            minWidth: 0,
            color: 'inherit',
            borderRadius: token.borderRadiusLG,
            border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            background: hover ? token.colorFillTertiary : token.colorBgContainer,
            transition: 'background 0.15s',
        }}
    >
        <div style={{
            flex: 'none',
            width: 48,
            aspectRatio: '2 / 3',
            borderRadius: 4,
            overflow: 'hidden',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            fontSize: 20,
            color: token.colorTextSecondary,
            background: token.colorFillSecondary,
        }}>
            {notInShelves
                ? <InboxOutlined/>
                : shelf.cover_url
                    ? <img src={shelf.cover_url} alt="" loading="lazy" style={{ width: '100%', height: '100%', objectFit: 'cover' }}/>
                    : <FolderOpenOutlined/>}
        </div>
        <Flex vertical style={{ minWidth: 0, flex: 1 }}>
            <Flex align="center" gap={8}>
                <Text strong ellipsis title={notInShelves ? undefined : shelf.path} style={{ minWidth: 0 }}>
                    {notInShelves ? 'Not in shelves' : shelf.name}
                </Text>
                {shelf.new_volumes_count > 0 && <Tag
                    color="gold"
                    title="Volumes that came out after the last one of this shelf"
                    style={{ marginInlineEnd: 0, flex: 'none' }}
                >
                    {shelf.new_volumes_count} new
                </Tag>}
            </Flex>
            <Text type="secondary" ellipsis style={{ fontSize: 12 }}>
                {notInShelves ? `${countsLabel(shelf)} without a shelf` : countsLabel(shelf)}
            </Text>
            <Flex align="center" gap={8}>
                <Progress
                    percent={percent}
                    showInfo={false}
                    size="small"
                    strokeColor={token.colorSuccess}
                    style={{ flex: 1, margin: 0, maxWidth: 160 }}
                />
                <Text type="secondary" style={{ fontSize: 12, whiteSpace: 'nowrap' }}>{progressLabel(shelf)}</Text>
            </Flex>
        </Flex>
    </Link>;
}
