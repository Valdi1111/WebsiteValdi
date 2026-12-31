import BookGrid from "@BooksBundle/components/library/list/BookGrid";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import { isActive } from "@CoreBundle/components/activity/activities";
import { useActivity, useActivityChange } from "@CoreBundle/components/activity/ActivityProvider";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { ActiveFilters, FilterField, ListControls, SortControl } from "@BooksBundle/components/library/list/ListFilters";
import MetadataFilters from "@BooksBundle/components/library/list/MetadataFilters";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import UpcomingVolumesDrawer from "@BooksBundle/components/library/shelves/UpcomingVolumesDrawer";
import { filterFields, filterTags, readFilters, SERIES_FILTERS } from "@CoreBundle/components/metadata/metadataFilters";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import LibrarySettingsDrawer from "@MangaBundle/components/library/LibrarySettingsDrawer";
import SeriesCard from "@MangaBundle/components/library/SeriesCard";
import SeriesReadingDrawer from "@MangaBundle/components/library/SeriesReadingDrawer";
import SeriesSelectionBar from "@MangaBundle/components/library/SeriesSelectionBar";
import useSeriesList from "@MangaBundle/components/library/useSeriesList";
import useNewCovers from "@MangaBundle/components/live/useNewCovers";
import IgnoredDrawer from "@MangaBundle/components/shared/IgnoredDrawer";
import RelinkSeriesDrawer from "@MangaBundle/components/shared/RelinkSeriesDrawer";
import useIgnored from "@MangaBundle/components/shared/useIgnored";
import useItemActions, { nameItems } from "@MangaBundle/components/shared/useItemActions";
import useStartOperation from "@MangaBundle/components/shared/useStartOperation";
import PageBody from "@CoreBundle/components/layout/PageBody";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { libraryPaths } from "@MangaBundle/utils/paths";
import {
    CalendarOutlined, CheckSquareOutlined, CloudDownloadOutlined, EyeInvisibleOutlined, FileSearchOutlined, MoreOutlined, SettingOutlined,
    SyncOutlined,
} from "@ant-design/icons";
import { Alert, Button, Dropdown, Empty, Flex, Segmented, Select, Spin, Tooltip, Typography } from "antd";
import { useSearchParams } from "react-router";
import React from "react";

/** The sorts of the server (SeriesListSort), with the direction each takes when none is chosen */
const SORTS = [
    { value: 'recent', label: 'Recently read', descending: true },
    { value: 'updated', label: 'Recently updated', descending: true },
    { value: 'title', label: 'Title', descending: false },
];

const MISSING_FILTER = 'missing';
/** The states of the server (SeriesListFilter); "Missing" is there only when some are */
const FILTERS = [
    { value: '', label: 'All' },
    { value: 'unread', label: 'Unread' },
    { value: 'reading', label: 'Reading' },
    { value: 'read', label: 'Read' },
];

/** An entry of the menu, with what it is about */
const menuLabel = (label, note) => <>
    {label}
    <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12 }}>{note}</Typography.Text>
</>;

/**
 * The library (`/libraries/:libraryId`): its series in a grid of cards loaded page by page. The search, the filters (the
 * reading status, the translation group, the ones of metadataFilters.js), the sort and its direction are applied by the
 * server and kept in the URL (?q=&filter=&group=&genre=&author=&series_status=&content_rating=&licensed=&type=&sort=&order=).
 * The default order is the series read most recently first.
 *
 * "Select" (every user) selects several series, for the actions of SeriesSelectionBar. "Upcoming" lists the volumes to
 * come of every library. Admins get "Scan" and, in the menu, what else is about the library: the metadata, what is
 * ignored, the settings, and "Check new volumes", which is about every library.
 *
 * The operations are followed in the header (ActivityButton). The list is loaded again while a scan or a refresh of the
 * metadata runs, each time its state says that it went on, at the end of a check, and when covers that were not there are
 * made.
 */
