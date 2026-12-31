import usePageGap from "@CoreBundle/components/layout/usePageGap";
import PageBody from "@CoreBundle/components/layout/PageBody";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { PendingOperationBanner, usePendingOperation } from "@AnimeBundle/components/season-folders/pendingOperation";
import { useSeasonFolderDialog } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import {
    LIBRARY_CHECK_STATUS_CATALOG,
    libraryCheckClassConfig,
    libraryCheckClasses,
    REMOVED_ACTION_CATALOG,
} from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import RelinkDrawer from "@AnimeBundle/components/library-check/RelinkDrawer";
import RemovedActionDrawer from "@AnimeBundle/components/library-check/RemovedActionDrawer";
import {
    LibraryCheckSeriesBody,
    LibraryCheckSeriesExtra,
    LibraryCheckSeriesHeader,
} from "@AnimeBundle/components/library-check/LibraryCheckSeriesPanel";
import {
    hasOtherNotes,
    hasUnownedFiles,
    needsAttention,
    NOTES_FILTER,
    seriesMatches,
    UNOWNED_FILES_FILTER,
} from "@AnimeBundle/components/library-check/seriesFilter";
import { formatDateTimeFromIso, formatDuration } from "@CoreBundle/format-utils";
import { CheckOutlined, FileSearchOutlined, ReloadOutlined, SearchOutlined } from "@ant-design/icons";
import {
    Alert,
    Button,
    Card,
    Collapse,
    Descriptions,
    Empty,
    Flex,
    Input,
    Result,
    Select,
    Space,
    Tag,
    Tooltip,
    Typography,
} from "antd";
import React from "react";

const { Text } = Typography;

/**
 * When and how much the check read. A report that stopped early (status not "ok") read nothing worth showing.
 */
function RunInfo({ report }) {
    const items = [
        { key: "checked_at", label: "Checked at", children: formatDateTimeFromIso(report.checked_at, "-") },
    ];
    if (report.status === "ok") {
        items.push(
            { key: "duration", label: "Duration", children: formatDuration(report.duration_ms) },
            { key: "folders", label: "Folders read", children: report.library?.folders ?? "-" },
            { key: "files", label: "Files read", children: report.library?.files ?? "-" },
            {
                key: "unowned",
                label: <Tooltip title="Video files anywhere in the library (temp folder included) that no download record points to">Videos without a record</Tooltip>,
                children: report.library?.unowned_videos ?? "-",
            },
            { key: "downloads", label: "Downloads examined", children: report.downloads ?? "-" },
            { key: "series", label: "Series examined", children: report.series_total ?? "-" },
        );
    }
    return <Descriptions size="small" column={{ lg: 4, xl: 4, xxl: 7, xxxl: 7 }} items={items} />;
}

/**
 * Why the check stopped before checking anything, with the way out. For a season folder operation waiting for its
 * recovery, the banner of the page shows it and runs the recovery, after which the check runs again.
 */
function StatusAlert({ report }) {
    const config = LIBRARY_CHECK_STATUS_CATALOG[report.status] ?? { type: "error", title: `The check stopped (${report.status})` };
    return (
        <Alert
            type={config.type}
            showIcon
            title={config.title}
            description={
                <>
                    {report.message && <div>{report.message}</div>}
                    {report.status === "operation_pending" && (
                        <div>
                            The banner above shows the interrupted operation: "Run recovery" completes or undoes it,
                            then the check runs again.
                        </div>
                    )}
                    {report.status === "library_unreachable" && (
                        <div>Nothing was checked: run the check again once the library is reachable.</div>
                    )}
                </>
            }
        />
    );
}

/**
 * One tag per class with its number of records, colored by severity (grey when zero), its meaning in the tooltip.
 * A tag with records toggles the class in the series filter.
 */
function ClassCounters({ counts, selected, onToggle }) {
    return (
        <Space wrap size={[6, 6]}>
            {libraryCheckClasses(counts).map(cls => {
                const config = libraryCheckClassConfig(cls);
                const count = counts?.[cls] ?? 0;
                const active = selected.includes(cls);
                const tooltip = (
                    <>
                        {config.description && <div>{config.description}</div>}
                        {count > 0 && <div>{active ? "Click to remove this class from the filter." : "Click to filter the series by this class."}</div>}
                    </>
                );
                return (
                    <Tooltip key={cls} title={tooltip}>
                        <Tag
                            color={count > 0 ? config.color : "default"}
                            variant={active ? "solid" : undefined}
                            icon={active ? <CheckOutlined /> : undefined}
                            style={{
                                marginInlineEnd: 0,
                                cursor: count > 0 ? "pointer" : "default",
                                opacity: count > 0 ? 1 : 0.5,
                            }}
                            onClick={count > 0 ? () => onToggle(cls) : undefined}
                        >
                            {config.text}: {count}
                        </Tag>
                    </Tooltip>
                );
            })}
        </Space>
    );
}

