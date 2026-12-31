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
import MatchDrawer from "@BooksBundle/components/library/series/MatchDrawer";
import BookGroupSections, { JumpButton } from "@BooksBundle/components/library/shelves/BookGroupSections";
import RelinkShelfDrawer from "@BooksBundle/components/library/shelves/RelinkShelfDrawer";
import ShelfAddDrawer from "@BooksBundle/components/library/shelves/ShelfAddDrawer";
import ShelfEditDrawer from "@BooksBundle/components/library/shelves/ShelfEditDrawer";
import ShelfHeader from "@BooksBundle/components/library/shelves/ShelfHeader";
import ShelfNewVolumes, { ShelfNextVolume } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { OtherSeries, SectionMenu } from "@BooksBundle/components/library/shelves/ShelfSection";
import useDeleteShelf from "@BooksBundle/components/library/shelves/useDeleteShelf";
import useBookUpdates, { useDebouncedCallback, useNewCovers, withoutThumbnail } from "@BooksBundle/components/live/useBookUpdates";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { compareVolumes, natural, searchOfSection } from "@BooksBundle/utils/shelf";
import { useRefreshActivities } from "@CoreBundle/components/activity/ActivityProvider";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import useSelection from "@CoreBundle/components/selection/useSelection";
import {
    ArrowLeftOutlined,
    DeleteOutlined,
    EditOutlined,
    FileSearchOutlined,
    LinkOutlined,
    MoreOutlined,
    PlusOutlined,
    RedoOutlined,
} from "@ant-design/icons";
import { Alert, Button, Dropdown, Empty, Flex, Grid, Result, Select, Spin, Tooltip } from "antd";
import { useNavigate, useParams, useSearchParams } from "react-router";
import React from "react";

