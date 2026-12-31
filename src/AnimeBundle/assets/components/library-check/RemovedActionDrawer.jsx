import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import {
    describeDownloadResult,
    DOWNLOAD_FILE_STATUS_CATALOG,
    DOWNLOAD_REMOVED_TAG,
} from "@AnimeBundle/components/downloads/downloadCatalogs";
import {
    IssueLines,
    ReorganizationDrawer,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    recordHasClass,
    REMOVED_ACTION_CATALOG,
    removedActionRecords,
} from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import {
    breakAll,
    countRowIssues,
    FixPreviewHeader,
    NotSelected,
    planRowsById,
    small,
    StateTag,
    Updating,
} from "@AnimeBundle/components/library-check/libraryFixShared";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { FolderOutlined, MinusCircleOutlined } from "@ant-design/icons";
import { Alert, Button, Divider, Space, Table, Tag, Tooltip, Typography, theme } from "antd";
import { libraryPath } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text } = Typography;

/**
 * What happens to an eligible row, per action
 */
const ELIGIBLE_TEXT = {
    mark: { tag: "Marked as removed", tooltip: "The mark is set now. The state does not change and nothing is deleted from disk." },
    unmark: { tag: "Mark cleared", tooltip: "The mark is cleared. The state does not change and nothing is downloaded." },
    redownload: { tag: "Queued again", tooltip: "The download is queued again, into its old folder with its old name. The mark stays until it completes." },
};

// Message type of a download outcome → Text type
const OUTCOME_TEXT_TYPE = { success: "success", warning: "warning", error: "danger" };

/**
 * The ids of a list of rows, "#1, #2, #3", with at most `max` listed
 */
function listIds(rows, max = 20) {
    const ids = rows.slice(0, max).map(row => `#${row.download_id}`).join(", ");
    return rows.length > max ? `${ids} and ${rows.length - max} more` : ids;
}

/**
 * How many eligible rows have a warning with the given code
 */
function countWarning(rows, code) {
    return rows.filter(row => (row.warnings ?? []).some(warning => warning.code === code)).length;
}

/**
 * What the action does, for the confirmation: which downloads change, which are excluded, and the warnings that
 * matter (retries stopped, redownloads that may fail, folders created again)
 */
function RemovedConfirmSummary({ plan }) {
    const rows = plan.rows ?? [];
    const eligible = rows.filter(row => row.eligible);
    const excluded = rows.length - eligible.length;
    const warnings = countRowIssues(plan, "warnings");

    let lines;
    switch (plan.action) {
        case "mark": {
            const retries = countWarning(eligible, "retry_pending");
            lines = (
                <>
                    <Text>{eligible.length} download(s) are marked as removed: {listIds(eligible)}.</Text>
                    <Text>
                        Their state does not change and nothing is deleted from disk; the same episodes are not
                        downloaded again by themselves.
                    </Text>
                    {retries > 0 && <Text type="warning">{retries} pending automatic retry(ies) are stopped.</Text>}
                </>
            );
            break;
        }
        case "unmark":
            lines = (
                <>
                    <Text>{eligible.length} download(s) lose the removed mark: {listIds(eligible)}.</Text>
                    <Text>
                        Nothing is downloaded and nothing changes on disk; a file still missing is reported as missing
                        again by the next check.
                    </Text>
                </>
            );
            break;
        case "redownload": {
            const mayFail = countWarning(eligible, "may_fail");
            const folders = countWarning(eligible, "folder_missing");
            lines = (
                <>
                    <Text>{eligible.length} download(s) are queued again: {listIds(eligible)}.</Text>
                    <Text>
                        Each file is downloaded into its old folder with its old name. The removed mark stays until the
                        download completes.
                    </Text>
                    {mayFail > 0 && (
                        <Text type="warning">{mayFail} may fail: the provider page of old episodes may be gone.</Text>
                    )}
                    {folders > 0 && (
                        <Text type="warning">{folders} folder(s) do not exist: they are created again at the old path.</Text>
                    )}
                </>
            );
            break;
        }
        default:
            lines = <Text>{eligible.length} download(s) change: {listIds(eligible)}.</Text>;
    }

    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            {lines}
            {excluded > 0 && (
                <Text type="secondary">
                    {excluded} selected download(s) are excluded and stay as they are (the reason is in the preview).
                </Text>
            )}
            {warnings > 0 && <Text type="warning">{warnings} warning(s): check them in the preview.</Text>}
        </Space>
    );
}