function EverythingAligned() {
    return (
        <Result
            status="success"
            title="Everything is aligned"
            subTitle="Every download record examined matches its file on disk and its season folder."
        />
    );
}

/**
 * The report of a check that ran ("ok"): the counters, the filters and one collapsible panel per series
 */
function ReportContent({ report, stale, onRun, running, onOpenDownload, seasonFolderDialog, onFix }) {
    const gap = usePageGap(16);
    const [classFilter, setClassFilter] = React.useState([]);
    const [search, setSearch] = React.useState("");
    const [activeKeys, setActiveKeys] = React.useState([]);

    const allSeries = report.series ?? [];
    const normalizedSearch = search.trim().toLowerCase();
    const visible = React.useMemo(
        () => allSeries.filter(series => seriesMatches(series, classFilter, normalizedSearch)),
        [allSeries, classFilter, normalizedSearch]
    );
    const recordsWithIssues = allSeries.reduce((sum, series) => sum + (series.records?.length ?? 0), 0);
    const seriesToCheck = allSeries.filter(needsAttention).length;
    const seriesWithNotes = allSeries.filter(hasOtherNotes).length;
    const seriesWithFiles = allSeries.filter(hasUnownedFiles).length;
    const seriesWithOnlyFiles = allSeries.length - seriesToCheck;
    const filtered = classFilter.length > 0 || normalizedSearch !== "";

    const toggleClass = React.useCallback(cls => setClassFilter(current => current.includes(cls)
        ? current.filter(value => value !== cls)
        : [...current, cls]), []);

    const filterOptions = [
        ...libraryCheckClasses(report.counts).map(cls => ({
            value: cls,
            label: `${libraryCheckClassConfig(cls).text} (${report.counts?.[cls] ?? 0})`,
            disabled: (report.counts?.[cls] ?? 0) === 0 && !classFilter.includes(cls),
        })),
        { value: NOTES_FILTER, label: `Informative notes (${seriesWithNotes} series)`, disabled: seriesWithNotes === 0 },
        { value: UNOWNED_FILES_FILTER, label: `Files without a record (${seriesWithFiles} series)`, disabled: seriesWithFiles === 0 },
    ];

    const items = visible.map(series => ({
        key: series.key,
        label: <LibraryCheckSeriesHeader series={series} />,
        extra: <LibraryCheckSeriesExtra series={series} />,
        children: (
            <LibraryCheckSeriesBody
                series={series}
                onOpenDownload={onOpenDownload}
                seasonFolderDialog={seasonFolderDialog}
                onFix={onFix}
            />
        ),
    }));

    return (
        <Flex vertical gap={gap}>
            {stale && (
                <Alert
                    type="warning"
                    showIcon
                    title="This report may be out of date"
                    description={stale}
                    action={
                        <Button size="small" icon={<ReloadOutlined />} loading={running} onClick={onRun}>
                            Run check again
                        </Button>
                    }
                />
            )}

            <Card size="small" title="Records per class">
                <Space orientation="vertical" size={8} style={{ width: "100%" }}>
                    <ClassCounters counts={report.counts} selected={classFilter} onToggle={toggleClass} />
                    <Text type="secondary">
                        {seriesToCheck === 0
                            ? "No series has a record with an issue or a note."
                            : `${recordsWithIssues} record(s) with issues in ${seriesToCheck} series`
                            + (seriesWithNotes > 0 ? `; ${seriesWithNotes} series with informative notes` : "")
                            + ". A record can have more than one class."}
                        {seriesWithOnlyFiles > 0 && ` ${seriesWithOnlyFiles} more series only have video files without a record: the filter "Files without a record" lists them.`}
                    </Text>
                </Space>
            </Card>

            {allSeries.length === 0 ? <EverythingAligned /> : (
                <>
                    <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
                        <Select
                            mode="multiple"
                            allowClear
                            placeholder="Filter by class"
                            value={classFilter}
                            onChange={setClassFilter}
                            options={filterOptions}
                            maxTagCount="responsive"
                            style={{ minWidth: 260, flex: "1 1 260px", maxWidth: 520 }}
                        />
                        <Input
                            allowClear
                            prefix={<SearchOutlined />}
                            placeholder="Search title or folder"
                            value={search}
                            onChange={event => setSearch(event.target.value)}
                            style={{ flex: "1 1 220px", maxWidth: 360 }}
                        />
                        <Button size="small" onClick={() => setActiveKeys(visible.map(series => series.key))} disabled={visible.length === 0}>
                            Expand all
                        </Button>
                        <Button size="small" onClick={() => setActiveKeys([])} disabled={activeKeys.length === 0}>
                            Collapse all
                        </Button>
                        <Text type="secondary">
                            {filtered
                                ? `${visible.length} of ${allSeries.length} series`
                                : `${visible.length} series`}
                        </Text>
                    </div>

                    {visible.length === 0 ? (
                        filtered
                            ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={classFilter.length === 0 && seriesWithOnlyFiles > 0
                                ? 'No series matches the search. The ones that only have files without a record are listed by their filter.'
                                : "No series matches the filters."} />
                            : <EverythingAligned />
                    ) : (
                        <Collapse
                            items={items}
                            activeKey={activeKeys}
                            onChange={keys => setActiveKeys(Array.isArray(keys) ? keys : [keys])}
                        />
                    )}
                </>
            )}
        </Flex>
    );
}

