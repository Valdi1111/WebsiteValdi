import BookGrid from "@BooksBundle/components/library/list/BookGrid";
import BooksToolbar, { CountTag, useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import UpcomingVolumesDrawer from "@BooksBundle/components/library/shelves/UpcomingVolumesDrawer";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ReleaseCheckBanner from "@MangaBundle/components/library/ReleaseCheckBanner";
import ScanBanner from "@MangaBundle/components/library/ScanBanner";
import SeriesCard from "@MangaBundle/components/library/SeriesCard";
import { isActive, useReleaseCheck, useScan } from "@MangaBundle/components/library/useOperation";
import useSeriesList from "@MangaBundle/components/library/useSeriesList";
import Page from "@MangaBundle/components/Page";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { paths } from "@MangaBundle/utils/paths";
import { CalendarOutlined, FileSearchOutlined, SortAscendingOutlined, SortDescendingOutlined, SyncOutlined } from "@ant-design/icons";
import { Alert, Button, Empty, Flex, Select, Spin, Tooltip, Typography } from "antd";
import { useSearchParams } from "react-router";
import React from "react";

/** The sorts of GET /api/series, with the direction each takes when none is chosen */
const SORTS = [
    { value: 'recent', label: 'Recently read', descending: true },
    { value: 'updated', label: 'Recently updated', descending: true },
    { value: 'title', label: 'Title', descending: false },
];

/**
 * The library (`/`): every series in a grid of cards loaded page by page. The search, the sort and its direction are
 * applied by the server and kept in the URL (?q=&sort=&order=). The default order is the series read most recently first.
 *
 * "Upcoming" lists the volumes to come of every series. Admins get "Scan", and "Check new volumes" of the series. The list
 * is loaded again while a scan runs, each time its state says that it went on, and at the end of a check.
 */
export default function Library() {
    const [searchParams, setSearchParams] = useSearchParams();
    const sort = SORTS.find(({ value }) => value === searchParams.get('sort')) ?? SORTS[0];
    const order = ['asc', 'desc'].includes(searchParams.get('order')) ? searchParams.get('order') : '';
    const descending = order === '' ? sort.descending : order === 'desc';
    const q = searchParams.get('q') ?? '';

    const isMobile = useIsMobile();
    const isAdmin = useIsMangaAdmin();
    const list = useSeriesList({ q, sort: sort.value, order });
    const { shown: scan, last, start, dismiss } = useScan(isAdmin);
    const scanning = isActive(scan);
    const { shown: check, start: startCheck, dismiss: dismissCheck } = useReleaseCheck(isAdmin);
    const checking = isActive(check);

    const api = useBackendApi();
    const [upcoming, setUpcoming] = React.useState([]);
    const [upcomingOpen, setUpcomingOpen] = React.useState(false);
    const showUpcoming = () => api.withErrorHandling().getUpcomingVolumes().then(({ data }) => {
        setUpcoming(data.upcoming_volumes);
        setUpcomingOpen(true);
    }, () => {});

    const reload = React.useRef(null);
    reload.current = list.reload;
    React.useEffect(() => {
        if (scan) {
            reload.current();
        }
    }, [scan?.id, scan?.status, scan?.processed]);
    React.useEffect(() => {
        if (check && !checking) {
            reload.current();
        }
    }, [check?.id, checking]);

    const setParams = React.useCallback(changes => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        Object.entries(changes).forEach(([name, value]) => (value === '' ? next.delete(name) : next.set(name, value)));
        return next;
    }, { replace: true }), [setSearchParams]);
    const onSearch = React.useCallback(value => setParams({ q: value }), [setParams]);

    const scanButton = props => <Button icon={<SyncOutlined spin={scanning}/>} disabled={scanning} onClick={start} aria-label="Scan" {...props}/>;

    let content;
    if (list.loading && list.series.length === 0) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (!list.configured) {
        content = <Empty description={<>
            <div>The manga folder is not configured</div>
            {isAdmin && <div>Write its path in <code>MANGA_BASE_FOLDER</code>, in the <code>.env.local</code> of the server.</div>}
        </>}/>;
    } else if (list.error && list.series.length === 0) {
        content = <Alert type="error" showIcon title="The series could not be loaded" description={list.error}/>;
    } else if (list.totalCount === 0) {
        content = <Empty description={last?.status === 'completed' ? 'The scan found no series in the manga folder' : 'The library has no series yet'}>
            {isAdmin && !scanning && scanButton({ type: 'primary', children: 'Scan the manga folder' })}
        </Empty>;
    } else if (list.series.length === 0) {
        content = <Empty description="No series matches the search">
            <Button onClick={() => setParams({ q: '' })}>Clear the search</Button>
        </Empty>;
    } else {
        content = <Spin spinning={list.loading} delay={300}>
            {list.error && <Alert type="warning" showIcon style={{ marginBottom: 12 }} title="The list could not be refreshed" description={list.error}/>}
            <BookGrid
                itemCount={list.series.length}
                hasMore={list.hasMore}
                loadingMore={list.loadingMore}
                stalled={list.stalled}
                loadMore={list.loadMore}
            >
                {list.series.map(series => <SeriesCard key={series.id} series={series}/>)}
            </BookGrid>
        </Spin>;
    }

    return <Page>
        <title>Manga</title>
        <UpcomingVolumesDrawer
            open={upcomingOpen}
            onClose={() => setUpcomingOpen(false)}
            volumes={upcoming}
            linkOf={({ series }) => ({ to: paths.series(series.id), name: series.title })}
            note={<Typography.Text type="secondary">
                Dates from <a href="https://mangabaka.org" target="_blank" rel="noreferrer">MangaBaka</a>
            </Typography.Text>}
        />
        <BooksToolbar
            title="Library"
            count={list.totalCount > 0 && <CountTag total={list.totalCount} filtered={q ? list.seriesCount : null} compact={isMobile} noun="series"/>}
            actions={list.configured && <>
                <Button icon={<CalendarOutlined/>} disabled={list.totalCount === 0} onClick={showUpcoming} aria-label="Upcoming">
                    {isMobile ? null : 'Upcoming'}
                </Button>
                {isAdmin && <>
                    <Tooltip title="Looks for the volumes of each series that came out after the last one of the library">
                        <Button icon={<FileSearchOutlined/>} disabled={list.totalCount === 0 || checking} onClick={startCheck} aria-label="Check new volumes">
                            {isMobile ? null : 'Check new volumes'}
                        </Button>
                    </Tooltip>
                    <Tooltip title="Looks for new and changed files in the manga folder">
                        {scanButton({ children: isMobile ? null : 'Scan' })}
                    </Tooltip>
                </>}
            </>}
        >
            {list.configured && <>
                <SearchBox value={q} onSearch={onSearch} placeholder="Search title, folder"/>
                <Flex gap={4}>
                    <Select
                        value={sort.value}
                        // A new sort starts with its own natural direction
                        onChange={value => setParams({ sort: value, order: '' })}
                        options={SORTS.map(({ value, label }) => ({ value, label }))}
                        style={{ width: 170 }}
                        aria-label="Sort by"
                    />
                    <Tooltip title={descending ? 'Descending' : 'Ascending'}>
                        <Button
                            icon={descending ? <SortDescendingOutlined/> : <SortAscendingOutlined/>}
                            onClick={() => setParams({ order: descending ? 'asc' : 'desc' })}
                            aria-label="Reverse the order"
                        />
                    </Tooltip>
                </Flex>
                {!isMobile && <div style={{ marginLeft: 'auto' }}><CardSizeSlider/></div>}
            </>}
        </BooksToolbar>
        {scan && <ScanBanner scan={scan} onDismiss={dismiss}/>}
        {check && <ReleaseCheckBanner check={check} onDismiss={dismissCheck}/>}
        {content}
    </Page>;
}
