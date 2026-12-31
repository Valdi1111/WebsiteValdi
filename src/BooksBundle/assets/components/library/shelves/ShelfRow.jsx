import { MissingCover, MissingTag } from "@BooksBundle/components/library/item/Missing";
import ShelfNewVolumes from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { DeleteOutlined, FolderOpenOutlined, InboxOutlined, LinkOutlined, MoreOutlined } from "@ant-design/icons";
import { Button, Dropdown, Flex, Progress, theme as antdTheme, Typography } from "antd";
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
 * @property {?number} cover_book_id the book of the cover: the first volume of the main series, or the first book
 * @property {?string} cover_url its thumbnail, null until it is made
 * @property {{title: string, date: string}[]} new_volumes of the series, after the last one of the shelf
 * @property {{title: string, date: string}[]} skipped_volumes the ones that the shelf does not have, before the last one
 * @property {boolean} missing its folder is gone from the disk
 * @property {number} missing_count books whose file is gone from the disk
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
 * One shelf of the shelves index: its cover, name, new and skipped volumes, counts and what the user has read of it, as a
 * link to the shelf page. The books in no shelf get the same row, with an inbox icon. One that is missing on the disk offers
 * "Relink" and "Delete" to the admins.
 *
 * @param {ShelfSummary} shelf
 * @param {(shelf: ShelfSummary) => void} [onRelink]
 * @param {?(shelf: ShelfSummary) => void} [onRemove] null for who is not an admin
 */
export default function ShelfRow({ shelf, onRelink, onRemove = null }) {
    const { token } = antdTheme.useToken();
    const { paths } = useLibrary();
    const [hover, setHover] = React.useState(false);
    const notInShelves = shelf.id === null;
    const { missing, missing_count: missingBooks, new_volumes: newVolumes, skipped_volumes: skipped } = shelf;
    const menu = missing && onRemove ? [
        { key: 'relink', label: 'Relink', icon: <LinkOutlined/>, onClick: () => onRelink(shelf) },
        { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: () => onRemove(shelf) },
    ] : null;
    const percent = shelf.books_count ? Math.round(shelf.read_count / shelf.books_count * 100) : 0;

    const row = <Link
        to={paths.shelf(notInShelves ? 'none' : shelf.id)}
        onMouseEnter={() => setHover(true)}
        onMouseLeave={() => setHover(false)}
        style={{
            display: 'flex',
            gap: 12,
            alignItems: 'center',
            padding: 8,
            // The room of the menu
            paddingInlineEnd: menu ? 40 : 8,
            minWidth: 0,
            color: 'inherit',
            borderRadius: token.borderRadiusLG,
            border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            background: hover ? token.colorFillTertiary : token.colorBgContainer,
            transition: 'background 0.15s',
        }}
    >
        <div style={{
            position: 'relative',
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
            {missing && <MissingCover size={20}/>}
        </div>
        <Flex vertical style={{ minWidth: 0, flex: 1 }}>
            <Flex align="center" gap={8}>
                <Text strong ellipsis title={notInShelves ? undefined : shelf.path} style={{ minWidth: 0 }}>
                    {notInShelves ? 'Not in shelves' : shelf.name}
                </Text>
                {/* A click or a tap on the button or on its list does not follow the link of the row */}
                {newVolumes.length + skipped.length > 0 && <span onClick={event => event.preventDefault()} style={{ flex: 'none', display: 'flex' }}>
                    <ShelfNewVolumes shelf={shelf}/>
                </span>}
                {!missing && missingBooks > 0 && <MissingTag count={missingBooks} title="Books that are not on the disk any more"/>}
            </Flex>
            <Text type="secondary" ellipsis style={{ fontSize: 12 }}>
                {missing ? 'Not on the disk' : notInShelves ? `${countsLabel(shelf)} without a shelf` : countsLabel(shelf)}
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

    // Not in the link
    return menu ? <div style={{ position: 'relative', minWidth: 0 }}>
        {row}
        <Dropdown menu={{ items: menu }} trigger={['click']} placement="bottomRight" destroyOnHidden>
            <Button
                type="text"
                size="small"
                icon={<MoreOutlined/>}
                aria-label={`Actions on ${shelf.name}`}
                style={{ position: 'absolute', top: '50%', insetInlineEnd: 8, transform: 'translateY(-50%)' }}
            />
        </Dropdown>
    </div> : row;
}