/**
 * Library check: compares the download records with the files on disk and reports, series by series, what does not
 * match and why. The check itself is read-only; the fixes of each series change records only after a preview and a
 * confirmation.
 *
 * - Nothing runs on load: "Run check" walks the whole library (GET /library-check), the report stays on the page
 *   until the next run. A failed request is shown inline, with the server reason (403 for non-admins).
 * - A report that stopped early (library unreachable, a season folder operation waiting for its recovery) shows only
 *   the reason; for a pending operation it points to the recovery banner on top of the page.
 * - The recovery banner (usePendingOperation) is checked when the page opens, after every library change and when an
 *   operation fails; "Run recovery" runs the recovery, and once it succeeded the check runs again by itself when a
 *   report is shown (a page where the check never ran stays as it is).
 * - Otherwise: when it ran and what it read, one counter per class (records per class, colored by severity, the
 *   meaning in the tooltip; clicking one filters the series), "Everything is aligned" when no series is listed, and
 *   one collapsible panel per series (all closed), filtered by class and by a search on title and folder. A series
 *   whose only news is video files without a record is listed only by its own filter (see seriesFilter.js).
 * - Each panel explains why the series is listed (every class with its meaning), the fixes offered for it, the folder
 *   and offset that would relink missing files, the season folder that explains the files with an "Open season
 *   folder" button (the normal drawer pre-filled with it, after looking the season folder up, so it opens in create or
 *   edit mode as the anime is now), the informative notes, and a table of the records with issues (see
 *   LibraryCheckRecordsTable), whose ids open the download detail in the detail drawer.
 * - The fixes open a drawer at page level, built again for each opening from the series as the report shows it:
 *   "Relink..." (RelinkDrawer: point records to files found on disk or picked by hand; its result offers the season
 *   folder that fits now), "Mark as removed...", "Unmark..." and "Redownload..." (RemovedActionDrawer: the "removed"
 *   mark of downloads whose file is gone on purpose). Each one shows the server preview of exactly what it does, asks
 *   for a confirmation with a summary, executes that preview only, and shows the result.
 * - After a season folder is applied from here or from a detail (any library change after the report: the
 *   libraryVersion of the detail drawer, read when the check started, differs), or after a fix, the report may be out of
 *   date: a warning says why and asks to run the check again. Nothing runs again by itself, except after a recovery.
 */
