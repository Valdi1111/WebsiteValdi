import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { progressText } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { CatalogTag } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { CardGrid } from "@BooksBundle/components/library/list/BookGrid";
import BooksToolbar from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { errorDetail } from "@CoreBundle/api-utils";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { formatCount, formatDateFromIso } from "@CoreBundle/format-utils";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { MANGA_STATUS_CATALOG } from "@MangaBundle/components/list/listMangaCatalogs";
import PageBody from "@CoreBundle/components/layout/PageBody";
import PartCard from "@MangaBundle/components/series/PartCard";
import PartEditDrawer from "@MangaBundle/components/series/PartEditDrawer";
import SeriesEditDrawer from "@MangaBundle/components/series/SeriesEditDrawer";
import { LastKnownVolume, SeriesNewVolumes, SeriesNextVolume } from "@MangaBundle/components/series/SeriesReleases";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { seriesProgress } from "@MangaBundle/utils/progress";
import { ArrowLeftOutlined, CheckOutlined, CheckSquareOutlined, EditOutlined, ReadOutlined, UndoOutlined } from "@ant-design/icons";
import { Alert, App, Button, Empty, Flex, Progress, Result, Spin, Tooltip, Typography } from "antd";
import { Link, useNavigate, useParams } from "react-router";
import React from "react";

/**
 * Where the main button of a series leads: on with the part being read, or to the first one.
 *
 * @param {Object} series SeriesDetail
 * @returns {?{partId: number, label: string, note: ?string}} null when no part can be read
 */
function mainAction({ continue: next, last_read: lastRead, parts }) {
    if (next) {
        const { part_id: partId, label, page } = next;
        return { partId, label: lastRead ? 'Continue' : 'Start reading', note: page > 1 ? `${label}, page ${page}` : label };
    }
    const first = parts.find(part => !part.error);
    return first ? { partId: first.id, label: 'Read again', note: first.label } : null;
}

/** @param {Object} part Part */
const labelInFolder = ({ folder, label }) => `${folder}/${label}`;

/**
 * How far the user is on the tracker, in volumes when the series has only volumes here, else in chapters. When only one
 * of the two is recorded on the tracker, it is that one.
 */
function TrackerProgress({ series: { list_entry: entry, chapters_count: chaptersCount } }) {
    const { label, buildMangaUrl } = TRACKER_CATALOG[entry.tracker];
    const volumes = entry.num_volumes_read > 0;
    const chapters = entry.num_chapters_read > 0;
    const inVolumes = volumes === chapters ? chaptersCount === 0 : volumes;
    const read = inVolumes
        ? `${progressText(entry.num_volumes_read, entry.num_volumes)} volumes read`
        : `${progressText(entry.num_chapters_read, entry.num_chapters)} chapters read`;

    return <Flex wrap align="center" gap="small">
        <a href={buildMangaUrl(entry.id)} target="_blank" rel="noreferrer">{label}</a>
        <CatalogTag catalog={MANGA_STATUS_CATALOG} value={entry.status} style={{ marginInlineEnd: 0 }}/>
        <Typography.Text type="secondary">{read}{entry.score && `, score ${entry.score}`}</Typography.Text>
    </Flex>;
}

/**
 * The cover, the progress, here and on the tracker, the last volume that is known, and the button that goes on reading
 */
