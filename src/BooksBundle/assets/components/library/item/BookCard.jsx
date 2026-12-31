import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBookDetail } from "@BooksBundle/components/library/detail/BookDetailContext";
import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { MissingCover } from "@BooksBundle/components/library/item/Missing";
import useBookActions from "@BooksBundle/components/library/item/useBookActions";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { titleInShelf } from "@BooksBundle/utils/shelf";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import {
    CheckOutlined,
    DeleteOutlined,
    DownloadOutlined,
    EditOutlined,
    ExportOutlined,
    InfoCircleOutlined,
    LinkOutlined,
    MoreOutlined,
    ReadOutlined,
    RedoOutlined,
    UndoOutlined,
} from "@ant-design/icons";
import { Button, Checkbox, Dropdown, theme as antdTheme, Typography } from "antd";
import { Link, useNavigate } from "react-router";
import React from "react";
import "./BookCard.css";

/**
 * @typedef {Object} BookListItem a book as the library lists give it (serializer group book:list)
 * @property {number} id
 * @property {string} url
 * @property {boolean} missing its file is gone from the disk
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
const BookCardContent = React.memo(function BookCardContent({ book, shelfName, seriesName, onMarked, onRefresh, onRelink }) {
    const { id, url, missing, shelf_id } = book;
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

    const inShelf = shelfName !== null;
    const shownTitle = title && inShelf ? titleInShelf(title, shelfName, seriesName) : title;
    // A title without the name of the shelf is not cut, so its number can be read
    const own = inShelf
        ? (shownTitle !== title && /\d/.test(shownTitle) ? null : volumeLabel(book)) ?? creator
        : creator || book.book_metadata?.series;
    const secondary = missing ? 'Not on the disk' : own;
    const read = fraction >= 1;

    const menu = React.useMemo(() => {
        const details = { key: 'details', label: 'Details', icon: <InfoCircleOutlined/>, onClick: () => openBookDetail(id) };
        const remove = { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: () => confirmDelete(id, title) };
        if (missing) {
            return {
                items: isAdmin ? [
                    details,
                    { key: 'relink', label: 'Relink', icon: <LinkOutlined/>, onClick: () => onRelink(book) },
                    remove,
                ] : [details],
            };
        }
        const mark = value => () => {
            setFraction(value);
            onMarked?.();
        };
        const items = [
            { key: 'read', label: 'Read', icon: <ReadOutlined/>, onClick: () => navigate(paths.book(id)) },
            details,
            read
                ? { key: 'unread', label: 'Mark as unread', icon: <UndoOutlined/>, onClick: () => markUnread(id, mark(0)) }
                : { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, onClick: () => markRead(id, mark(1)) },
        ];
        if (!inShelf && shelf_id) {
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
                remove,
            );
        }
        return { items };
    }, [book, id, url, title, missing, read, inShelf, shelf_id, isAdmin, api, paths, navigate, openBookDetail, markRead, markUnread, onMarked, onRefresh, onRelink, confirmDelete]);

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
                {missing && <MissingCover/>}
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
            {book.edit_dirty && <span
                className="books-card-badges"
                title="Open in the EPUB editor with changes not saved into the .epub"
                style={{
                    padding: '0 6px',
                    borderRadius: token.borderRadiusSM,
                    fontSize: 11,
                    lineHeight: '18px',
                    color: '#fff',
                    background: token.colorWarning,
                    boxShadow: '0 0 0 1px rgba(0, 0, 0, 0.35)',
                }}
            >
                <EditOutlined/> Unsaved changes
            </span>}
            {fraction > 0 && fraction < 1 && <div
                title={`${Math.round(fraction * 100)}% read`}
                style={{ position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, background: 'rgba(0, 0, 0, 0.55)' }}
            >
                <div style={{ width: `${Math.max(fraction * 100, 2)}%`, height: '100%', background: token.colorPrimary }}/>
            </div>}
            <div className="books-card-overlay">
                {!missing && <span className="books-card-overlay-read" aria-hidden="true"><ReadOutlined/></span>}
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
                    {shownTitle || "Untitled"}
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
 * - One whose file is gone from the disk (the last "Check files") has a bin over a red tint, and in its menu only Details
 *   and, for the admins, Relink and Delete. Its cover still opens the reader, which reads the file if it is back.
 * - With `onSelect`, a checkbox at the top left of the cover: shown on hover, and on every card while the page is
 *   selecting. The whole card then selects the book (shift+click: up to this one) and its other buttons are hidden.
 *
 * Memoized: selecting a book renders its card only, not the hundreds around it.
 *
 * @param {BookListItem} book
 * @param {?string} [shelfName] on the page of a shelf: the title is without it, the line under the title is the volume
 *        number when the title does not say it (the authors are all the same), and there is no "Go to shelf"
 * @param {?string} [seriesName] the series of its sub-folder of the shelf: the title is without it too
 * @param {boolean} [selecting] the page is in selection mode (useSelection)
 * @param {boolean} [selected]
 * @param {(id: number, options: {range: boolean}) => void} [onSelect] must be stable
 * @param {() => void} [onMarked] after "Mark as read" or "Mark as unread"; must be stable
 * @param {(name: string, what: {books: number[]}) => void} onRefresh see useRefreshMetadata
 * @param {(book: BookListItem) => void} onRelink must be stable, see useRelinkBook
 */
function BookCard({
    book, shelfName = null, seriesName = null, selecting = false, selected = false, onSelect, onMarked, onRefresh, onRelink,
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
        <BookCardContent book={book} shelfName={shelfName} seriesName={seriesName} onMarked={onMarked} onRefresh={onRefresh} onRelink={onRelink}/>
    </div>;
}

export default React.memo(BookCard);