const isMoved = record => recordHasClass(record, ["moved"]);

const renderRemovedConfirm = plan => <RemovedConfirmSummary plan={plan} />;

/**
 * The "removed" mark of a row before → after the action
 */
function RemovedMarkChange({ action, removedAt, eligible }) {
    const before = removedAt
        ? <Text>{formatDateTimeFromIso(removedAt)}</Text>
        : <Text type="secondary">Not marked</Text>;
    if (!eligible) {
        return before;
    }
    switch (action) {
        case "mark":
            return <>{before} → <Text mark>marked now</Text></>;
        case "unmark":
            return <>{before} → <Text mark>cleared</Text></>;
        case "redownload":
            return <>{before}<div><Text type="secondary" style={small}>Kept until the download completes</Text></div></>;
        default:
            return before;
    }
}

/**
 * What the action did: the downloads changed and, for a redownload, the outcome of each retry
 */
function RemovedResult({ action, result }) {
    const config = REMOVED_ACTION_CATALOG[action];
    const applied = result.applied ?? [];
    const results = result.results ?? [];
    return (
        <Space orientation="vertical" size={16} style={{ width: "100%" }}>
            {applied.length > 0 ? (
                <Alert
                    type="success"
                    showIcon
                    title={`${applied.length} download(s) ${config.doneText}`}
                    description={
                        <>
                            <div style={breakAll}>{applied.map(id => `#${id}`).join(", ")}</div>
                            <div>The report of the page is out of date: run the check again to see the library as it is now.</div>
                            {action === "redownload" && (
                                <div>
                                    The downloads run in the background (the Downloads page shows them); the removed mark
                                    disappears when each one completes.
                                </div>
                            )}
                        </>
                    }
                />
            ) : (
                <Alert type="warning" showIcon title="Nothing was changed" description="The server applied the action to no download." />
            )}
            {results.length > 0 && (
                <Table
                    size="small"
                    rowKey="download_id"
                    dataSource={results}
                    pagination={results.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
                    columns={[
                        { title: "Download", dataIndex: "download_id", width: 110, render: id => <Text strong>#{id}</Text> },
                        {
                            title: "Outcome",
                            key: "outcome",
                            render: (_, row) => {
                                const { type, content } = describeDownloadResult(row);
                                return <Text type={OUTCOME_TEXT_TYPE[type]}>{content}</Text>;
                            },
                        },
                    ]}
                />
            )}
        </Space>
    );
}

/**
 * Mark as removed, Unmark or Redownload some records of one series. The "removed" mark (removed_at) says that the file
 * of a download is gone on purpose: the download keeps its state, it is not reported as missing and the same episode
 * is not downloaded again by itself; Redownload queues it again (the mark disappears when it completes), Unmark clears
 * the mark.
 *
 * - One row per record of the series the action is offered for (mark: file or folder missing, or completed and moved;
 *   unmark and redownload: marked as removed). All are ticked when the drawer opens, except the moved ones: a file that
 *   could be theirs was found, so Relink is their usual fix, as a warning says.
 * - The ticked ids are previewed by the server (debounced, a late answer never replaces a newer one), merged into the
 *   same table: the record as it is now, its mark before → after, eligible (what happens) or the reason why it is
 *   excluded, and its warnings; the counters and the global errors on top. Excluded rows stay ticked: the server
 *   applies the action to the eligible ones only.
 * - The action button is enabled only when the preview shown is the one of the current selection and can be applied;
 *   it asks for a confirmation with the summary, then executes exactly that preview (its fingerprint). A 409 replaces
 *   the preview with the server's new one and shows why.
 * - Afterwards the drawer shows the result (for a redownload, the outcome of each retry).
 *
 * The props are read when the drawer is built: the page builds a new one (a new key) for each opening.
 *
 * @param {LibraryCheckSeries} series the series as the report shows it
 * @param {'mark'|'unmark'|'redownload'} action
 * @param {() => void} [onApplied] after a successful execution (the report is out of date)
 * @param {() => void} [onFailed] after a failed or refused execution
 */
export default function RemovedActionDrawer({ open, setOpen, series, action, onApplied, onFailed }) {
    const api = useBackendApi();
    const { token } = theme.useToken();
    const config = REMOVED_ACTION_CATALOG[action];

    const records = React.useMemo(() => removedActionRecords(series, action), [series, action]);
    const [ticked, setTicked] = React.useState(() => records.filter(record => !isMoved(record)).map(record => record.id));
    // What the action did, once applied
    const [result, setResult] = React.useState(null);

    // Body of the preview and of the execution: the action and the ticked ids, sorted; null while nothing is ticked
    const request = React.useMemo(() => {
        if (!open || result !== null) {
            return null;
        }
        const ids = records.map(record => record.id).filter(id => ticked.includes(id)).sort((a, b) => a - b);
        return ids.length > 0 ? { action, ids } : null;
    }, [open, result, records, ticked, action]);

    const fetchPreview = React.useCallback(data => api.libraryCheck().removedPreview(data), [api]);
    const preview = useReorganizationPreview(request, `removed:${action}:${series.key}`, fetchPreview);

    const execute = React.useCallback(body => api
        .withLoadingMessage({
            key: "library-check-removed-loader",
            loadingContent: config.loadingContent,
            successContent: config.successContent,
            duration: 5,
        })
        .libraryCheck()
        .removed(body), [api, config]);

    const { apply, applying, applyError, clearApplyError } = useReorganizationApply(preview, execute, {
        confirmTitle: config.confirmTitle,
        confirmContent: renderRemovedConfirm,
        okText: config.okText,
        onApplied: data => {
            setResult(data ?? {});
            onApplied?.();
        },
        onFailed: () => onFailed?.(),
    });

    const moved = records.filter(isMoved);
    const planRows = React.useMemo(() => planRowsById(preview.plan), [preview.plan]);
    // The rows shown come from the preview of another selection, or are being loaded again: dimmed
    const stale = !preview.fresh || preview.loading;
    const dim = { opacity: stale ? 0.5 : 1 };
    const rowOf = record => (ticked.includes(record.id) ? planRows.get(record.id) ?? null : null);
    const missingRow = () => (preview.loading ? <Updating /> : <Text type="secondary">-</Text>);

    const columns = [
        {
            title: "Download",
            dataIndex: "id",
            width: 150,
            render: (id, record) => {
                const row = rowOf(record);
                return (
                    <>
                        <div><Text strong>#{id}</Text></div>
                        <div style={row ? dim : undefined}><StateTag state={row?.state ?? record.state} /></div>
                    </>
                );
            },
        },
        {
            title: <Tooltip title="Folder and file of the record now, and whether its file is on disk">Current</Tooltip>,
            key: "current",
            render: (_, record) => {
                const row = rowOf(record);
                const folder = row ? row.folder : record.folder;
                const library = row ? row.library : record.library;
                const file = row ? row.file : record.file;
                const status = DOWNLOAD_FILE_STATUS_CATALOG[row ? row.file_status : record.file_status];
                return (
                    <div style={row ? dim : undefined}>
                        <div style={breakAll}>{file ?? <Text type="secondary">No file name</Text>}</div>
                        <div style={breakAll}>
                            <Text type="secondary" style={small}><FolderOutlined /> {folder ? libraryPath(library, folder) : "-"}</Text>
                        </div>
                        <Space size={[4, 4]} wrap style={{ marginTop: 2 }}>
                            {status && (
                                <Tooltip title={status.description}>
                                    <Tag color={status.color} icon={status.icon} style={{ marginInlineEnd: 0 }}>{status.text}</Tag>
                                </Tooltip>
                            )}
                            {record.folder_exists === false && (
                                <Tooltip title="The folder of the record does not exist on disk.">
                                    <Tag color="red" style={{ marginInlineEnd: 0 }}>Folder missing</Tag>
                                </Tooltip>
                            )}
                        </Space>
                    </div>
                );
            },
        },
        {
            title: <Tooltip title={`${DOWNLOAD_REMOVED_TAG.description} Before → after the action.`}>Removed mark</Tooltip>,
            key: "removed_at",
            width: 230,
            render: (_, record) => {
                const row = rowOf(record);
                if (!row) {
                    return <RemovedMarkChange action={action} removedAt={record.removed_at ?? null} eligible={false} />;
                }
                return (
                    <div style={dim}>
                        <RemovedMarkChange action={action} removedAt={row.removed_at ?? null} eligible={row.eligible === true} />
                    </div>
                );
            },
        },
        {
            title: <Tooltip title="What the action does to the record, or why it is excluded">What happens</Tooltip>,
            key: "eligible",
            width: 300,
            render: (_, record) => {
                if (!ticked.includes(record.id)) {
                    return <NotSelected />;
                }
                const row = rowOf(record);
                if (!row) {
                    return missingRow();
                }
                if (row.eligible) {
                    const text = ELIGIBLE_TEXT[action];
                    return (
                        <div style={dim}>
                            <Tooltip title={text?.tooltip}>
                                <Tag color="processing" style={{ marginInlineEnd: 0 }}>{text?.tag ?? action}</Tag>
                            </Tooltip>
                        </div>
                    );
                }
                return (
                    <div style={dim}>
                        <Tag icon={<MinusCircleOutlined />} style={{ marginInlineEnd: 0 }}>Excluded</Tag>
                        {row.reason && <div style={small}><Text type="secondary">{row.reason}</Text></div>}
                    </div>
                );
            },
        },
        {
            title: "Warnings",
            key: "warnings",
            width: 280,
            render: (_, record) => {
                const row = rowOf(record);
                return row ? <div style={dim}><IssueLines errors={[]} warnings={row.warnings ?? []} /></div> : null;
            },
        },
    ];

    // Without a global error, a plan that cannot be applied has no eligible row
    const blockedText = preview.plan && (preview.plan.errors ?? []).length === 0
        ? "None of the selected downloads is eligible: nothing would change"
        : undefined;

    const footer = result !== null ? (
        <Button type="primary" onClick={() => setOpen(false)}>Close</Button>
    ) : null;

    return (
        <ReorganizationDrawer
            open={open}
            title={<span>{config.title}: {series.title}</span>}
            onClose={() => setOpen(false)}
            okText={config.okText}
            onOk={apply}
            okDisabled={!preview.canApply}
            loading={applying}
            footer={footer}
        >
            {result !== null ? (
                <RemovedResult action={action} result={result} />
            ) : (
                <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                    <Alert
                        type="info"
                        showIcon
                        title={`What ${config.title} does`}
                        description={config.description.map((line, index) => <div key={index}>{line}</div>)}
                    />
                    {moved.length > 0 && (
                        <Alert
                            type="warning"
                            showIcon
                            title={`These downloads start unticked, because their file may only have been moved: ${moved.map(record => `#${record.id}`).join(", ")}`}
                            description={
                                <>
                                    <div>
                                        Files that could be theirs were found elsewhere (the candidates of the record in the
                                        report). "Relink..." is the usual fix: it points the record to its file.
                                    </div>
                                    <div>
                                        Tick them if none of those files is theirs, or to leave the file where it is without
                                        a record.
                                    </div>
                                </>
                            }
                        />
                    )}
                    <Divider titlePlacement="start" style={{ margin: 0 }}>Preview</Divider>
                    <FixPreviewHeader
                        preview={preview}
                        applyError={applyError}
                        onDismissApplyError={clearApplyError}
                        incompleteText="Tick at least one download to see what the action does."
                        rowWarnings={countRowIssues(preview.plan, "warnings")}
                        blockedText={blockedText}
                        issuesColumn="Warnings"
                        renderCounters={plan => (
                            <>
                                <Tag>{(plan.rows ?? []).length} selected</Tag>
                                <Tag color={plan.summary.eligible > 0 ? "processing" : "default"}>Eligible: {plan.summary.eligible}</Tag>
                                <Tag>Excluded: {plan.summary.excluded}</Tag>
                            </>
                        )}
                    />
                    <Table
                        size="small"
                        rowKey="id"
                        columns={columns}
                        dataSource={records}
                        scroll={{ x: 1200 }}
                        pagination={false}
                        rowSelection={{
                            selectedRowKeys: ticked,
                            onChange: keys => setTicked(keys.map(Number)),
                            getCheckboxProps: () => ({ disabled: applying }),
                        }}
                        onRow={record => {
                            const row = rowOf(record);
                            // The rows that change in blue
                            return row?.eligible ? { style: { background: token.colorInfoBg } } : {};
                        }}
                    />
                    <Text type="secondary">
                        {records.length} download(s) of this series can be selected; {ticked.length} ticked.
                    </Text>
                </Space>
            )}
        </ReorganizationDrawer>
    );
}
