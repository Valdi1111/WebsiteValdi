import React, { useCallback, useEffect, useState } from "react";
import { Alert, App, Button, Grid } from "antd";
import { PlusOutlined, ToolOutlined } from "@ant-design/icons";
import SeasonFolderModal from "@AnimeBundle/components/season-folders/SeasonFolderModal";
import SeasonFolderDetailModal from "@AnimeBundle/components/season-folders/SeasonFolderDetailModal";
import { formatOffset, REORGANIZATION_KIND_CATALOG } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector.jsx";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";

const { useBreakpoint } = Grid;

/**
 * What the recovery does with an operation left in each journal state
 */
const PENDING_STATE_CATALOG = {
    prepared: "The records were not saved yet: the recovery undoes the operation, moving every file back where it was.",
    db_saved: "The records were already saved: the recovery completes the operation, moving the remaining files to their new names.",
};

/**
 * Outcome of a recovery, from the state of the operation afterwards
 */
const RECOVERED_STATE_CATALOG = {
    done: "completed",
    rolled_back: "undone: every file is back where it was",
};

function describeOperationTarget(operation) {
    const kind = REORGANIZATION_KIND_CATALOG[operation.kind]?.text ?? operation.kind;
    const trackerLabel = TRACKER_CATALOG[operation.tracker]?.label ?? operation.tracker;
    return `${kind} of the season folder of ${trackerLabel} anime ${operation.tracker_id}`;
}

/**
 * Banner of a season folder operation left half done (the process died during it): the anime library stays blocked
 * until its recovery runs, here or with `bin/console anime:season-folders:recover`.
 */
function PendingOperationAlert({ pending, recovering, onRecover }) {
    return (
        <Alert
            type="error"
            showIcon
            style={{ marginBottom: 16 }}
            title={`Season folder operation #${pending.id} was interrupted`}
            description={
                <>
                    <div>
                        {describeOperationTarget(pending)}, started {formatDateTimeFromIso(pending.created)},
                        {` ${pending.files} file(s).`}
                    </div>
                    <div>{PENDING_STATE_CATALOG[pending.state] ?? `Journal state: ${pending.state}.`}</div>
                    {pending.error && <div>Error: {pending.error}</div>}
                    <div>Until it is recovered, new downloads, retries and season folder changes are blocked.</div>
                </>
            }
            action={
                <Button danger icon={<ToolOutlined />} loading={recovering} onClick={onRecover}>
                    Run recovery
                </Button>
            }
        />
    );
}

/**
 * Result of the last recovery: done, or the problems it could not solve
 */
function RecoveryResultAlert({ result, onClose }) {
    const { operation, problems } = result;
    if (problems.length > 0) {
        return (
            <Alert
                type="warning"
                showIcon
                closable={{ onClose }}
                style={{ marginBottom: 16 }}
                title={operation
                    ? `The recovery of operation #${operation.id} left ${problems.length} problem(s)`
                    : `The recovery left ${problems.length} problem(s)`}
                description={
                    <ul style={{ margin: 0, paddingInlineStart: 18 }}>
                        {problems.map((problem, index) => <li key={index}>{problem}</li>)}
                    </ul>
                }
            />
        );
    }
    return (
        <Alert
            type={operation ? "success" : "info"}
            showIcon
            closable={{ onClose }}
            style={{ marginBottom: 16 }}
            title={operation
                ? `Recovery done: operation #${operation.id} was ${RECOVERED_STATE_CATALOG[operation.state] ?? `left in state ${operation.state}`}.`
                : "Nothing to recover: no operation was pending."}
        />
    );
}

