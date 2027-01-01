import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { CardGrid } from "@BooksBundle/components/library/list/BookGrid";
import BooksToolbar from "@BooksBundle/components/library/list/BooksToolbar";
import MatchDrawer from "@BooksBundle/components/library/series/MatchDrawer";
import { isActive } from "@CoreBundle/components/activity/activities";
import { useActivity, useActivityChange } from "@CoreBundle/components/activity/ActivityProvider";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { errorDetail } from "@CoreBundle/api-utils";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import PageBody from "@CoreBundle/components/layout/PageBody";
import useNewCovers from "@MangaBundle/components/live/useNewCovers";
import PartCard from "@MangaBundle/components/series/PartCard";
import PartEditDrawer from "@MangaBundle/components/series/PartEditDrawer";
import PartList from "@MangaBundle/components/series/PartList";
import PartSelectionBar from "@MangaBundle/components/series/PartSelectionBar";
import PartsToolbar, { COVERS, LIST } from "@MangaBundle/components/series/PartsToolbar";
import SeriesEditDrawer from "@MangaBundle/components/series/SeriesEditDrawer";
import SeriesHeader from "@MangaBundle/components/series/SeriesHeader";
import { SeriesNewVolumes, SeriesNextVolume } from "@MangaBundle/components/series/SeriesReleases";
import ChoiceDrawer from "@MangaBundle/components/shared/ChoiceDrawer";
import IgnoredDrawer from "@MangaBundle/components/shared/IgnoredDrawer";
import RelinkDrawer from "@CoreBundle/components/libraries/RelinkDrawer";
import RelinkSeriesDrawer, { NO_CANDIDATES } from "@MangaBundle/components/shared/RelinkSeriesDrawer";
import useIgnored from "@MangaBundle/components/shared/useIgnored";
import useItemActions, { nameItems } from "@MangaBundle/components/shared/useItemActions";
import useStartOperation from "@MangaBundle/components/shared/useStartOperation";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { doublesOf, isMissing, isReadable, relinkTargets, withFullNames } from "@MangaBundle/utils/parts";
import { libraryPaths } from "@MangaBundle/utils/paths";
import usePreference from "@MangaBundle/utils/usePreference";
import {
    ArrowLeftOutlined, CheckSquareOutlined, CloudDownloadOutlined, DeleteOutlined, EditOutlined, EyeInvisibleOutlined, LinkOutlined, MoreOutlined,
} from "@ant-design/icons";
import { Alert, App, Button, Dropdown, Empty, Flex, Result, Spin, Tooltip } from "antd";
import { useNavigate, useParams } from "react-router";
import React from "react";

const KINDS = [{ value: 'volume', label: 'Volume' }, { value: 'chapter', label: 'Chapter' }];

/** @param {Object} part Part */
const labelInFolder = ({ folder, label }) => `${folder}/${label}`;

const parseView = stored => ([COVERS, LIST].includes(stored) ? stored : null);

/**
 * The address `/libraries/:libraryId/series/:seriesId`: another series starts afresh, without the drawers and the
 * selection of the one before.
 */
export default function SeriesPage() {
    const { seriesId } = useParams();
    return <SeriesContent key={seriesId} seriesId={seriesId}/>;
}

/**
 * A series: where to go on reading, what is known of it (SeriesHeader), and its volumes and chapters in their order, as
 * covers or as a list (the choice is kept in this browser).
 *
 * - The volumes that came out after the last one of the library are next to the title, and so is the first one to come,
 *   which on a phone goes below it.
 * - "Select" (every user) selects several parts, for the actions of PartSelectionBar.
 * - What is missing on the disk stays, with "Relink" and "Delete" for the admins, who also edit, match and refresh the
 *   series and its parts, ignore them, and convert the ones that are a RAR.
 */
