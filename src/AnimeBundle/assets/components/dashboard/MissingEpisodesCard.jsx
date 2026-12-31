import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { countEpisodes, downloadMissing, hasWork } from "@AnimeBundle/components/dashboard/missingDownloads";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { describeDownloadResult } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { ANIME_STATUS_CATALOG } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { firstRanges, MISSING_REASON_CATALOG, notFoundText } from "@AnimeBundle/components/season-folders/MissingEpisodes";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import useSelection from "@CoreBundle/components/selection/useSelection";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { formatCount } from "@CoreBundle/format-utils";
import { DownloadOutlined, ExclamationCircleFilled } from "@ant-design/icons";
import { Alert, App, Button, Checkbox, Flex, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noMargin = { marginInlineEnd: 0 };

// The reasons that count as missing, for the filter
const REASONS = ["never_downloaded", "failed", "cancelled", "file_missing"];

/**
 * Why an episode of the page was not queued. The text of a redownload says that it was
 *
 * @param {DownloadRequestRow} row
 */
const outcomeText = row => row.outcome === "redownload" ? "Left out, its file would be replaced" : describeDownloadResult(row).content;

/**
 * What "Download" does with the selected anime, asked before it starts
 *
 * @param {ReturnType<typeof countEpisodes>} counts
 * @param {(again: boolean) => void} onAgainChange also the episodes whose file is gone
 */
function DownloadQuestion({ counts, onAgainChange }) {
    return (
        <Flex vertical gap={12}>
            {counts.neverDownloaded > 0 && (
                <div>
                    {formatCount(counts.neverDownloaded, "episode")} never downloaded: looked for on the provider page of each
                    anime. No file is replaced.
                    {counts.notOut > 0 && ` ${counts.notOut.toLocaleString()} more may not be out yet: the ones on the page are taken too.`}
                </div>
            )}
            {counts.retried > 0 && <div>{formatCount(counts.retried, "episode")} with a failed or cancelled download: queued again.</div>}
            {counts.gone > 0 && (
                <Checkbox onChange={event => onAgainChange(event.target.checked)}>
                    Also download again the {formatCount(counts.gone, "episode")} whose file is gone
                    <Text type="secondary" style={{ display: "block", fontSize: 12 }}>
                        A file that was only moved or renamed can be linked again in the Library check, without a download.
                    </Text>
                </Checkbox>
            )}
            <Text type="secondary">
                One anime at a time: keep this page open until the end. The downloads then go on by themselves.
            </Text>
        </Flex>
    );
}

/**
 * The missing episodes, one row for each anime with a season folder: the anime that the "Not on disk" filter of the season
 * folders table finds, but each with its own episodes only when several share the folder. A row opens the detail of its
 * season folder.
 *
 * "Download" acts on the selected rows, one anime at a time (downloadMissing): the episodes never downloaded, the failed
 * and the cancelled downloads, and only when the confirmation is ticked the ones whose file is gone. What cannot be done
 * is listed at the end, and stays selected. It is off while the library cannot be read, or while an operation waits for its
 * recovery: every download would be refused.
 *
 * The rows load when the page opens, with the button of the card, after a change made from a detail and at the end of a
 * run. Not at every live update of the downloads: each time the disk would be read again.
 *
 * @param {boolean} operationPending a season folder operation waits for its recovery (the page shows its banner)
 */
export default function MissingEpisodesCard({ operationPending }) {
    const api = useBackendApi();
    const { modal } = App.useApp();
    const isMobile = useIsMobile();
    const { openDetail, libraryVersion, downloadsVersion, notifyDownloadsChanged, requestPendingCheck } = useDetailDrawer();
    // The table reads which columns are hidden once, when it mounts: useIsMobile does not know the screen yet then
    const [onPhone] = React.useState(() => window.innerWidth < 576);
    const [wideScreen] = React.useState(() => window.innerWidth >= 1600);

    // {tracker, disk_read, rows}, null until the first answer
    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [loading, setLoading] = React.useState(true);
    const sequence = React.useRef(0);
    const load = React.useCallback(() => {
        const id = ++sequence.current;
        const ifLatest = apply => value => id === sequence.current && apply(value);
        setLoading(true);
        api.dashboard().missingEpisodes()
            .then(ifLatest(res => {
                setData(res.data);
                setError(null);
            }), ifLatest(err => setError(errorDetail(err))))
            .finally(ifLatest(() => setLoading(false)));
    }, [api]);
    React.useEffect(load, [load, libraryVersion, downloadsVersion]);

    const rows = React.useMemo(() => (data?.rows ?? []).map(row => ({
        ...row,
        name: row.title ?? `${TRACKER_CATALOG[data.tracker].label} #${row.id} (not in list)`,
        reason_keys: row.reasons.map(({ reason }) => reason),
    })), [data]);
    const selection = useSelection(rows, { ready: data !== null });
    const { run, dialog } = useBulkAction();

    const download = () => {
        const { items } = selection;
        const counts = countEpisodes(items);
        let again = false;
        const question = () => {
            const total = counts.neverDownloaded + counts.retried + (again ? counts.gone : 0);
            return { title: `Download ${formatCount(total, "episode")}?`, okButtonProps: { disabled: total === 0 } };
        };
        const confirmation = modal.confirm({
            ...question(),
            icon: <ExclamationCircleFilled />,
            width: 520,
            content: <DownloadQuestion
                counts={counts}
                onAgainChange={checked => {
                    again = checked;
                    confirmation.update(question());
                }}
            />,
            okText: "Download",
            onOk: () => run({
                items: items.filter(row => hasWork(row, again)),
                atOnce: 1,
                task: row => downloadMissing(api, data.tracker, row.id, {
                    again,
                    notFoundText,
                    outcomeText,
                }),
                noun: "title",
                past: "fully queued",
                doing: count => `Queueing the missing episodes of ${count.toLocaleString()} anime`,
                nameOf: row => row.name,
                onFinish: ({ done, left }) => {
                    selection.finish(done.map(row => row.id));
                    notifyDownloadsChanged();
                    if (left.length > 0) {
                        // Refused perhaps by an operation that waits for its recovery
                        requestPendingCheck();
                    }
                },
            }),
        });
    };

    const columns = [
        {
            title: "Anime",
            dataIndex: "name",
            sorter: true,
            defaultSortOrder: "ascend",
            filterType: "text",
            render: onPhone ? (name, row) => (
                <>
                    <div>{name}</div>
                    {row.status && <CatalogTag catalog={ANIME_STATUS_CATALOG} value={row.status} style={noMargin} />}
                </>
            ) : undefined,
        },
        {
            title: "Status",
            dataIndex: "status",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: ANIME_STATUS_CATALOG,
            hidden: onPhone,
        },
        {
            title: "Missing",
            dataIndex: "count",
            align: "center",
            sorter: true,
            filterType: "number",
            // Half of a smaller screen is for the titles: the episodes are in the next column anyway
            hidden: !wideScreen,
        },
        {
            title: "Episodes",
            dataIndex: "reason_keys",
            filterType: "tags",
            tagCatalog: MISSING_REASON_CATALOG,
            filters: REASONS.map(value => ({ value, text: MISSING_REASON_CATALOG[value].text })),
            render: (_, row) => row.reasons.map(({ reason, episodes }) => (
                <div key={reason}>
                    <CatalogTag catalog={MISSING_REASON_CATALOG} value={reason} /> {firstRanges(episodes)}
                </div>
            )),
        },
    ];

    let alert = null;
    if (error !== null) {
        alert = <Alert
            type="error"
            showIcon
            title={rows.length > 0 ? "The missing episodes could not be loaded: these are the previous ones" : "The missing episodes could not be loaded"}
            description={error}
            action={<Button size="small" onClick={load}>Try again</Button>}
        />;
    } else if (data?.disk_read === false) {
        alert = <Alert
            type="warning"
            showIcon
            title="The library could not be read"
            description={'This comes from the downloads only: files that are gone, or added by hand, are not seen. "Download" is back when the library is.'}
        />;
    }

    return (
        <div style={{ minWidth: 0 }}>
            <LocalTable
                title="Missing episodes"
                subtitle="Season folders without some of their episodes"
                columns={columns}
                dataSource={rows}
                loading={loading}
                alert={alert}
                emptyText={data?.rows.length === 0 ? "No missing episodes" : undefined}
                // The names go to a new line instead of making the table wider than the card
                scroll={{ x: true }}
                onReload={load}
                onRow={row => ({
                    onClick: () => openDetail({ type: "season_folder", tracker: data.tracker, id: row.id }),
                    style: { cursor: "pointer" },
                })}
                rowSelection={{
                    selectedRowKeys: [...selection.keys],
                    onChange: selection.replace,
                    getCheckboxProps: row => ({ "aria-label": `Select ${row.name}` }),
                }}
                bottomBar={shown => {
                    const hidden = selection.count - shown.filter(row => selection.keys.has(row.id)).length;
                    return selection.selecting && <SelectionBar
                        label={`${selection.count.toLocaleString()} selected`}
                        note={hidden > 0 && `${hidden.toLocaleString()} hidden by the filters`}
                        actions={[{
                            key: "download",
                            label: "Download",
                            // Without it the bar has room for the count on a phone
                            icon: isMobile ? null : <DownloadOutlined />,
                            primary: true,
                            onClick: download,
                            disabledReason: (operationPending && "A season folder operation waits for its recovery")
                                || (data?.disk_read === false && "The library could not be read")
                                || null,
                        }]}
                        onSelectAll={() => selection.add(shown.map(row => row.id))}
                        allSelected={shown.length > 0 && shown.every(row => selection.keys.has(row.id))}
                        onClear={selection.clear}
                        onCancel={selection.stop}
                        compact={isMobile}
                        ariaLabel="Selected anime"
                    />;
                }}
            />
            {dialog}
        </div>
    );
}
