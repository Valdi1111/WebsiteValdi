import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBookDetail } from "@BooksBundle/components/library/detail/BookDetailContext";
import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import useBookActions from "@BooksBundle/components/library/item/useBookActions";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import {
    CheckOutlined,
    DeleteOutlined,
    DownloadOutlined,
    EditOutlined,
    ExportOutlined,
    FileExclamationOutlined,
    InfoCircleOutlined,
    MoreOutlined,
    ReadOutlined,
    RedoOutlined,
    UndoOutlined,
} from "@ant-design/icons";
import { Button, Checkbox, Dropdown, Flex, theme as antdTheme, Typography } from "antd";
import { Link, useNavigate } from "react-router";
import React from "react";
import "./BookCard.css";

/**
 * @typedef {Object} BookListItem a book as the library lists give it (serializer group book:list)
 * @property {number} id
 * @property {string} url
 * @property {string} created
 * @property {?number} shelf_id
 * @property {{title: ?string, creator: ?string, series: ?string, series_index: ?string, cover: boolean, cover_url: ?string}} book_metadata
 * @property {?{fraction: number, last_read: ?string}} book_progress the current user's progress
 * @property {boolean} [edit_dirty] open in the EPUB editor with changes not saved into the .epub yet
 */

/**
 * Volume number of a book in its series ("1.00" from the database shows as "1"), or null
 * @param {BookListItem} book
 * @returns {?string}
 */
export function volumeLabel(book) {
    const index = book.book_metadata?.series_index;
    return index != null && index !== '' ? `Vol. ${Number(index)}` : null;
}

/**
 * The cover, the title and the actions of one book (see BookCard)
 *
 * Memoized apart from the selection: the menus are what a card costs, and "Select all" changes every card of the page.
 */
const BookCardContent = React.memo(function BookCardContent({ book, subtitle, hideShelf, fileMissing, onRefresh }) {
    const { id, url, shelf_id } = book;
    const { cover, cover_url, title, creator } = book.book_metadata ?? {};
    const propFraction = book.book_progress?.fraction ?? 0;
    // Mark as read / unread change it here: nothing is published for them. Every time the list is loaded again (new
    // `book` objects) what the server says counts, even when it is the value of the previous list
    const [fraction, setFraction] = React.useState(propFraction);
    React.useEffect(() => setFraction(propFraction), [book, propFraction]);
    const [menuOpen, setMenuOpen] = React.useState(false);

    const { token } = antdTheme.useToken();
    const api = useBackendApi();
    const { paths } = useLibrary();
    const navigate = useNavigate();
    const isAdmin = useIsBooksAdmin();
    const { openBookDetail } = useBookDetail();
    const { confirmDelete, markRead, markUnread } = useBookActions();

    const secondary = subtitle === 'volume'
        ? volumeLabel(book) ?? creator
        : creator || book.book_metadata?.series;
    const read = fraction >= 1;

    const menu = React.useMemo(() => {
        const items = [
            { key: 'read', label: 'Read', icon: <ReadOutlined/>, onClick: () => navigate(paths.book(id)) },
            { key: 'details', label: 'Details', icon: <InfoCircleOutlined/>, onClick: () => openBookDetail(id) },
            read
                ? { key: 'unread', label: 'Mark as unread', icon: <UndoOutlined/>, onClick: () => markUnread(id, () => setFraction(0)) }
                : { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, onClick: () => markRead(id, () => setFraction(1)) },
        ];
        if (!hideShelf && shelf_id) {
            items.push({
                key: 'shelf',
                label: 'Go to shelf',
                icon: <ExportOutlined/>,
                onClick: () => navigate(paths.shelf(shelf_id)),
            });
        }
        items.push({
            key: 'download',
            label: <a href={api.books().epubUrl(id)} target="_blank" rel="noreferrer">Download</a>,
            icon: <DownloadOutlined/>,
        });
        if (isAdmin) {
            items.push(
                { type: 'divider' },
                { key: 'edit', label: 'Edit EPUB', icon: <EditOutlined/>, onClick: () => navigate(paths.bookEdit(id)) },
                { key: 'refresh', label: 'Refresh metadata', icon: <RedoOutlined/>, onClick: () => onRefresh(`“${title || url}”`, { books: [id] }) },
                { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: () => confirmDelete(id, title) },
            );
        }
        return { items };
    }, [id, url, title, read, hideShelf, shelf_id, isAdmin, api, paths, navigate, openBookDetail, markRead, markUnread, onRefresh, confirmDelete]);

    const badge = (icon, text, title, color) => <span
        title={title}
        style={{
            padding: '0 6px',
            borderRadius: token.borderRadiusSM,
            fontSize: 11,
            lineHeight: '18px',
            color: '#fff',
            background: color,
            boxShadow: '0 0 0 1px rgba(0, 0, 0, 0.35)',
        }}
    >
        {icon} {text}
    </span>;

    const menuButton = (className, extra = {}) => <Dropdown
        menu={menu}
        trigger={['click']}
        destroyOnHidden
        onOpenChange={setMenuOpen}
    >
        <Button
            className={className}
            type="text"
            size="small"
            icon={<MoreOutlined/>}
            aria-label="More actions"
            {...extra}
        />
    </Dropdown>;

    return <>
        <div className={`books-card-cover${menuOpen ? ' is-menu-open' : ''}`} style={{ background: token.colorFillQuaternary }}>
            <Link to={paths.book(id)} aria-label={`Read ${title ?? 'this book'}`}>
                <ItemCover coverUrl={cover ? cover_url : null} title={title} creator={creator}/>
            </Link>
            {read && <span
                title="Read"
                style={{
                    position: 'absolute',
                    top: 6,
                    right: 6,
                    width: 22,
                    height: 22,
                    borderRadius: '50%',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    fontSize: 12,
                    color: '#fff',
                    background: token.colorSuccess,
                    boxShadow: '0 0 0 2px rgba(0, 0, 0, 0.35)',
                }}
            >
                <CheckOutlined/>
            </span>}
            {(fileMissing || book.edit_dirty) && <Flex
                vertical
                align="flex-start"
                gap={4}
                className="books-card-badges"
            >
                {fileMissing && badge(
                    <FileExclamationOutlined/>,
                    "File missing",
                    "The .epub is no longer in the library: it was moved, renamed or deleted",
                    token.colorError,
                )}
                {book.edit_dirty && badge(
                    <EditOutlined/>,
                    "Unsaved changes",
                    "Open in the EPUB editor with changes not saved into the .epub",
                    token.colorWarning,
                )}
            </Flex>}
            {fraction > 0 && fraction < 1 && <div
                title={`${Math.round(fraction * 100)}% read`}
                style={{ position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, background: 'rgba(0, 0, 0, 0.55)' }}
            >
                <div style={{ width: `${Math.max(fraction * 100, 2)}%`, height: '100%', background: token.colorPrimary }}/>
            </div>}
            <div className="books-card-overlay">
                <span className="books-card-overlay-read" aria-hidden="true"><ReadOutlined/></span>
                <Button
                    className="books-card-overlay-button is-start"
                    type="text"
                    size="small"
                    icon={<InfoCircleOutlined/>}
                    aria-label="Details"
                    onClick={() => openBookDetail(id)}
                />
                {menuButton("books-card-overlay-button is-end")}
            </div>
        </div>
        <div className="books-card-meta">
            <div className="books-card-text">
                <Typography.Text className="books-card-title" title={title ?? undefined}>
                    {title || "Untitled"}
                </Typography.Text>
                <Typography.Text className="books-card-subtitle" type="secondary" title={secondary ?? undefined}>
                    {secondary || ' '}
                </Typography.Text>
            </div>
            {menuButton("books-card-menu-touch")}
        </div>
    </>;
});

