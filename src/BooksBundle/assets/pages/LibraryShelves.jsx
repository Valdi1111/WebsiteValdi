import PageBody from "@CoreBundle/components/layout/PageBody";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { ActiveFilters, ListControls } from "@BooksBundle/components/library/list/ListFilters";
import MetadataFilters from "@BooksBundle/components/library/list/MetadataFilters";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import RelinkShelfDrawer from "@BooksBundle/components/library/shelves/RelinkShelfDrawer";
import ShelfAddDrawer from "@BooksBundle/components/library/shelves/ShelfAddDrawer";
import ShelfRow from "@BooksBundle/components/library/shelves/ShelfRow";
import UpcomingVolumesDrawer from "@BooksBundle/components/library/shelves/UpcomingVolumesDrawer";
import useDeleteShelf from "@BooksBundle/components/library/shelves/useDeleteShelf";
import useStartOperation from "@BooksBundle/components/library/useStartOperation";
import useBookUpdates, { useDebouncedCallback, useNewCovers } from "@BooksBundle/components/live/useBookUpdates";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { isActive } from "@CoreBundle/components/activity/activities";
import { useActivity, useActivityChange } from "@CoreBundle/components/activity/ActivityProvider";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import {
    filterFields, filterTags, matchesFilters, readFilters, SHELF_FILTERS, valuesOf,
} from "@CoreBundle/components/metadata/metadataFilters";
import { CalendarOutlined, PlusOutlined, SyncOutlined } from "@ant-design/icons";
import { Alert, Button, Empty, Flex, Select, Spin, Tooltip } from "antd";
import { useNavigate, useSearchParams } from "react-router";
import React from "react";

/** Orders of the index, applied here: every shelf is loaded */
const SORTS = [
    { value: 'name', label: 'Name' },
    { value: 'read', label: 'Recently read' },
    { value: 'added', label: 'Recently added' },
    { value: 'size', label: 'Most books' },
];

/**
 * Compares two dates given as strings, the most recent first and the missing ones last
 */
function byDateDesc(a, b) {
    if (a === b) {
        return 0;
    }
    if (!a) {
        return 1;
    }
    if (!b) {
        return -1;
    }
    return a < b ? 1 : -1;
}

const COMPARATORS = {
    name: (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }),
    read: (a, b) => byDateDesc(a.last_read, b.last_read) || COMPARATORS.name(a, b),
    added: (a, b) => byDateDesc(a.last_added, b.last_added) || COMPARATORS.name(a, b),
    size: (a, b) => b.books_count - a.books_count || COMPARATORS.name(a, b),
};

/**
 * The shelves index: one row per shelf with its cover, counts and the user's progress, in as many columns as fit (one
 * on a phone). "Not in shelves" comes first, while some books have no shelf and nothing is searched or filtered. The
 * search (name or folder), the filters (metadataFilters.js) and the order are applied here and kept in the URL
 * (?q=&sort=&genre=&author=&series_status=&content_rating=&licensed=). "Upcoming" lists the volumes to come of every
 * shelf. Admins add shelves from the toolbar, and look for new volumes of the series ("Check new volumes"): it runs in
 * the background, the panel in the header follows it, and the index is loaded again at its end.
 *
 * The counts follow the library: the page listens to the updates of its books and reloads the index once they stop for
 * half a second. So do the covers it waits for, once they are made, and a connection to the hub that opens (updates may
 * have been missed before it).
 */