export default function LibraryCheckPage() {
    const gap = usePageGap(16);
    const api = useBackendApi();

    const [report, setReport] = React.useState(null);
    const [running, setRunning] = React.useState(false);
    const [error, setError] = React.useState(null);
    // Why the report shown may be out of date, null when it is not
    const [stale, setStale] = React.useState(null);
    const { openDetail, libraryVersion, notifyLibraryChanged } = useDetailDrawer();
    // The libraryVersion when the report shown was received: any later library change makes it out of date
    const [reportVersion, setReportVersion] = React.useState(null);
    const libraryVersionRef = React.useRef(libraryVersion);
    libraryVersionRef.current = libraryVersion;

    const markFailed = React.useCallback(() => setStale(
        "A season folder operation failed after this check: some files may have moved, or the operation waits for its recovery. Run the check again to see the library as it is now."
    ), []);

    // The fix drawer: {key, kind: 'relink'|'mark'|'unmark'|'redownload', series}; a new key builds a new drawer, so
    // each opening starts from the series as the report shows it
    const [fix, setFix] = React.useState(null);
    const [fixOpen, setFixOpen] = React.useState(false);
    const fixSequence = React.useRef(0);
    const openFix = React.useCallback((kind, series) => {
        setFix({ key: ++fixSequence.current, kind, series });
        setFixOpen(true);
    }, []);
    const markRelinked = React.useCallback(() => setStale(
        "Downloads were relinked after this check: their folders and files changed. Run the check again to see the library as it is now."
    ), []);
    const markRelinkFailed = React.useCallback(() => setStale(
        "A relink failed after this check, or found the library changed. Run the check again to see the library as it is now."
    ), []);
    const removedAction = fix && fix.kind !== "relink" ? REMOVED_ACTION_CATALOG[fix.kind] : null;
    const markRemovedApplied = React.useCallback(() => setStale(removedAction?.staleText ?? null), [removedAction]);
    const markRemovedFailed = React.useCallback(() => setStale(removedAction?.failedText ?? null), [removedAction]);

    // The recovery banner: after a successful recovery the check runs again by itself, only when a report is shown
    // (nothing runs by itself on a page where the user never ran the check). The run waits for the render that follows
    // the library change of the recovery, so it reads the new libraryVersion
    const runRef = React.useRef(null);
    const reportRef = React.useRef(report);
    reportRef.current = report;
    const [rerunRequest, setRerunRequest] = React.useState(0);
    const pendingOperation = usePendingOperation({
        onRecovered: () => {
            if (reportRef.current) {
                setRerunRequest(request => request + 1);
            }
        },
    });
    const reloadPending = pendingOperation.reload;
    React.useEffect(() => {
        if (rerunRequest > 0) {
            runRef.current?.();
        }
    }, [rerunRequest]);

    const run = React.useCallback(() => {
        // The libraryVersion when the check starts: a library change while it runs leaves the report out of date
        const startVersion = libraryVersionRef.current;
        setRunning(true);
        setError(null);
        api.libraryCheck()
            .run()
            // Two handlers, not then/catch: an exception while showing the report must not be reported as a failure
            .then(res => {
                setReport(res.data);
                setStale(null);
                setReportVersion(startVersion);
                if (res.data.status === "operation_pending") {
                    // The banner shows the operation the check stopped for
                    reloadPending();
                }
            }, err => setError(errorDetail(err, "The check could not be run.")))
            .finally(() => setRunning(false));
    }, [api, reloadPending]);
    runRef.current = run;
    const onSeasonFolderFailed = React.useCallback(() => {
        markFailed();
        reloadPending();
    }, [markFailed, reloadPending]);
    // A season folder change counts as a library change: the report becomes out of date (see staleText)
    const seasonFolderDialog = useSeasonFolderDialog({ onApplied: notifyLibraryChanged, onFailed: onSeasonFolderFailed });

    const staleText = stale ?? (report && reportVersion !== null && reportVersion !== libraryVersion
        ? "A season folder was changed after this check: files and records may have moved. Run the check again to see the library as it is now."
        : null);

    const openDownload = React.useCallback(id => openDetail({ type: "download", id }), [openDetail]);

    return (
        <PageBody>
            {/* At page level, never inside a panel or a row: clicks in the dialogs would bubble (React portals) */}
            {seasonFolderDialog.dialog}
            {fix?.kind === "relink" && (
                <RelinkDrawer
                    key={fix.key}
                    open={fixOpen}
                    setOpen={setFixOpen}
                    series={fix.series}
                    libraries={report?.libraries ?? ["series"]}
                    seasonFolderDialog={seasonFolderDialog}
                    onApplied={markRelinked}
                    onFailed={markRelinkFailed}
                />
            )}
            {removedAction && (
                <RemovedActionDrawer
                    key={fix.key}
                    open={fixOpen}
                    setOpen={setFixOpen}
                    series={fix.series}
                    action={fix.kind}
                    onApplied={markRemovedApplied}
                    onFailed={markRemovedFailed}
                />
            )}

            <PendingOperationBanner pendingOperation={pendingOperation} />

            <Flex vertical gap={gap}>
                <Card
                    title={<span><FileSearchOutlined /> Library check</span>}
                    extra={
                        <Button type="primary" icon={<FileSearchOutlined />} loading={running} onClick={run}>
                            Run check
                        </Button>
                    }
                >
                    <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                        <Text type="secondary">
                            Compares the download records with the files on disk. The check is read-only; the fixes of
                            each series (Relink, Mark as removed, Unmark, Redownload) show a preview first and change
                            nothing until you confirm.
                        </Text>
                        {report
                            ? <RunInfo report={report} />
                            : (
                                <Text type="secondary">
                                    Nothing has been checked yet: press "Run check". It reads every folder of the
                                    library, so it may take a few seconds.
                                </Text>
                            )}
                    </Space>
                </Card>

                {error && (
                    <Alert
                        type="error"
                        showIcon
                        closable={{ onClose: () => setError(null) }}
                        title="The check could not be run"
                        description={report ? `${error} The report below is the previous one.` : error}
                    />
                )}

                {report && report.status !== "ok" && <StatusAlert report={report} />}

                {report && report.status === "ok" && (
                    <ReportContent
                        report={report}
                        stale={staleText}
                        onRun={run}
                        running={running}
                        onOpenDownload={openDownload}
                        seasonFolderDialog={seasonFolderDialog}
                        onFix={openFix}
                    />
                )}
            </Flex>
        </PageBody>
    );
}