/** Orders inside each folder of a shelf, applied here (a shelf is loaded whole) */
const SORTS = {
    volume: { label: 'Volume', compare: compareVolumes },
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

/** On a phone or a tablet the name of a shelf takes two lines at most, instead of being cut at the first one */
const TWO_LINES = { display: '-webkit-box', WebkitBoxOrient: 'vertical', WebkitLineClamp: 2, overflow: 'hidden', whiteSpace: 'normal' };

/**
 * A shelf (`/libraries/:libraryId/shelves/:shelfId`), or the books in no shelf (`…/shelves/none`): another one starts
 * afresh, without the drawers and the selection of the one before.
 */
export default function LibraryShelf() {
    const { shelfId } = useParams();
    return <ShelfContent key={shelfId} shelfId={shelfId}/>;
}

/**
 * The content of the page.
 *
 * - At the top of a shelf is its series (ShelfHeader), as on the page of a series of the manga: the cover, where to go on
 *   reading, and what MangaBaka knows of it. "Not in shelves" has none.
 * - The books are shown in one section per folder (BookGroupSections): the sub-folders of the shelf, or the
 *   first-level folders of the library for "Not in shelves", where each folder offers "Create shelf" to the admins.
 * - A sub-folder is a small shelf, with a series and a description of its own: its header has a menu with "Edit" and
 *   "Match" for the admins. At the end of the page are the series of the saga that are not in the shelf (OtherSeries).
 * - The order inside the folders (?sort=) is applied here; the cover size slider is shared with the other grids.
 * - Admins get "Add books" (the new files of the shelf's folder) and "Edit" in the header, and a menu with "Match" (the
 *   series on MangaBaka), "Check files" (useFileCheck), "Refresh metadata" (useRefreshMetadata) and "Delete"; on a phone
 *   the first two are in the menu, on a tablet the second one. "Not in shelves" has only "Check files" and "Refresh
 *   metadata".
 * - A shelf whose folder is gone from the disk says so at the top, with "Relink" and "Delete" for the admins; a book that is
 *   gone has them in its menu.
 * - "Select" (every user) selects several books, also in different folders, for the actions of useBookBulkActions.
 * - The volumes of the series that came out after the last one of the shelf, and the ones skipped before it, are next to the
 *   count (ShelfNewVolumes), and so is the date of the next one to come (ShelfNextVolume). On a phone or a tablet they are
 *   below the name.
 * - The page follows the Mercure updates of its books: one of them reloads the shelf once the updates stop for half a
 *   second, and so do the covers it waits for, once they are made, and a connection to the hub that opens (updates may
 *   have been missed before it). While an action runs on the selected books they wait: the shelf reloads once at its end.
 */
function ShelfContent({ shelfId }) {
    const notInShelves = shelfId === 'none';
    const [data, setData] = React.useState(null);
    const sections = React.useRef(null);
    const [error, setError] = React.useState(null);
    const [notFound, setNotFound] = React.useState(false);
    // The open drawer: 'edit', 'match' or 'relink' of the shelf, 'edit-section' or 'match-section' of `section`
    const [drawer, setDrawer] = React.useState(null);
    // The group whose drawer was opened last
    const [section, setSection] = React.useState(null);
    // Only that one: what it saved can be answered after another one was opened
    const closeDrawer = name => () => setDrawer(open => (open === name ? null : open));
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
    const refreshActivities = useRefreshActivities();
    const { run, running, dialog } = useBulkAction();

    // Only the answer to the last request is used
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
        load();
    }, [load]);

    const reload = useDebouncedCallback(load, 500);
    const { checking, checkFiles } = useFileCheck(reload);
    const { relinkBook, relinkDrawer } = useRelinkBook(reload);
    const deleteShelf = useDeleteShelf();
    const follow = () => data !== null && !running && reload();
    useBookUpdates(book => book.library_id === libraryId && book.shelf_id === (notInShelves ? null : Number(shelfId)), follow);

    const shelf = data?.shelf ?? null;
    const onShelfSaved = saved => {
        setData(current => ({ ...current, shelf: saved }));
        // The first section has the name of the shelf too
        load();
    };
    const onSectionSaved = saved => {
        setData(current => ({ ...current, groups: current.groups.map(group => (group.folder === saved.folder ? { ...group, ...saved } : group)) }));
        // The counts at the top and the series at the end depend on the ones of the sections
        load();
    };

    const groups = React.useMemo(() => (data?.groups ?? []).map(group => ({
        ...group,
        books: [...group.books].sort(SORTS[sort].compare),
    })), [data, sort]);
    const books = React.useMemo(() => groups.flatMap(group => group.books), [groups]);
    const withoutCover = withoutThumbnail(books);
    if (shelf?.cover_url === null && shelf.cover_book_id !== null) {
        withoutCover.push(shelf.cover_book_id);
    }
    useNewCovers(withoutCover, follow);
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
    const refreshShelf = () => refreshMetadata(notInShelves ? 'the books in no shelf' : `the shelf “${shelf.name}”`, { shelf: shelfId });

    const openSection = (name, group) => {
        setSection(group);
        setDrawer(name);
    };
    const sectionMenu = group => isAdmin && group.part && <SectionMenu
        name={group.name}
        onEdit={() => openSection('edit-section', group)}
        onMatch={() => openSection('match-section', group)}
    />;

    let actions = null;
    if (isAdmin && notInShelves && data) {
        actions = <>
            <Tooltip title="Looks for the books whose file is no longer in the library">
                <Button icon={<FileSearchOutlined/>} loading={checking} onClick={checkShelfFiles} aria-label="Check files">
                    {isMobile ? null : 'Check files'}
                </Button>
            </Tooltip>
            <Tooltip title="Refresh metadata">
                <Button icon={<RedoOutlined/>} disabled={books.length === 0} onClick={refreshShelf} aria-label="Refresh metadata"/>
            </Tooltip>
        </>;
    } else if (isAdmin && shelf) {
        const add = { icon: <PlusOutlined/>, onClick: () => openBookAdd(shelf.path) };
        const edit = { icon: <EditOutlined/>, onClick: () => setDrawer('edit') };
        const menu = [
            isMobile && { key: 'add', label: 'Add books', ...add },
            isNarrow && { key: 'edit', label: 'Edit', ...edit },
            { key: 'match', label: 'Match', icon: <LinkOutlined/>, onClick: () => setDrawer('match') },
            { key: 'check', label: 'Check files', icon: <FileSearchOutlined/>, disabled: checking, onClick: checkShelfFiles },
            { key: 'refresh', label: 'Refresh metadata', icon: <RedoOutlined/>, disabled: books.length === 0 || shelf.missing, onClick: refreshShelf },
            { type: 'divider' },
            { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: confirmDelete },
        ].filter(Boolean);
        actions = <>
            {!isMobile && <Button {...add}>Add books</Button>}
            {!isNarrow && <Button {...edit}>Edit</Button>}
            <Dropdown menu={{ items: menu }} trigger={['click']} placement="bottomRight">
                <Button icon={<MoreOutlined/>} aria-label="More actions"/>
            </Dropdown>
        </>;
    }

    const controls = <>
        <Select
            value={sort}
            onChange={value => setSearchParams(value === 'volume' ? {} : { sort: value }, { replace: true })}
            options={Object.entries(SORTS).map(([value, { label }]) => ({ value, label }))}
            style={{ width: 150 }}
            aria-label="Sort by"
        />
        {isMobile && groups.length > 1 && <JumpButton groups={groups} label={groupLabel} onJump={folder => sections.current?.jump(folder)}/>}
        <div style={{ marginLeft: 'auto' }}><CardSizeSlider/></div>
    </>;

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
            shelf={shelf}
            extra={notInShelves && isAdmin
                ? group => group.folder !== '/' && <Button size="small" icon={<PlusOutlined/>} onClick={() => setCreateFolder(group.folder)}>
                    {isMobile ? 'Shelf' : 'Create shelf'}
                </Button>
                : sectionMenu}
            cardProps={{ onRefresh: refreshMetadata, onRelink: relinkBook, ...(notInShelves ? {} : { shelfName: shelf.name, onMarked: load }) }}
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
        {shelf && isAdmin && <>
            <ShelfEditDrawer shelf={shelf} open={drawer === 'edit'} onClose={closeDrawer('edit')} onSaved={onShelfSaved}/>
            <MatchDrawer
                title={shelf.name}
                currentId={shelf.match?.mangabaka_id}
                search={api.shelves().searchSeries}
                match={id => api.shelves().match(shelf.id, id)}
                open={drawer === 'match'}
                onClose={closeDrawer('match')}
                onSaved={saved => {
                    onShelfSaved(saved);
                    // The worker looks for the sub-folders in the new saga
                    refreshActivities();
                }}
            />
            {section && <>
                <ShelfEditDrawer shelf={shelf} section={section} open={drawer === 'edit-section'} onClose={closeDrawer('edit-section')} onSaved={onSectionSaved}/>
                <MatchDrawer
                    title={searchOfSection(section, shelf)}
                    currentId={section.part.match?.mangabaka_id}
                    search={api.shelves().searchSeries}
                    match={id => api.shelves().matchPart(shelf.id, section.name, id)}
                    open={drawer === 'match-section'}
                    onClose={closeDrawer('match-section')}
                    onSaved={onSectionSaved}
                />
            </>}
            <RelinkShelfDrawer shelf={shelf} open={drawer === 'relink'} onClose={closeDrawer('relink')} onSaved={load}/>
        </>}
        {relinkDrawer}
        <ShelfAddDrawer
            open={createFolder !== null}
            initialPath={createFolder}
            onClose={() => setCreateFolder(null)}
            onAdded={load}
        />
        <BooksToolbar
            before={back}
            title={<span title={title} style={isNarrow ? TWO_LINES : undefined}>{title}</span>}
            count={data && <CountTag total={data.books_count} compact={isMobile} noun={data.books_count === 1 ? 'book' : 'books'}/>}
            tags={data && <>
                {!shelf?.missing && missingCount > 0 && <MissingTag count={missingCount} title="Books that are not on the disk any more"/>}
                {shelf && <ShelfNewVolumes shelf={shelf}/>}
                {shelf && <ShelfNextVolume shelf={shelf}/>}
            </>}
            subtitle={notInShelves ? 'Books whose folder has no shelf' : shelf?.path}
            actions={data && <>
                <SelectBooksButton selection={selection} disabled={books.length === 0}/>
                {actions}
            </>}
        >
            {notInShelves && controls}
        </BooksToolbar>
        {shelf?.missing && <Alert
            type="error"
            showIcon
            icon={<DeleteOutlined/>}
            style={{ marginBottom: 12 }}
            title="The folder of this shelf is not on the disk any more"
            action={isAdmin && <Flex gap={8} wrap>
                <Button size="small" onClick={() => setDrawer('relink')}>Relink</Button>
                <Button size="small" danger onClick={confirmDelete}>Delete</Button>
            </Flex>}
        />}
        {shelf && <>
            <ShelfHeader shelf={shelf} groups={groups} total={data.books_count} onMatch={isAdmin ? () => setDrawer('match') : null}/>
            <Flex align="center" gap={8} wrap style={{ marginBottom: isMobile ? 8 : 16 }}>{controls}</Flex>
        </>}
        <SelectMissingButton selection={selection} books={books}/>
        {content}
        {shelf && <OtherSeries series={shelf.other_series}/>}
    </SelectableBooksPage>;
}
