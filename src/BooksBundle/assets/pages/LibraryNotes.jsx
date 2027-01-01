import Hint from "@CoreBundle/components/Hint";
import PageBody from "@CoreBundle/components/layout/PageBody";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { InfiniteList } from "@BooksBundle/components/library/list/BookGrid";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { ListControls } from "@BooksBundle/components/library/list/ListFilters";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import useNoteList from "@BooksBundle/components/library/notes/useNoteList";
import { HIGHLIGHT_COLORS } from "@BooksBundle/utils/bookOverlayer";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { BookOutlined, DownloadOutlined } from "@ant-design/icons";
import { Alert, Avatar, Button, Empty, Flex, Select, Spin, theme as antdTheme, Typography } from "antd";
import { Link, useSearchParams } from "react-router";
import React from "react";

const { Paragraph, Text } = Typography;

const COLOR_OPTIONS = HIGHLIGHT_COLORS.map(({ value, label }) => ({
    value,
    label: <Flex align="center" gap={8}>
        <span style={{ width: 12, height: 12, borderRadius: '50%', background: value }}/>
        {label}
    </Flex>,
}));

/**
 * A highlight with its comment, as a link that opens the reader at it
 */
function NoteCard({ note, to, whole }) {
    const { token } = antdTheme.useToken();

    return <Link
        to={to}
        style={{
            display: 'flex',
            flexDirection: 'column',
            gap: 6,
            minWidth: 0,
            padding: 12,
            color: 'inherit',
            background: token.colorBgContainer,
            border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            borderLeft: `4px solid ${note.color}`,
            borderRadius: token.borderRadiusLG,
        }}
    >
        {note.text && <Paragraph italic ellipsis={whole ? false : { rows: 6 }} style={{ margin: 0 }}>"{note.text.trim()}"</Paragraph>}
        {note.note && <Text style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{note.note}</Text>}
        <Flex justify="space-between" gap={8} style={{ marginTop: 'auto' }}>
            <Text type="secondary" ellipsis style={{ fontSize: 12 }}>{note.chapter}</Text>
            <Text type="secondary" style={{ flex: 'none', fontSize: 12 }}>{new Date(note.created).toLocaleString()}</Text>
        </Flex>
    </Link>;
}

/**
 * Every highlight and note of the user in the library (`/libraries/:libraryId/notes`), by book: the book with the newest
 * note first, its notes in reading order. A click opens the reader at the note.
 *
 * The search (in the highlighted text and in the comment) and the colour are applied by the server and kept in the URL
 * (?q=&color=). "Export" downloads every note that matches them as a Markdown file, also the ones not loaded yet.
 */
export default function LibraryNotes() {
    const [searchParams, setSearchParams] = useSearchParams();
    const q = searchParams.get('q') ?? '';
    const color = HIGHLIGHT_COLORS.find(({ value }) => value === searchParams.get('color'))?.value ?? '';
    const filtered = Boolean(q || color);
    const { groups, notesCount, totalCount, offset, loading, loadingMore, hasMore, stalled, loadMore, error } = useNoteList(q, color);

    const api = useBackendApi();
    const { paths } = useLibrary();
    const isMobile = useIsMobile();

    const setParam = React.useCallback((name, value) => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        value ? next.set(name, value) : next.delete(name);
        return next;
    }, { replace: true }), [setSearchParams]);
    const onSearch = React.useCallback(value => setParam('q', value), [setParam]);

    let content;
    if (error && groups.length === 0) {
        content = <Alert type="error" showIcon title="The notes could not be loaded" description={error}/>;
    } else if (loading && groups.length === 0) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (groups.length === 0) {
        content = filtered && totalCount > 0
            ? <Empty description="No note matches the search and the color">
                <Button onClick={() => setSearchParams({}, { replace: true })}>Clear search and color</Button>
            </Empty>
            : <Empty description="No notes yet: select text in a book to add one"/>;
    } else {
        content = <Spin spinning={loading} delay={300}>
            <InfiniteList itemCount={offset} hasMore={hasMore} loadingMore={loadingMore} stalled={stalled} loadMore={loadMore}>
                <Flex vertical gap={isMobile ? 16 : 24}>
                    {groups.map(({ book, notes }) => <section key={book.id}>
                        <Link to={paths.book(book.id)} style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 8, color: 'inherit' }}>
                            <Avatar shape="square" src={book.cover_url} icon={<BookOutlined/>} style={{ flex: 'none', width: 36, height: 54 }}/>
                            <div style={{ minWidth: 0 }}>
                                <Text strong style={{ fontSize: 16 }}>{book.title}</Text>
                                {book.creator && <Text type="secondary" ellipsis style={{ display: 'block', fontSize: 12 }}>{book.creator}</Text>}
                            </div>
                        </Link>
                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(min(380px, 100%), 1fr))', gap: 8 }}>
                            {notes.map(note => <NoteCard key={note.id} note={note} to={paths.bookNote(book.id, note.id)} whole={q !== ''}/>)}
                        </div>
                    </section>)}
                </Flex>
            </InfiniteList>
            {error && <Alert type="warning" showIcon title="The next notes could not be loaded" description={error}/>}
        </Spin>;
    }

    return <PageBody padding="16px 24px">
        <title>Notes</title>
        <BooksToolbar
            title="Notes"
            count={totalCount > 0 && <CountTag
                total={totalCount}
                filtered={filtered ? notesCount : null}
                compact={isMobile}
                noun={totalCount === 1 ? 'note' : 'notes'}
            />}
            actions={<Hint title="The notes shown, as a Markdown file">
                <Button
                    icon={<DownloadOutlined/>}
                    href={api.notes().exportUrl({ q: q || undefined, color: color || undefined })}
                    disabled={notesCount === 0}
                    aria-label="Export"
                >
                    {isMobile ? null : 'Export'}
                </Button>
            </Hint>}
        >
            <SearchBox value={q} onSearch={onSearch} placeholder="Search text and notes"/>
            <ListControls
                main={<Select
                    allowClear
                    placeholder="Any color"
                    value={color || undefined}
                    onChange={value => setParam('color', value ?? '')}
                    options={COLOR_OPTIONS}
                    style={{ width: isMobile ? '100%' : 130 }}
                    aria-label="Color"
                />}
                mainLabel="Color"
                // The one of the desktop shows its color
                count={isMobile && color ? 1 : 0}
            />
        </BooksToolbar>
        {content}
    </PageBody>;
}
