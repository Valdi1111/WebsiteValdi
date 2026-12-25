import { compareNames } from "@BooksBundle/components/library/add/bookAddFiles";
import { BookOutlined } from "@ant-design/icons";
import { Alert, Empty, Flex, Tag, theme as antdTheme, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {Object} ShelfPreviewBook a registered book that will join the shelf
 * @property {number} id
 * @property {?string} title
 * @property {string} url path of the file in the library
 * @property {?string} cover_url
 * @property {?{id: number, name: string}} shelf the shelf it leaves for the new one
 */

/**
 * @typedef {Object} ShelfPreviewData the answer of GET …/shelves/preview
 * @property {string} path the folder
 * @property {string} name suggested name
 * @property {boolean} name_available whether no shelf has that name yet
 * @property {ShelfPreviewBook[]} books
 * @property {?number} unregistered_count .epub files of the folder not registered yet; null when it cannot be read
 */

/**
 * The thumbnail of a book, or a book icon without a cover (or when it fails to load)
 */
function SmallCover({ url }) {
    const { token } = antdTheme.useToken();
    const [failed, setFailed] = React.useState(false);

    return <div style={{
        flex: 'none',
        width: 36,
        aspectRatio: '2 / 3',
        borderRadius: 3,
        overflow: 'hidden',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        color: token.colorTextSecondary,
        background: token.colorFillSecondary,
    }}>
        {url && !failed
            ? <img
                src={url}
                alt=""
                loading="lazy"
                onError={() => setFailed(true)}
                style={{ width: '100%', height: '100%', objectFit: 'cover' }}
            />
            : <BookOutlined/>}
    </div>;
}

/**
 * One book: its cover, title and file below the folder of the shelf, and the shelf it leaves
 *
 * @param {ShelfPreviewBook} book
 * @param {string} folder
 */
function PreviewBook({ book, folder }) {
    const { token } = antdTheme.useToken();

    return <li style={{
        display: 'flex',
        gap: 12,
        alignItems: 'center',
        padding: '6px 0',
        borderTop: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
        // The browser lays out and paints only the rows near the screen: a folder may hold hundreds of books
        contentVisibility: 'auto',
        containIntrinsicSize: 'auto 67px',
    }}>
        <SmallCover url={book.cover_url}/>
        <Flex vertical align="start" style={{ minWidth: 0, flex: 1 }}>
            <Text style={{ overflowWrap: 'anywhere' }}>{book.title || 'Untitled'}</Text>
            <Text type="secondary" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{book.url.slice(folder.length + 1)}</Text>
            {book.shelf && <Tag color="warning" style={{ marginInlineEnd: 0, whiteSpace: 'normal' }}>Leaves "{book.shelf.name}"</Tag>}
        </Flex>
    </li>;
}

/**
 * What a new shelf on a folder will hold: the registered books of the folder in natural order of their files, with a
 * warning when some of them leave another shelf, and a note about the files that are not registered yet.
 *
 * @param {ShelfPreviewData} preview
 */
export default function ShelfPreview({ preview }) {
    const { path, books, unregistered_count: unregistered } = preview;

    const sorted = React.useMemo(() => [...books].sort((a, b) => compareNames(a.url, b.url)), [books]);
    const moving = React.useMemo(() => books.filter(book => book.shelf), [books]);
    const leftShelves = React.useMemo(
        () => new Intl.ListFormat('en').format([...new Set(moving.map(book => `"${book.shelf.name}"`))]),
        [moving]
    );

    return <Flex vertical gap={12}>
        {moving.length > 0 && <Alert
            type="warning"
            showIcon
            title={moving.length === 1 ? '1 book will leave its shelf' : `${moving.length} books will leave their shelf`}
            description={`A book is in one shelf only: this one takes ${moving.length === 1 ? 'it' : 'them'} from ${leftShelves}.`}
        />}
        {unregistered > 0 && <Alert
            type="info"
            showIcon
            title={unregistered === 1 ? '1 EPUB file is not registered yet' : `${unregistered} EPUB files are not registered yet`}
            description={`${unregistered === 1 ? 'It is' : 'They are'} in this folder but will not join the shelf now. Use "Add books" once the shelf exists: the books added from this folder join it.`}
        />}
        {unregistered === null && <Alert
            type="warning"
            showIcon
            title="The server cannot read this folder"
            description="The files that are not registered yet could not be counted."
        />}
        {sorted.length === 0
            ? <Empty
                image={Empty.PRESENTED_IMAGE_SIMPLE}
                description="No registered book in this folder. It can still become a shelf: the books added to it later will join it."
            />
            : <div>
                <Text strong>Books that will join the shelf</Text>
                <ul style={{ listStyle: 'none', margin: '8px 0 0', padding: 0 }}>
                    {sorted.map(book => <PreviewBook key={book.id} book={book} folder={path}/>)}
                </ul>
            </div>}
    </Flex>;
}