function SeriesSummary({ series }) {
    const { paths } = useLibrary();
    const isMobile = useIsMobile();
    const action = mainAction(series);

    return <Flex gap={isMobile ? 12 : 24} style={{ marginBottom: isMobile ? 12 : 24 }}>
        <div className="books-card-cover" style={{ width: isMobile ? 110 : 180, flexShrink: 0 }}>
            <ItemCover coverUrl={series.cover_url} title={series.title}/>
        </div>
        <Flex vertical gap="small" justify="center" align="flex-start" style={{ minWidth: 0, flex: 1, maxWidth: 480 }}>
            <Typography.Text>{seriesProgress(series)}</Typography.Text>
            <Progress
                percent={Math.floor(series.finished_count / Math.max(series.parts_count, 1) * 100)}
                size="small"
                style={{ margin: 0 }}
                aria-label="Read"
            />
            {series.last_read && <Typography.Text type="secondary">Last read on {formatDateFromIso(series.last_read)}</Typography.Text>}
            {series.list_entry && <TrackerProgress series={series}/>}
            {series.releases && <LastKnownVolume releases={series.releases}/>}
            {action && <Link to={paths.part(action.partId)} style={{ marginTop: 8, maxWidth: '100%' }}>
                <Button type="primary" size="large" icon={<ReadOutlined/>}>{action.label}</Button>
            </Link>}
            {action && <Typography.Text type="secondary" ellipsis style={{ maxWidth: '100%' }}>{action.note}</Typography.Text>}
        </Flex>
    </Flex>;
}

/**
 * A series (`/libraries/:libraryId/series/:seriesId`): where to go on reading, and its volumes and chapters in their
 * order.
 *
 * - The volumes that came out after the last one of the library are next to the title, and so is the first one to come,
 *   which on a phone goes below it.
 * - "Select" (every user) selects several parts, to mark them as read or as unread together.
 * - Admins get "Edit" on the series (title, reading mode) and on each part (kind, number, place).
 */