function SeriesContent({ seriesId }) {
    const { libraryId, paths } = useLibrary();
    const api = useBackendApi();
    const navigate = useNavigate();
    const { modal } = App.useApp();
    const isMobile = useIsMobile();
    const isAdmin = useIsMangaAdmin();
    const itemActions = useItemActions();
    const [view, setView] = usePreference('manga.partsView', COVERS, parseView);

    const [series, setSeries] = React.useState(null);
    // {missing, message}
    const [error, setError] = React.useState(null);
    // The open drawer: 'edit', 'match', 'relink', 'ignored', 'part', 'relinkPart' or 'kind'
    const [drawer, setDrawer] = React.useState(null);
    // Only that one: what it saved can be answered after another one was opened
    const closeDrawer = name => () => setDrawer(open => (open === name ? null : open));
    // The parts the last three are about: they stay there while the drawer closes
    const [editedParts, setEditedParts] = React.useState([]);
    const openPart = React.useCallback((name, items) => {
        setEditedParts(items);
        setDrawer(name);
    }, []);

    // Only the answer to the last request is used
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
        load();
    }, [load]);

    const ignored = useIgnored(isAdmin, seriesId);
    const { reload: reloadIgnored } = ignored;
    const reload = React.useCallback(() => {
        load();
        if (isAdmin) {
            reloadIgnored();
        }
    }, [load, reloadIgnored, isAdmin]);

    const conversionKey = `manga.conversion.${libraryId}`;
    const converting = isActive(useActivity(conversionKey));
    const start = useStartOperation();
    const startRefresh = data => start(client => client.refreshMetadata(data));
    const startConversion = ids => start(client => client.convert(ids));
    useActivityChange(`manga.metadata.${libraryId}`, reload, true);
    useActivityChange(conversionKey, reload);

    const parts = React.useMemo(() => withFullNames(series?.parts ?? []), [series]);
    useNewCovers(parts.some(part => part.cover_url === null && isReadable(part)) ? [series.id] : [], load);
    const labels = React.useMemo(() => Map.groupBy(parts, labelInFolder), [parts]);
    // As the series has them now: a new cover shows while the drawer is open
    const edited = React.useMemo(() => {
        const current = new Map(parts.map(part => [part.id, part]));
        return editedParts.map(part => current.get(part.id) ?? part);
    }, [parts, editedParts]);
    // Only the admins can take one of the files away. When none is left, the page shows every part again
    const doubles = React.useMemo(() => (isAdmin ? doublesOf(parts) : []), [isAdmin, parts]);
    const [onlyDoubles, setOnlyDoubles] = React.useState(false);
    const filtered = onlyDoubles && doubles.length > 0;
    const shown = React.useMemo(() => (filtered ? doubles.flat() : parts), [filtered, doubles, parts]);
    // What is not shown cannot be selected
    const selection = useSelection(shown, { ready: series !== null });

    const mark = React.useCallback((part, read) => {
        const status = read ? 'read' : 'unread';
        const request = api.withLoadingMessage({
            key: 'manga-mark',
            loadingContent: `Marking as ${status}...`,
            successContent: `Marked as ${status}`,
        });
        // The error toast is already shown
        (read ? request.markRead([part.id]) : request.markUnread([part.id])).then(load, () => {});
    }, [api, load]);

    const describe = React.useCallback(part => api.withErrorHandling().getPartMetadata(part.id).then(({ data }) => modal.info({
        title: part.label,
        icon: null,
        width: 640,
        mask: { closable: true },
        content: <Flex vertical gap={12}>
            <div style={{ whiteSpace: 'pre-line' }}>{data.description}</div>
            <div>{[data.release_date && `Released on ${formatReleaseDate(data.release_date)}`, data.isbn && `ISBN ${data.isbn}`].filter(Boolean).join(', ')}</div>
        </Flex>,
    }), () => {}), [api, modal]);

    // The cards and the rows are memoized, so what they get must be stable
    const latest = React.useRef(null);
    latest.current = {
        read: part => navigate(paths.part(part.id)),
        refresh: part => itemActions.refresh('parts', [part], startRefresh),
        convert: part => itemActions.convert([part], startConversion),
    };
    const partActions = React.useMemo(() => ({
        read: part => latest.current.read(part),
        mark,
        describe,
        admin: isAdmin ? {
            edit: part => openPart('part', [part]),
            refresh: part => latest.current.refresh(part),
            convert: part => latest.current.convert(part),
            count: part => itemActions.count([part], !part.counted, load),
            ignore: part => itemActions.ignore('parts', [part], reload),
            relink: part => openPart('relinkPart', [part]),
            remove: part => itemActions.remove('parts', [part], reload, reload),
            converting,
        } : null,
    }), [mark, describe, isAdmin, openPart, itemActions, load, reload, converting]);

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

    const stopAfter = start => data => start(data).then(started => started && selection.stop());
    const bar = selection.selecting && <PartSelectionBar
        selection={selection}
        parts={shown}
        actions={itemActions}
        admin={isAdmin ? {
            onKind: items => openPart('kind', items),
            onRefresh: items => itemActions.refresh('parts', items, stopAfter(startRefresh)),
            onConvert: items => itemActions.convert(items, stopAfter(startConversion)),
            converting,
        } : null}
        reload={reload}
    />;

    const gone = series !== null && isMissing(series);
    const toLibrary = () => navigate(paths.library);
    const removeSeries = () => itemActions.remove('series', [series], toLibrary, reload);
    const menu = series && isAdmin && [
        isMobile && { key: 'edit', label: 'Edit', icon: <EditOutlined/>, onClick: () => setDrawer('edit') },
        { key: 'match', label: 'Match', icon: <LinkOutlined/>, onClick: () => setDrawer('match') },
        {
            key: 'refresh',
            label: 'Refresh metadata',
            icon: <CloudDownloadOutlined/>,
            disabled: gone,
            onClick: () => itemActions.refresh('series', [series], startRefresh),
        },
        { type: 'divider' },
        !gone && { key: 'ignore', label: 'Ignore', icon: <EyeInvisibleOutlined/>, onClick: () => itemActions.ignore('series', [series], toLibrary) },
        { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: removeSeries },
    ].filter(Boolean);

    let content;
    if (series === null) {
        content = error
            ? <Alert type="error" showIcon title="The series could not be loaded" description={error.message}/>
            : <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else {
        content = <>
            {error && <Alert type="warning" showIcon style={{ marginBottom: 12 }} title="The series could not be refreshed" description={error.message}/>}
            {gone && <Alert
                type="error"
                showIcon
                icon={<DeleteOutlined/>}
                style={{ marginBottom: 12 }}
                title="The folder of this series is not on the disk any more"
                action={isAdmin && <Flex gap={8} wrap>
                    <Button size="small" onClick={() => setDrawer('relink')}>Relink</Button>
                    <Button size="small" danger onClick={removeSeries}>Delete</Button>
                </Flex>}
            />}
            <SeriesHeader series={series} onMatch={isAdmin ? () => setDrawer('match') : null}/>
            <PartsToolbar
                series={series}
                view={view}
                onView={setView}
                ignoredCount={ignored.items?.length ?? 0}
                onIgnored={() => setDrawer('ignored')}
                doublesCount={doubles.length}
                onlyDoubles={filtered}
                onDoubles={() => setOnlyDoubles(!filtered)}
                selection={isAdmin ? selection : null}
            />
            {parts.length === 0 && <Empty description="No volume or chapter in this series"/>}
            {view === LIST ? <PartList parts={shown} actions={partActions} selection={selection}/> : <CardGrid>
                {shown.map(part => <PartCard
                    key={part.id}
                    part={part}
                    repeated={labels.get(labelInFolder(part)).length > 1}
                    actions={partActions}
                    onSelect={selection.toggle}
                    selecting={selection.selecting}
                    selected={selection.keys.has(part.id)}
                />)}
            </CardGrid>}
        </>;
    }

    const folder = series && series.path !== series.title ? series.path : null;
    // On a phone the tags are next to the folder, when there is one
    const nextBelow = isMobile && folder === null;

    return <PageBody padding="16px 24px" footer={bar}>
        <title>{series?.title ?? 'Series'}</title>
        {series && isAdmin && <>
            <SeriesEditDrawer series={series} open={drawer === 'edit'} onClose={closeDrawer('edit')} onSaved={setSeries}/>
            <MatchDrawer
                title={series.title}
                currentId={series.match?.mangabaka_id}
                search={api.searchMetadata}
                match={id => api.matchSeries(series.id, id)}
                open={drawer === 'match'}
                onClose={closeDrawer('match')}
                onSaved={setSeries}
            />
            <RelinkSeriesDrawer
                series={series}
                open={drawer === 'relink'}
                onClose={closeDrawer('relink')}
                onSaved={({ library_id: libraryId, id }) => navigate(libraryPaths(libraryId).series(id), { replace: true })}
            />
            <IgnoredDrawer title="Ignored in this series" open={drawer === 'ignored'} onClose={closeDrawer('ignored')} ignored={ignored} onRestored={reload}/>
            <ChoiceDrawer
                title={edited.length > 0 && `Kind of ${nameItems('parts', edited)}`}
                label="Kind"
                options={KINDS}
                open={drawer === 'kind'}
                onClose={closeDrawer('kind')}
                save={kind => api.editSeveralParts(edited.map(part => part.id), { kind })}
                onSaved={() => {
                    selection.stop();
                    reload();
                }}
            />
        </>}
        {edited.length > 0 && isAdmin && <>
            <PartEditDrawer
                part={edited[0]}
                count={parts.length}
                open={drawer === 'part'}
                onClose={closeDrawer('part')}
                onSaved={setSeries}
            />
            <RelinkDrawer
                title={`Relink “${edited[0].label}”`}
                path={edited[0].path || edited[0].name}
                note="The file is gone from the disk. The chosen one gets the progress of every user and the corrections, then this one goes from the site."
                load={() => Promise.resolve(relinkTargets(edited[0], parts).map(({ id, label, path, name }) => ({ id, title: label, note: path || name })))}
                empty={NO_CANDIDATES}
                relink={target => api.relinkPart(edited[0].id, target)}
                open={drawer === 'relinkPart'}
                onClose={closeDrawer('relinkPart')}
                onSaved={setSeries}
            />
        </>}
        <BooksToolbar
            before={<Tooltip title="Library">
                <Button type="text" icon={<ArrowLeftOutlined/>} onClick={toLibrary} aria-label="Back to the library"/>
            </Tooltip>}
            // On a phone it takes the lines it needs, instead of being cut
            title={<span style={{ whiteSpace: isMobile ? 'normal' : undefined }}>{series?.title ?? 'Series'}</span>}
            tags={series && <>
                <SeriesNewVolumes series={series}/>
                {!nextBelow && series.releases && <SeriesNextVolume releases={series.releases}/>}
            </>}
            subtitle={folder}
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
                {isAdmin && !isMobile && <Button icon={<EditOutlined/>} onClick={() => setDrawer('edit')}>Edit</Button>}
                {isAdmin && <Dropdown menu={{ items: menu }} trigger={['click']} placement="bottomRight">
                    <Button icon={<MoreOutlined/>} aria-label="More actions"/>
                </Dropdown>}
            </>}
        >
            {/* No room next to the title */}
            {nextBelow && series?.releases?.upcoming_volumes.length > 0 && <SeriesNextVolume releases={series.releases}/>}
        </BooksToolbar>
        {content}
    </PageBody>;
}
