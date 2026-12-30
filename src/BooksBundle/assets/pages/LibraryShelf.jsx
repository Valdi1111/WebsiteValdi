import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBookAdd } from "@BooksBundle/components/library/BookAddContext";
import { MissingTag } from "@BooksBundle/components/library/item/Missing";
import useRefreshMetadata from "@BooksBundle/components/library/item/useRefreshMetadata";
import useRelinkBook from "@BooksBundle/components/library/item/useRelinkBook";
import SelectableBooksPage, { SelectBooksButton, SelectMissingButton } from "@BooksBundle/components/library/list/BookSelection";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import useFileCheck from "@BooksBundle/components/library/list/useFileCheck";
import BookGroupSections, { JumpButton } from "@BooksBundle/components/library/shelves/BookGroupSections";
import RelinkShelfDrawer from "@BooksBundle/components/library/shelves/RelinkShelfDrawer";
import ShelfAddDrawer from "@BooksBundle/components/library/shelves/ShelfAddDrawer";
import ShelfEditDrawer from "@BooksBundle/components/library/shelves/ShelfEditDrawer";
import ShelfNewVolumes, { ShelfNextVolume } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import useDeleteShelf from "@BooksBundle/components/library/shelves/useDeleteShelf";
import useBookUpdates, { useDebouncedCallback, useNewCovers, withoutThumbnail } from "@BooksBundle/components/live/useBookUpdates";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import useSelection from "@CoreBundle/components/selection/useSelection";
import {
    ArrowLeftOutlined,
    DeleteOutlined,
    EditOutlined,
    FileSearchOutlined,
    MoreOutlined,
    PlusOutlined,
    RedoOutlined,
} from "@ant-design/icons";
import { Alert, Button, Dropdown, Empty, Flex, Grid, Result, Select, Spin, Tooltip } from "antd";
import { useNavigate, useParams, useSearchParams } from "react-router";
import React from "react";

const natural = (a, b) => (a ?? '').localeCompare(b ?? '', undefined, { numeric: true, sensitivity: 'base' });

/**
 * Orders inside each folder of a shelf, applied here (a shelf is loaded whole). "Volume" follows the volume numbers of
 * the series when both books have one, else the file names in natural order ("LN 2" before "LN 10").
 */
const SORTS = {
    volume: {
        label: 'Volume',
        compare: (a, b) => {
            const ai = a.book_metadata?.series_index;
            const bi = b.book_metadata?.series_index;
            if (ai != null && bi != null && Number(ai) !== Number(bi)) {
                return Number(ai) - Number(bi);
            }
            return natural(a.url, b.url);
        },
    },
    title: { label: 'Title', compare: (a, b) => natural(a.book_metadata?.title, b.book_metadata?.title) },
    recent: {
        label: 'Recently read',
        compare: (a, b) => {
            const ar = (a.book_progress?.fraction > 0 && a.book_progress.last_read) || '';
            const br = (b.book_progress?.fraction > 0 && b.book_progress.last_read) || '';
            return ar === br ? natural(a.url, b.url) : (ar < br ? 1 : -1);
        },
    },
    added: { label: 'Recently added', compare: (a, b) => (a.created === b.created ? natural(a.url, b.url) : (a.created < b.created ? 1 : -1)) },
};

const groupLabel = group => group.name ?? 'Library root';

/**
 * A shelf (`/libraries/:libraryId/shelves/:shelfId`), or the books in no shelf (`…/shelves/none`).
 *
 * - The books are shown in one section per folder (BookGroupSections): the sub-folders of the shelf, or the
 *   first-level folders of the library for "Not in shelves", where each folder offers "Create shelf" to the admins.
 * - The order inside the folders (?sort=) is applied here; the cover size slider is shared with the other grids.
 * - Admins get "Add books" (the new files of the shelf's folder), "Check files" (useFileCheck), "Refresh metadata"
 *   (useRefreshMetadata), "Edit" and "Delete" in the header; on a phone they go to a menu, on a tablet all but the first.
 *   "Not in shelves" has only "Check files" and "Refresh metadata".
 * - A shelf whose folder is gone from the disk says so at the top, with "Relink" and "Delete" for the admins; a book that is
 *   gone has them in its menu.
 * - "Select" (every user) selects several books, also in different folders, for the actions of useBookBulkActions.
 * - The volumes of the series that came out after the last one of the shelf are next to the count (ShelfNewVolumes),
 *   and so is the first one to come (ShelfNextVolume), which on a phone or a tablet goes below the controls.
 * - The page follows the Mercure updates of its books: one of them reloads the shelf once the updates stop for half a
 *   second, and so do the covers it waits for, once they are made, and a connection to the hub that opens (updates may
 *   have been missed before it). While an action runs on the selected books they wait: the shelf reloads once at its end.
 */