export default function Library() {
    const [searchParams, setSearchParams] = useSearchParams();
    const sort = SORTS.find(({ value }) => value === searchParams.get('sort')) ?? SORTS[0];
    const order = ['asc', 'desc'].includes(searchParams.get('order')) ? searchParams.get('order') : '';
    const descending = order === '' ? sort.descending : order === 'desc';
    const q = searchParams.get('q') ?? '';
    const askedFilter = searchParams.get('filter') ?? '';
    const filter = askedFilter === MISSING_FILTER || FILTERS.some(({ value }) => value === askedFilter) ? askedFilter : '';
    const group = searchParams.get('group') ?? '';
    const metadata = readFilters(SERIES_FILTERS, searchParams);

    const isMobile = useIsMobile();
    const isAdmin = useIsMangaAdmin();
    const list = useSeriesList({ q, filter, group, ...metadata, sort: sort.value, order });
    const selection = useSelection(list.series);
    const actions = useItemActions();

    const { libraryId } = useLibrary();
    const scanKey = `manga.scan.${libraryId}`;
    const scan = useActivity(scanKey);
    const scanning = isActive(scan);
    const checking = isActive(useActivity('manga.releases'));
    const start = useStartOperation();
    const startScan = () => start(client => client.startScan());
    const startRefresh = data => start(client => client.refreshMetadata(data));

    // Stable, for the cards
    const latestReload = React.useRef(null);
    latestReload.current = list.reload;
    const reload = React.useCallback(() => latestReload.current(), []);
    useActivityChange(scanKey, reload);
    useActivityChange(`manga.metadata.${libraryId}`, reload);
    useActivityChange('manga.releases', reload, true);
    useNewCovers(list.series.filter(series => series.cover_url === null).map(({ id }) => id), reload);

    const api = useBackendApi();
    const [upcoming, setUpcoming] = React.useState([]);
    // The open drawer: 'upcoming', 'settings', 'ignored', 'mode' or 'relink'
    const [drawer, setDrawer] = React.useState(null);
    // Only that one: what it saved can be answered after another one was opened
    const closeDrawer = name => () => setDrawer(open => (open === name ? null : open));
    // The series the last two are about: they stay there while the drawer closes
    const [edited, setEdited] = React.useState([]);
    const ignored = useIgnored(drawer === 'ignored');

    const showUpcoming = () => api.withErrorHandling().getUpcomingVolumes().then(({ data }) => {
        setUpcoming(data.upcoming_volumes);
        // Not over one that was opened meanwhile
        setDrawer(open => open ?? 'upcoming');
    }, () => {});
    const editMode = items => {
        setEdited(items);
        setDrawer('mode');
    };
    const onRelink = React.useCallback(series => {
        setEdited([series]);
        setDrawer('relink');
    }, []);
    const onRemove = React.useCallback(series => actions.remove('series', [series], reload, reload), [actions, reload]);
    const refreshSelected = items => actions.refresh('series', items, data => startRefresh(data).then(started => started && selection.stop()));

    const setParams = React.useCallback(changes => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        Object.entries(changes).forEach(([name, value]) => (value === '' ? next.delete(name) : next.set(name, value)));
        return next;
    }, { replace: true }), [setSearchParams]);
    const onSearch = React.useCallback(value => setParams({ q: value }), [setParams]);

    const clearFilters = () => setParams(Object.fromEntries(['q', 'filter', 'group', ...SERIES_FILTERS].map(name => [name, ''])));

    const filterOptions = list.missingCount > 0 || filter === MISSING_FILTER
        ? [...FILTERS, { value: MISSING_FILTER, label: 'Missing' }]
        : FILTERS;
    const activeFilters = [
        q && { key: 'q', label: `Search: ${q}` },
        filter && { key: 'filter', label: `Reading status: ${filterOptions.find(({ value }) => value === filter).label}` },
        group && { key: 'group', label: `Translation group: ${group}` },
        ...filterTags(metadata),
    ].filter(Boolean);
    const metadataFields = filterFields(metadata, list.metadataValues);

    const scanButton = props => <Button icon={<SyncOutlined spin={scanning}/>} disabled={scanning} onClick={startScan} aria-label="Scan" {...props}/>;
    const menu = [
        ...(isMobile ? [
            { key: 'upcoming', label: menuLabel('Upcoming', 'Volumes to come, every library'), icon: <CalendarOutlined/>, onClick: showUpcoming },
            { key: 'scan', label: menuLabel('Scan', 'New and changed files'), icon: <SyncOutlined spin={scanning}/>, disabled: scanning, onClick: startScan },
        ] : []),
        { key: 'check', label: menuLabel('Check new volumes', 'Every library'), icon: <FileSearchOutlined/>, disabled: checking, onClick: () => start(client => client.startReleaseCheck()) },
        {
            key: 'refresh',
            label: menuLabel('Refresh metadata', 'Every series of this library'),
            icon: <CloudDownloadOutlined/>,
            onClick: () => actions.refresh('library', [], startRefresh),
        },
        { type: 'divider' },
        { key: 'ignored', label: 'Ignored series', icon: <EyeInvisibleOutlined/>, onClick: () => setDrawer('ignored') },
        { key: 'settings', label: 'Settings', icon: <SettingOutlined/>, onClick: () => setDrawer('settings') },
    ];

    let content;
    if (list.series.length > 0) {
        content = <Spin spinning={list.loading} delay={300}>
            {list.error && <Alert type="warning" showIcon style={{ marginBottom: 12 }} title="The list could not be refreshed" description={list.error}/>}
            <BookGrid
                itemCount={list.series.length}
                hasMore={list.hasMore}
                loadingMore={list.loadingMore}
                stalled={list.stalled}
                loadMore={list.loadMore}
            >
                {list.series.map(series => <SeriesCard
                    key={series.id}
                    series={series}
                    onSelect={selection.toggle}
                    onRelink={isAdmin ? onRelink : null}
                    onRemove={isAdmin ? onRemove : null}
                    selecting={selection.selecting}
                    selected={selection.keys.has(series.id)}
                />)}
            </BookGrid>
        </Spin>;
    } else if (list.loading) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (list.error) {
        content = <Alert type="error" showIcon title="The series could not be loaded" description={list.error}/>;
    } else if (list.totalCount === 0) {
        content = <Empty description={scan?.status === 'completed' ? 'The scan found no series in the folder of the library' : 'The library has no series yet'}>
            {isAdmin && !scanning && scanButton({ type: 'primary', children: 'Scan the library' })}
        </Empty>;
    } else {
        content = <Empty description="No series matches the search and filters">
            <Button onClick={clearFilters}>Clear search and filters</Button>
        </Empty>;
    }

    return <PageBody
        padding="16px 24px"
        footer={selection.selecting && <SeriesSelectionBar
            selection={selection}
            list={list}
            actions={actions}
            onReadingMode={editMode}
            onRefresh={refreshSelected}
            reload={reload}
        />}
    >
        <title>Manga</title>
        <UpcomingVolumesDrawer
            open={drawer === 'upcoming'}
            onClose={closeDrawer('upcoming')}
            volumes={upcoming}
            linkOf={({ series }) => ({ to: libraryPaths(series.library_id).series(series.id), name: series.title })}
            note={<Typography.Text type="secondary">
                Dates from <a href="https://mangabaka.org" target="_blank" rel="noreferrer">MangaBaka</a>
            </Typography.Text>}
        />
        {isAdmin && <>
            <LibrarySettingsDrawer
                open={drawer === 'settings'}
                onClose={closeDrawer('settings')}
                onSaved={reload}
            />
            <IgnoredDrawer
                title="Ignored series"
                open={drawer === 'ignored'}
                onClose={closeDrawer('ignored')}
                ignored={ignored}
                onRestored={() => {
                    ignored.reload();
                    reload();
                }}
            />
            <SeriesReadingDrawer
                title={edited.length > 0 && `Reading mode of ${nameItems('series', edited)}`}
                open={drawer === 'mode'}
                onClose={closeDrawer('mode')}
                save={data => api.editSeveralSeries(edited.map(series => series.id), data)}
                onSaved={() => {
                    selection.stop();
                    reload();
                }}
            />
            {edited.length > 0 && <RelinkSeriesDrawer series={edited[0]} open={drawer === 'relink'} onClose={closeDrawer('relink')} onSaved={reload}/>}
        </>}
        <BooksToolbar
            title="Library"
            count={list.totalCount > 0 && <CountTag
                total={list.totalCount}
                filtered={activeFilters.length > 0 ? list.seriesCount : null}
                compact={isMobile}
                noun="series"
            />}
            actions={<>
                <Button
                    icon={<CheckSquareOutlined/>}
                    type={selection.selecting ? 'primary' : 'default'}
                    disabled={list.series.length === 0 && !selection.selecting}
                    onClick={selection.selecting ? selection.stop : selection.start}
                    aria-label="Select series"
                    aria-pressed={selection.selecting}
                >
                    {isMobile ? null : 'Select'}
                </Button>
                {(!isMobile || !isAdmin) && <Button icon={<CalendarOutlined/>} onClick={showUpcoming} aria-label="Upcoming">
                    {isMobile ? null : 'Upcoming'}
                </Button>}
                {isAdmin && !isMobile && <Tooltip title="Looks for new and changed files in the folder of the library">
                    {scanButton({ children: 'Scan' })}
                </Tooltip>}
                {isAdmin && <Dropdown menu={{ items: menu }} trigger={['click']} placement="bottomRight">
                    <Button icon={<MoreOutlined/>} aria-label="More actions"/>
                </Dropdown>}
            </>}
        >
            <SearchBox value={q} onSearch={onSearch} placeholder="Search title, author, folder"/>
            <ListControls
                main={<SortControl
                    sorts={SORTS}
                    value={sort.value}
                    descending={descending}
                    // A new sort starts with its own natural direction
                    onSort={value => setParams({ sort: value, order: '' })}
                    onOrder={value => setParams({ order: value })}
                />}
                count={activeFilters.filter(({ key }) => key !== 'q').length}
                width={340}
                coverSize
            >
                <FilterField label="Reading status">
                    <Segmented
                        block
                        // As wide as their names: five of the same width are too narrow on a phone
                        styles={{ item: { flex: '1 1 auto' } }}
                        options={filterOptions}
                        value={filter}
                        onChange={value => setParams({ filter: value })}
                    />
                </FilterField>
                {(list.translationGroups.length > 0 || group !== '') && <FilterField label="Translation group">
                    <Select
                        style={{ width: '100%' }}
                        allowClear
                        showSearch
                        placeholder="Any group"
                        value={group || undefined}
                        onChange={value => setParams({ group: value ?? '' })}
                        options={list.translationGroups.map(value => ({ value, label: value }))}
                    />
                </FilterField>}
                {metadataFields.length > 0 && <MetadataFilters fields={metadataFields} onChange={(name, value) => setParams({ [name]: value })}/>}
            </ListControls>
        </BooksToolbar>
        <ActiveFilters filters={activeFilters} onRemove={(key, left) => setParams({ [key]: left })} onClear={clearFilters}/>
        {content}
    </PageBody>;
}