export default function SeasonFoldersTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const { modal } = App.useApp();
    const [addModalOpen, setAddModalOpen] = useState(false);
    const [detailModalOpen, setDetailModalOpen] = useState(false);
    const [selectedId, setSelectedId] = useState(null);
    // RemoteTable has no reload handle: a new key remounts it (pagination and filters start over)
    const [tableVersion, setTableVersion] = useState(0);
    const [pending, setPending] = useState(null);
    const [recovering, setRecovering] = useState(false);
    const [recoveryResult, setRecoveryResult] = useState(null);
    const api = useBackendApi();

    // The operation left half done is global, not per tracker
    const loadPending = useCallback(() => api
        .seasonFolderOperations()
        .pending()
        .then(res => setPending(res.data.pending ?? null))
        .catch(err => console.error("Could not check the pending season folder operation", err)), [api]);

    // Checked on load and whenever the dialogs close: a preview may have found an operation left for the recovery
    useEffect(() => {
        if (!addModalOpen && !detailModalOpen) {
            loadPending();
        }
    }, [addModalOpen, detailModalOpen, loadPending]);

    const reloadAll = useCallback(() => {
        setTableVersion(version => version + 1);
        loadPending();
    }, [loadPending]);

    const onRecover = useCallback(() => {
        if (!pending) {
            return;
        }
        modal.confirm({
            title: `Run the recovery of operation #${pending.id}?`,
            content: PENDING_STATE_CATALOG[pending.state] ?? "The recovery completes or undoes the operation, reading its journal.",
            okText: "Run recovery",
            onOk: () => {
                setRecovering(true);
                return api
                    .withLoadingMessage({
                        key: "season-folder-recovery-loader",
                        loadingContent: "Running the recovery...",
                        successContent: "Recovery finished",
                        // The server messages are full sentences
                        duration: 5,
                    })
                    .seasonFolderOperations()
                    .recover()
                    .then(res => setRecoveryResult({
                        operation: res.data.operation ?? null,
                        problems: res.data.problems ?? [],
                    }))
                    // withLoadingMessage already shows the error (409 while the library is busy)
                    .catch(() => {})
                    .finally(() => {
                        setRecovering(false);
                        reloadAll();
                    });
            },
        });
    }, [pending, modal, api, reloadAll]);

    const columns = [
        {
            title: "ID",
            dataIndex: "id",
            fixed: "left",
            sorter: true,
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
        },
        {
            title: "Title",
            dataIndex: "title",
            sorter: true,
            filterType: "text",
        },
        {
            title: "Folder",
            dataIndex: "folder",
            sorter: true,
            filterType: "text",
        },
        {
            title: "Offset",
            dataIndex: "episode_offset",
            align: "center",
            sorter: true,
            filterType: "number",
            filterOperators: ["eq", "neq", "gt", "lt"],
            render: value => formatOffset(value),
        },
    ];

    return (
        <div
            style={{
                flex: 1,
                padding: isMobile ? "12px 10px" : 24,
                overflowY: "auto",
                boxSizing: "border-box",
            }}
        >
            <SeasonFolderModal
                open={addModalOpen}
                setOpen={setAddModalOpen}
                onApplied={reloadAll}
                onFailed={loadPending}
            />
            <SeasonFolderDetailModal
                open={detailModalOpen}
                setOpen={setDetailModalOpen}
                selectedId={selectedId}
                onChanged={reloadAll}
                onFailed={loadPending}
            />

            {pending && <PendingOperationAlert pending={pending} recovering={recovering} onRecover={onRecover} />}
            {recoveryResult && <RecoveryResultAlert result={recoveryResult} onClose={() => setRecoveryResult(null)} />}

            <RemoteTable
                key={`${tracker}-${tableVersion}`}
                title="Season Folders"
                subtitle="Local filesystem directory mappings for automated series organizing"
                columns={columns}
                fetchData={(params) => api.withErrorHandling().seasonFolders().table(tracker, params)}
                extraToolbarActions={
                    <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                        <TrackerSelector />
                        <Button type="primary" icon={<PlusOutlined />} onClick={() => setAddModalOpen(true)}>
                            Add Folder
                        </Button>
                    </div>
                }
                onRow={(record) => ({
                    onClick: () => {
                        setSelectedId(record.id);
                        setDetailModalOpen(true);
                    },
                })}
            />
        </div>
    );
}