/**
 * A book in a library grid, after Plex's posters: the cover (a click opens the reader) with the reading progress as
 * a bar at its bottom, or a check once read; the title (two lines at most) and one secondary line under it.
 *
 * - With a mouse, hovering the cover dims it and shows the "read" sign, the detail button (bottom left) and the
 *   menu (bottom right). On touch devices the menu button sits next to the title instead.
 * - The menu: Read, Details, Mark as read / unread, Go to shelf, Download, then Edit EPUB, Refresh metadata and Delete
 *   for the admins.
 * - A book open in the EPUB editor with changes not saved into its file yet shows "Unsaved changes" on its cover.
 * - After "Check files" found no file for the book, "File missing" on its cover.
 * - With `onSelect`, a checkbox at the top left of the cover: shown on hover, and on every card while the page is
 *   selecting. The whole card then selects the book (shift+click: up to this one) and its other buttons are hidden.
 *
 * Memoized: selecting a book renders its card only, not the hundreds around it.
 *
 * @param {BookListItem} book
 * @param {'author'|'volume'} [subtitle] what the line under the title shows: the authors (the default), or the volume
 *        number when the book has one (inside a shelf, where the authors are all the same)
 * @param {boolean} [hideShelf] hides "Go to shelf" (inside a shelf)
 * @param {boolean} [fileMissing] the last "Check files" did not find the file
 * @param {boolean} [selecting] the page is in selection mode (useSelection)
 * @param {boolean} [selected]
 * @param {(id: number, options: {range: boolean}) => void} [onSelect] must be stable
 * @param {(name: string, what: {books: number[]}) => void} onRefresh see useRefreshMetadata
 */
function BookCard({
    book, subtitle = 'author', hideShelf = false, fileMissing = false, selecting = false, selected = false, onSelect, onRefresh,
}) {
    const { token } = antdTheme.useToken();

    // While selecting, a click anywhere on the card is for the selection (the checkbox answers by itself)
    const selectInstead = event => {
        if (!event.target.closest('.books-card-select')) {
            event.preventDefault();
            event.stopPropagation();
            onSelect(book.id, { range: event.shiftKey });
        }
    };

    return <div
        className={['books-card', selecting && 'is-selecting', selected && 'is-selected'].filter(Boolean).join(' ')}
        style={{ '--books-card-selected': token.colorPrimary }}
        onClickCapture={selecting ? selectInstead : undefined}
    >
        {onSelect && <Checkbox
            className="books-card-select"
            checked={selected}
            onChange={event => onSelect(book.id, { range: event.nativeEvent.shiftKey })}
            aria-label={`Select ${book.book_metadata?.title ?? 'this book'}`}
        />}
        <BookCardContent book={book} subtitle={subtitle} hideShelf={hideShelf} fileMissing={fileMissing} onRefresh={onRefresh}/>
    </div>;
}

export default React.memo(BookCard);
