import PageBody from "@CoreBundle/components/layout/PageBody";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import useMercureTopic, { BOOK_ACTIONS, libraryTopics, useDebouncedCallback } from "@BooksBundle/components/library/list/useMercureTopic";
import ReleaseCheckBanner from "@BooksBundle/components/library/shelves/ReleaseCheckBanner";
import ShelfAddDrawer from "@BooksBundle/components/library/shelves/ShelfAddDrawer";
import ShelfRow from "@BooksBundle/components/library/shelves/ShelfRow";
import UpcomingVolumesDrawer from "@BooksBundle/components/library/shelves/UpcomingVolumesDrawer";
import useReleaseCheck, { isActive, RELEASE_CHECK_ACTION, RELEASE_CHECK_REFRESH } from "@BooksBundle/components/library/shelves/useReleaseCheck";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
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
 * on a phone). "Not in shelves" comes first, while some books have no shelf. The search (name or folder) and the
 * order are applied here and kept in the URL (?q=&sort=). "Upcoming" lists the volumes to come of every shelf. Admins add shelves from the toolbar, and look for new volumes
 * of the series ("Check new volumes"): it runs in the background and a banner follows it (useReleaseCheck), also on a
 * page opened meanwhile.
 *
 * The counts follow the library: the page listens to the book updates of "All books" and reloads the index once they
 * stop for half a second, and after a reconnection to the hub (updates may have been missed while the stream was
 * down).
 */
export default function LibraryShelves() {
    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [addOpen, setAddOpen] = React.useState(false);
    const [upcomingOpen, setUpcomingOpen] = React.useState(false);
    const [searchParams, setSearchParams] = useSearchParams();
    const q = searchParams.get('q') ?? '';
    const sort = COMPARATORS[searchParams.get('sort')] ? searchParams.get('sort') : 'name';

    const api = useBackendApi();
    const { libraryId, paths } = useLibrary();
    const navigate = useNavigate();
    const isMobile = useIsMobile();
    const isAdmin = useIsBooksAdmin();

    const { check, follow, dismiss } = useReleaseCheck();
    const checking = isActive(check);
    const load = React.useCallback(() => api
        .shelves()
        .get()
        .then(res => {
            setData(res.data);
            setError(null);
            follow(res.data.release_check);
        }, err => setError(err.response?.data?.detail ?? err.message ?? 'The request failed.')), [api, follow]);

    React.useEffect(() => {
        load();
    }, [load]);

    React.useEffect(() => {
        if (!checking) {
            return;
        }
        const timer = setInterval(load, RELEASE_CHECK_REFRESH);
        return () => clearInterval(timer);
    }, [checking, load]);

    const reload = useDebouncedCallback(load, 500);
    useMercureTopic(libraryTopics(libraryId).all, payload => {
        if (payload.action === RELEASE_CHECK_ACTION) {
            follow(payload.check);
        }
        // The new volumes are in the index, once the check is over
        if (BOOK_ACTIONS.includes(payload.action) || (payload.action === RELEASE_CHECK_ACTION && !isActive(payload.check))) {
            reload();
        }
    }, data !== null, reload);

    const setParam = React.useCallback((name, value) => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        value ? next.set(name, value) : next.delete(name);
        return next;
    }, { replace: true }), [setSearchParams]);
    const onSearch = React.useCallback(value => setParam('q', value), [setParam]);

    const shelves = React.useMemo(() => {
        const terms = q.toLowerCase().split(/\s+/).filter(Boolean);
        return (data?.shelves ?? [])
            .filter(shelf => terms.every(term => `${shelf.name} ${shelf.path}`.toLowerCase().includes(term)))
            .sort(COMPARATORS[sort]);
    }, [data, q, sort]);
    const notInShelves = data?.not_in_shelves;
    const showNotInShelves = notInShelves?.books_count > 0 && !q;

    const checkNewVolumes = () => api
        .withErrorHandling()
        .shelves()
        .checkReleases()
        .then(res => follow(res.data), () => {});

    let content;
    if (error && !data) {
        content = <Alert type="error" showIcon title="The shelves could not be loaded" description={error}/>;
    } else if (!data) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (shelves.length === 0 && !showNotInShelves) {
        content = q
            ? <Empty description="No shelf matches the search"/>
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
            {shelves.map(shelf => <ShelfRow key={shelf.id} shelf={shelf}/>)}
        </div>;
    }

    return <PageBody padding="16px 24px">
        <title>Shelves</title>
        <ShelfAddDrawer
            open={addOpen}
            onClose={() => setAddOpen(false)}
            onAdded={shelf => navigate(paths.shelf(shelf.id))}
        />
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
                filtered={q ? shelves.length : null}
                compact={isMobile}
                noun="shelves"
            />}
            actions={<>
                <Button icon={<CalendarOutlined/>} disabled={!data} onClick={() => setUpcomingOpen(true)} aria-label="Upcoming">
                    {isMobile ? null : 'Upcoming'}
                </Button>
                {isAdmin && <>
                    <Tooltip title="Looks for the volumes of each series that came out after the last one of its shelf">
                        <Button icon={<SyncOutlined/>} disabled={!data?.shelves.length || checking} onClick={checkNewVolumes} aria-label="Check new volumes">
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
            <Select
                value={sort}
                onChange={value => setParam('sort', value === 'name' ? '' : value)}
                options={SORTS}
                style={{ width: 150 }}
                aria-label="Sort by"
            />
        </BooksToolbar>
        {isAdmin && check && <ReleaseCheckBanner check={check} onDismiss={dismiss}/>}
        {content}
    </PageBody>;
}