export default function LibraryShelves() {
    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [addOpen, setAddOpen] = React.useState(false);
    const [upcomingOpen, setUpcomingOpen] = React.useState(false);
    const [relinkOpen, setRelinkOpen] = React.useState(false);
    // The missing shelf the drawer is about: it stays there while the drawer closes
    const [relinked, setRelinked] = React.useState(null);
    const [searchParams, setSearchParams] = useSearchParams();
    const q = searchParams.get('q') ?? '';
    const sort = COMPARATORS[searchParams.get('sort')] ? searchParams.get('sort') : 'name';
    const metadata = readFilters(SHELF_FILTERS, searchParams);

    const api = useBackendApi();
    const { libraryId, paths } = useLibrary();
    const navigate = useNavigate();
    const isMobile = useIsMobile();
    const isAdmin = useIsBooksAdmin();

    const checkKey = `books.releases.${libraryId}`;
    const checking = isActive(useActivity(checkKey));
    const start = useStartOperation();
    const load = React.useCallback(() => api
        .shelves()
        .get()
        .then(res => {
            setData(res.data);
            setError(null);
        }, err => setError(err.response?.data?.detail ?? err.message ?? 'The request failed.')), [api]);

    React.useEffect(() => {
        load();
    }, [load]);

    const reload = useDebouncedCallback(load, 500);
    const deleteShelf = useDeleteShelf();
    const relink = shelf => {
        setRelinked(shelf);
        setRelinkOpen(true);
    };
    const follow = () => data !== null && reload();
    useBookUpdates(book => book.library_id === libraryId, follow);
    useNewCovers((data?.shelves ?? []).filter(shelf => shelf.cover_url === null && shelf.cover_book_id !== null).map(shelf => shelf.cover_book_id), follow);
    // The new volumes are in the index
    useActivityChange(checkKey, reload, true);

    const setParam = React.useCallback((name, value) => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        value ? next.set(name, value) : next.delete(name);
        return next;
    }, { replace: true }), [setSearchParams]);
    const onSearch = React.useCallback(value => setParam('q', value), [setParam]);
    const clearFilters = () => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        ['q', ...SHELF_FILTERS].forEach(name => next.delete(name));
        return next;
    }, { replace: true });

    const terms = q.toLowerCase().split(/\s+/).filter(Boolean);
    const shelves = (data?.shelves ?? [])
        .filter(shelf => terms.every(term => `${shelf.name} ${shelf.path}`.toLowerCase().includes(term)) && matchesFilters(shelf, metadata))
        .sort(COMPARATORS[sort]);
    const activeFilters = [...(q ? [{ key: 'q', label: `Search: ${q}` }] : []), ...filterTags(metadata)];
    const metadataFields = filterFields(metadata, valuesOf(data?.shelves ?? []));
    const notInShelves = data?.not_in_shelves;
    const showNotInShelves = notInShelves?.books_count > 0 && activeFilters.length === 0;

    const checkNewVolumes = () => start(client => client.shelves().checkReleases());

    let content;
    if (error && !data) {
        content = <Alert type="error" showIcon title="The shelves could not be loaded" description={error}/>;
    } else if (!data) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (shelves.length === 0 && !showNotInShelves) {
        content = activeFilters.length > 0
            ? <Empty description="No shelf matches the search and filters">
                <Button onClick={clearFilters}>Clear search and filters</Button>
            </Empty>
            : <Empty description="No shelf yet: a shelf groups the books of a folder">
                {isAdmin && <Button type="primary" icon={<PlusOutlined/>} onClick={() => setAddOpen(true)}>Add shelf</Button>}
            </Empty>;
    } else {
        content = <div style={{
            display: 'grid',
            gridTemplateColumns: 'repeat(auto-fill, minmax(min(340px, 100%), 1fr))',
            gap: 8,
        }}>
            {showNotInShelves && <ShelfRow shelf={notInShelves}/>}
            {shelves.map(shelf => <ShelfRow
                key={shelf.id}
                shelf={shelf}
                onRelink={relink}
                onRemove={isAdmin ? removed => deleteShelf(removed, removed.missing_count, load) : null}
            />)}
        </div>;
    }

    return <PageBody padding="16px 24px">
        <title>Shelves</title>
        <ShelfAddDrawer
            open={addOpen}
            onClose={() => setAddOpen(false)}
            onAdded={shelf => navigate(paths.shelf(shelf.id))}
        />
        {relinked && <RelinkShelfDrawer shelf={relinked} open={relinkOpen} onClose={() => setRelinkOpen(false)} onSaved={load}/>}
        <UpcomingVolumesDrawer
            open={upcomingOpen}
            onClose={() => setUpcomingOpen(false)}
            volumes={data?.upcoming_volumes ?? []}
            linkOf={({ shelf }) => ({ to: paths.shelf(shelf.id), name: shelf.name })}
        />
        <BooksToolbar
            title="Shelves"
            count={data && <CountTag
                total={data.shelves.length}
                filtered={activeFilters.length > 0 ? shelves.length : null}
                compact={isMobile}
                noun="shelves"
            />}
            actions={<>
                <Button icon={<CalendarOutlined/>} disabled={!data} onClick={() => setUpcomingOpen(true)} aria-label="Upcoming">
                    {isMobile ? null : 'Upcoming'}
                </Button>
                {isAdmin && <>
                    <Tooltip title="Looks for the volumes of each series that came out after the last one of its shelf">
                        <Button icon={<SyncOutlined spin={checking}/>} disabled={!data?.shelves.length || checking} onClick={checkNewVolumes} aria-label="Check new volumes">
                            {isMobile ? null : 'Check new volumes'}
                        </Button>
                    </Tooltip>
                    <Button type="primary" icon={<PlusOutlined/>} onClick={() => setAddOpen(true)} aria-label="Add shelf">
                        {isMobile ? null : 'Add shelf'}
                    </Button>
                </>}
            </>}
        >
            <SearchBox
                value={q}
                onSearch={onSearch}
                placeholder="Search shelves"
                delay={150}
                style={{ flex: '1 1 200px', maxWidth: 360 }}
            />
            <ListControls
                main={<Select
                    value={sort}
                    onChange={value => setParam('sort', value === 'name' ? '' : value)}
                    options={SORTS}
                    style={{ width: isMobile ? '100%' : 150 }}
                    aria-label="Sort by"
                />}
                count={activeFilters.filter(({ key }) => key !== 'q').length}
                width={340}
            >
                {metadataFields.length > 0 && <MetadataFilters fields={metadataFields} onChange={setParam}/>}
            </ListControls>
        </BooksToolbar>
        <ActiveFilters filters={activeFilters} onRemove={setParam} onClear={clearFilters}/>
        {content}
    </PageBody>;
}