export default function SeriesPage() {
    const { seriesId } = useParams();
    const { paths } = useLibrary();
    const api = useBackendApi();
    const navigate = useNavigate();
    const { modal } = App.useApp();
    const isMobile = useIsMobile();
    const isAdmin = useIsMangaAdmin();

    const [series, setSeries] = React.useState(null);
    // {missing, message}
    const [error, setError] = React.useState(null);
    const [editOpen, setEditOpen] = React.useState(false);
    // The part in its drawer: it stays there while the drawer closes
    const [edited, setEdited] = React.useState(null);
    const [partEditOpen, setPartEditOpen] = React.useState(false);

    // Moving to another series ignores the answer for the previous one
    const sequence = React.useRef(0);
    const load = React.useCallback(() => {
        const request = ++sequence.current;
        return api.getSeries(seriesId).then(({ data }) => {
            if (request === sequence.current) {
                setSeries(data);
                setError(null);
            }
        }, err => {
            if (request === sequence.current) {
                setError({ missing: err.response?.status === 404, message: errorDetail(err) });
            }
        });
    }, [api, seriesId]);

    React.useEffect(() => {
        setSeries(null);
        setError(null);
        load();
    }, [load]);

    const parts = React.useMemo(() => series?.parts ?? [], [series]);
    const labels = React.useMemo(() => Map.groupBy(parts, labelInFolder), [parts]);
    const selection = useSelection(parts, { scope: seriesId, ready: series !== null });

    const mark = React.useCallback((ids, read) => {
        const status = read ? 'read' : 'unread';
        const request = api.withLoadingMessage({
            key: 'manga-mark',
            loadingContent: `Marking as ${status}...`,
            successContent: `Marked as ${status}`,
        });
        return (read ? request.markRead(ids) : request.markUnread(ids)).then(load);
    }, [api, load]);

    // The error toast is already shown
    const onMark = React.useCallback((part, read) => mark([part.id], read).catch(() => {}), [mark]);
    const onEdit = React.useCallback(part => {
        setEdited(part);
        setPartEditOpen(true);
    }, []);

    const markSelected = read => {
        const { items } = selection;
        const count = formatCount(items.length, items.every(part => part.kind === items[0].kind) ? items[0].kind : 'part');
        modal.confirm({
            title: `Mark ${count} as ${read ? 'read' : 'unread'}?`,
            content: 'Your place in them is cleared.',
            okText: `Mark as ${read ? 'read' : 'unread'}`,
            onOk: () => mark(items.map(part => part.id), read).then(() => selection.finish(items.map(part => part.id))),
        });
    };

    if (error?.missing) {
        return <Flex style={{ width: '100%' }} justify="center" align="center">
            <title>Series not found</title>
            <Result
                status="404"
                title="Series not found"
                extra={<Button type="primary" onClick={() => navigate(paths.library)}>Back to the library</Button>}
            />
        </Flex>;
    }

    const nothing = selection.count === 0 ? 'Select a volume or a chapter first' : null;
    const bar = selection.selecting && <SelectionBar
        label={`${selection.count.toLocaleString()} selected`}
        actions={[
            { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, disabledReason: nothing, onClick: () => markSelected(true) },
            { key: 'markUnread', label: 'Mark as unread', icon: <UndoOutlined/>, disabledReason: nothing, onClick: () => markSelected(false) },
        ]}
        onSelectAll={() => selection.add(parts.map(part => part.id))}
        allSelected={parts.length > 0 && selection.count === parts.length}
        onClear={selection.clear}
        onCancel={selection.stop}
        compact={isMobile}
        autoFocus={selection.started}
    />;

    let content;
    if (series === null) {
        content = error
            ? <Alert type="error" showIcon title="The series could not be loaded" description={error.message}/>
            : <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else {
        content = <>
            {error && <Alert type="warning" showIcon style={{ marginBottom: 12 }} title="The series could not be refreshed" description={error.message}/>}
            <SeriesSummary series={series}/>
            {parts.length === 0
                ? <Empty description="No volume or chapter in this series"/>
                : <CardGrid>
                    {parts.map(part => <PartCard
                        key={part.id}
                        part={part}
                        repeated={labels.get(labelInFolder(part)).length > 1}
                        onMark={onMark}
                        onEdit={isAdmin ? onEdit : null}
                        onSelect={selection.toggle}
                        selecting={selection.selecting}
                        selected={selection.keys.has(part.id)}
                    />)}
                </CardGrid>}
        </>;
    }

    return <PageBody padding="16px 24px" footer={bar}>
        <title>{series?.title ?? 'Series'}</title>
        {series && isAdmin && <SeriesEditDrawer series={series} open={editOpen} onClose={() => setEditOpen(false)} onSaved={setSeries}/>}
        {edited && <PartEditDrawer
            part={edited}
            count={parts.length}
            open={partEditOpen}
            onClose={() => setPartEditOpen(false)}
            onSaved={setSeries}
        />}
        <BooksToolbar
            before={<Tooltip title="Library">
                <Button type="text" icon={<ArrowLeftOutlined/>} onClick={() => navigate(paths.library)} aria-label="Back to the library"/>
            </Tooltip>}
            title={series?.title ?? 'Series'}
            count={series?.releases && <>
                <SeriesNewVolumes releases={series.releases}/>
                {!isMobile && <SeriesNextVolume releases={series.releases}/>}
            </>}
            subtitle={series && series.path !== series.title ? series.path : null}
            actions={series && <>
                <Button
                    icon={<CheckSquareOutlined/>}
                    type={selection.selecting ? 'primary' : 'default'}
                    disabled={parts.length === 0}
                    onClick={selection.selecting ? selection.stop : selection.start}
                    aria-label="Select volumes and chapters"
                    aria-pressed={selection.selecting}
                >
                    {isMobile ? null : 'Select'}
                </Button>
                {isAdmin && <Button icon={<EditOutlined/>} onClick={() => setEditOpen(true)} aria-label="Edit series">
                    {isMobile ? null : 'Edit'}
                </Button>}
                {!isMobile && <CardSizeSlider/>}
            </>}
        >
            {/* No room next to the title */}
            {isMobile && series?.releases?.upcoming_volumes.length > 0 && <SeriesNextVolume releases={series.releases}/>}
        </BooksToolbar>
        {content}
    </PageBody>;
}