export default function LibraryShelf() {
    const { shelfId } = useParams();
    const notInShelves = shelfId === 'none';
    const [data, setData] = React.useState(null);
    const sections = React.useRef(null);
    const [error, setError] = React.useState(null);
    const [notFound, setNotFound] = React.useState(false);
    const [editOpen, setEditOpen] = React.useState(false);
    const [relinkOpen, setRelinkOpen] = React.useState(false);
    // Folder of "Not in shelves" a shelf is being created for
    const [createFolder, setCreateFolder] = React.useState(null);
    const [searchParams, setSearchParams] = useSearchParams();
    const sort = SORTS[searchParams.get('sort')] ? searchParams.get('sort') : 'volume';

    const api = useBackendApi();
    const { libraryId, paths } = useLibrary();
    const navigate = useNavigate();
    const isMobile = useIsMobile();
    // A phone or a tablet: no room for the name next to every action
    const isNarrow = Grid.useBreakpoint().xl === false;
    const isAdmin = useIsBooksAdmin();
    const { openBookAdd } = useBookAdd();
    const refreshMetadata = useRefreshMetadata();
    const { run, running, dialog } = useBulkAction();

    // Each request gets a number: moving to another shelf ignores the answer for the previous one
    const sequence = React.useRef(0);
    const load = React.useCallback(() => {
        const request = ++sequence.current;
        const promise = notInShelves ? api.books().getNotInShelf() : api.shelves().getBooks(shelfId);
        return promise.then(res => {
            if (request === sequence.current) {
                setData(res.data);
                setError(null);
            }
        }, err => {
            if (request !== sequence.current) {
                return;
            }
            if (err.response?.status === 404) {
                setNotFound(true);
            } else {
                setError(err.response?.data?.detail ?? err.message ?? 'The request failed.');
            }
        });
    }, [api, shelfId, notInShelves]);

    React.useEffect(() => {
        setData(null);
        setError(null);
        setNotFound(false);
        load();
    }, [load]);

    const reload = useDebouncedCallback(load, 500);
    const { checking, checkFiles } = useFileCheck(reload);
    const { relinkBook, relinkDrawer } = useRelinkBook(reload);
    const deleteShelf = useDeleteShelf();
    const follow = () => data !== null && !running && reload();
    useBookUpdates(book => book.library_id === libraryId && book.shelf_id === (notInShelves ? null : Number(shelfId)), follow);

    const shelf = data?.shelf ?? null;

    const groups = React.useMemo(() => (data?.groups ?? []).map(group => ({
        ...group,
        books: [...group.books].sort(SORTS[sort].compare),
    })), [data, sort]);
    const books = React.useMemo(() => groups.flatMap(group => group.books), [groups]);
    useNewCovers(withoutThumbnail(books), follow);
    const selection = useSelection(books, { scope: shelfId, ready: data !== null });

    const missingCount = books.filter(book => book.missing).length;
    const confirmDelete = () => deleteShelf(shelf, missingCount, () => navigate(paths.shelves));

    const back = <Tooltip title="Shelves">
        <Button type="text" icon={<ArrowLeftOutlined/>} onClick={() => navigate(paths.shelves)} aria-label="Back to the shelves"/>
    </Tooltip>;

    if (notFound) {
        return <Flex style={{ width: '100%' }} justify="center" align="center">
            <title>Shelf not found</title>
            <Result
                status="404"
                title="Shelf not found"
                subTitle="It may have been deleted."
                extra={<Button type="primary" onClick={() => navigate(paths.shelves)}>Back to the shelves</Button>}
            />
        </Flex>;
    }

    const checkShelfFiles = () => checkFiles(books.map(book => book.id));
    const checkButton = <Tooltip title="Looks for the books whose file is no longer in the library">
        <Button icon={<FileSearchOutlined/>} loading={checking} onClick={checkShelfFiles} aria-label="Check files">
            {isMobile ? null : 'Check files'}
        </Button>
    </Tooltip>;

    const refreshShelf = () => refreshMetadata(notInShelves ? 'the books in no shelf' : `the shelf “${shelf.name}”`, { shelf: shelfId });
    const refreshButton = <Tooltip title="Refresh metadata">
        <Button icon={<RedoOutlined/>} disabled={books.length === 0} onClick={refreshShelf} aria-label="Refresh metadata"/>
    </Tooltip>;

    let actions = null;
    if (isAdmin && notInShelves && data) {
        actions = <>{checkButton}{refreshButton}</>;
    } else if (isAdmin && shelf) {
        actions = isNarrow
            ? <>
                {!isMobile && <Button icon={<PlusOutlined/>} onClick={() => openBookAdd(shelf.path)}>Add books</Button>}
                <Dropdown trigger={['click']} menu={{
                    items: [
                        ...(isMobile ? [{ key: 'add', label: 'Add books', icon: <PlusOutlined/>, onClick: () => openBookAdd(shelf.path) }] : []),
                        { key: 'check', label: 'Check files', icon: <FileSearchOutlined/>, disabled: checking, onClick: checkShelfFiles },
                        { key: 'refresh', label: 'Refresh metadata', icon: <RedoOutlined/>, disabled: books.length === 0, onClick: refreshShelf },
                        { key: 'edit', label: 'Edit shelf', icon: <EditOutlined/>, onClick: () => setEditOpen(true) },
                        { key: 'delete', label: 'Delete shelf', icon: <DeleteOutlined/>, danger: true, onClick: confirmDelete },
                    ],
                }}>
                    <Button icon={<MoreOutlined/>} aria-label="Shelf actions"/>
                </Dropdown>
            </>
            : <>
                <Button icon={<PlusOutlined/>} onClick={() => openBookAdd(shelf.path)}>Add books</Button>
                {checkButton}
                {refreshButton}
                <Button icon={<EditOutlined/>} onClick={() => setEditOpen(true)}>Edit</Button>
                <Button danger icon={<DeleteOutlined/>} onClick={confirmDelete}>Delete</Button>
            </>;
    }

    let content;
    if (error && !data) {
        content = <Alert type="error" showIcon title="The books could not be loaded" description={error}/>;
    } else if (!data) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (groups.length === 0) {
        content = notInShelves
            ? <Empty description="Every book is in a shelf"/>
            : <Empty description="No book in this shelf yet">
                {isAdmin && <Button type="primary" icon={<PlusOutlined/>} onClick={() => openBookAdd(shelf.path)}>Add books</Button>}
            </Empty>;
    } else {
        content = <BookGroupSections
            ref={sections}
            groups={groups}
            label={groupLabel}
            extra={notInShelves && isAdmin
                ? group => group.folder !== '/' && <Button size="small" icon={<PlusOutlined/>} onClick={() => setCreateFolder(group.folder)}>
                    {isMobile ? 'Shelf' : 'Create shelf'}
                </Button>
                : undefined}
            cardProps={{ onRefresh: refreshMetadata, onRelink: relinkBook, ...(notInShelves ? {} : { subtitle: 'volume', hideShelf: true }) }}
            selection={selection}
            // Each folder of "Not in shelves" is a shelf to create, even when it is the only one
            alwaysShowHeaders={notInShelves}
        />;
    }

    const title = notInShelves ? 'Not in shelves' : shelf?.name ?? 'Shelf';

    return <SelectableBooksPage
        selection={selection}
        books={books}
        run={run}
        reload={reload}
    >
        <title>{title}</title>
        {dialog}
        {shelf && <ShelfEditDrawer
            shelf={shelf}
            open={editOpen}
            onClose={() => setEditOpen(false)}
            // The name is also the one of the first section
            onSaved={load}
        />}
        {shelf && <RelinkShelfDrawer shelf={shelf} open={relinkOpen} onClose={() => setRelinkOpen(false)} onSaved={load}/>}
        {relinkDrawer}
        <ShelfAddDrawer
            open={createFolder !== null}
            initialPath={createFolder}
            onClose={() => setCreateFolder(null)}
            onAdded={load}
        />
        <BooksToolbar
            before={back}
            // On a phone or a tablet it takes the lines it needs, instead of being cut
            title={<span style={{ whiteSpace: isNarrow ? 'normal' : undefined }}>{title}</span>}
            count={data && <>
                <CountTag total={data.books_count} compact={isMobile} noun={data.books_count === 1 ? 'book' : 'books'}/>
                {!shelf?.missing && missingCount > 0 && <MissingTag count={missingCount} title="Books that are not on the disk any more"/>}
                {shelf && <ShelfNewVolumes shelf={shelf}/>}
                {shelf && !isNarrow && <ShelfNextVolume shelf={shelf}/>}
            </>}
            subtitle={notInShelves ? 'Books whose folder has no shelf' : shelf?.path}
            actions={data && <>
                <SelectBooksButton selection={selection} disabled={books.length === 0}/>
                {actions}
            </>}
        >
            <Select
                value={sort}
                onChange={value => setSearchParams(value === 'volume' ? {} : { sort: value }, { replace: true })}
                options={Object.entries(SORTS).map(([value, { label }]) => ({ value, label }))}
                style={{ width: 150 }}
                aria-label="Sort by"
            />
            {isMobile && groups.length > 1 && <JumpButton groups={groups} label={groupLabel} onJump={folder => sections.current?.jump(folder)}/>}
            <div style={{ marginLeft: 'auto' }}><CardSizeSlider/></div>
            {/* No room next to the name */}
            {shelf && isNarrow && <ShelfNextVolume shelf={shelf}/>}
        </BooksToolbar>
        {shelf?.missing && <Alert
            type="error"
            showIcon
            icon={<DeleteOutlined/>}
            style={{ marginBottom: 12 }}
            title="The folder of this shelf is not on the disk any more"
            action={isAdmin && <Flex gap={8} wrap>
                <Button size="small" onClick={() => setRelinkOpen(true)}>Relink</Button>
                <Button size="small" danger onClick={confirmDelete}>Delete</Button>
            </Flex>}
        />}
        <SelectMissingButton selection={selection} books={books}/>
        {content}
    </SelectableBooksPage>;
}
