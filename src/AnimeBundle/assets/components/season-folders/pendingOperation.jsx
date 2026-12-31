import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { REORGANIZATION_KIND_CATALOG } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { ToolOutlined } from "@ant-design/icons";
import { Alert, App, Button } from "antd";
import React from "react";

/**
 * The season folder operation left half done (the process died during it) and its recovery: the banner shown by the
 * Dashboard, Season Folders, Downloads and Library Check pages. While such an operation waits, the anime library is blocked
 * (new downloads, retries, season folder changes); the recovery completes or undoes it, from the banner ("Run
 * recovery", admins only) or with `bin/console anime:season-folders:recover`.
 */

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
 * Banner of a season folder operation left half done: what it was, what the recovery will do with it, and "Run
 * recovery" when onRecover is given (admins only: the other users see the banner without the button).
 *
 * @param {SeasonFolderOperation} pending
 * @param {boolean} recovering
 * @param {?() => void} onRecover null: no button
 */
export function PendingOperationAlert({ pending, recovering, onRecover }) {
    const gap = usePageGap(16);
    return (
        <Alert
            type="error"
            showIcon
            style={{ marginBottom: gap }}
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
            action={onRecover ? (
                <Button danger icon={<ToolOutlined />} loading={recovering} onClick={onRecover}>
                    Run recovery
                </Button>
            ) : undefined}
        />
    );
}

/**
 * Result of the last recovery: done, or the problems it could not solve
 *
 * @param {{operation: ?SeasonFolderOperation, problems: string[]}} result
 * @param {() => void} onClose dismisses it
 */
export function RecoveryResultAlert({ result, onClose }) {
    const gap = usePageGap(16);
    const { operation, problems } = result;
    if (problems.length > 0) {
        return (
            <Alert
                type="warning"
                showIcon
                closable={{ onClose }}
                style={{ marginBottom: gap }}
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
            style={{ marginBottom: gap }}
            title={operation
                ? `Recovery done: operation #${operation.id} was ${RECOVERED_STATE_CATALOG[operation.state] ?? `left in state ${operation.state}`}.`
                : "Nothing to recover: no operation was pending."}
        />
    );
}

/**
 * The operation left half done, if any (it is global, not per tracker), and its recovery.
 *
 * The operation is checked when the page opens, after every library change (libraryVersion: a season folder change
 * or a recovery) and whenever a check is requested (pendingCheckVersion: a failed operation, a 409 of a retry or
 * provider switch, the detail drawer closing); `reload` checks it again on demand (e.g. when a dialog of the page
 * closes). A late answer never replaces a newer one.
 *
 * `recover` asks for a confirmation and runs the recovery (admins only: it is null for the other users). Afterwards
 * the library counts as changed whatever the outcome (tables, details and banners reload); `onRecovered` is called
 * only when the recovery request succeeded (e.g. the library check runs again).
 *
 * @param {{onRecovered?: () => void}} [options]
 * @returns {{pending: ?SeasonFolderOperation, reload: () => Promise<void>, recover: ?(() => void), recovering: boolean,
 *            result: ?{operation: ?SeasonFolderOperation, problems: string[]}, clearResult: () => void}}
 */
export function usePendingOperation({ onRecovered } = {}) {
    const api = useBackendApi();
    const { modal } = App.useApp();
    const { libraryVersion, pendingCheckVersion, notifyLibraryChanged } = useDetailDrawer();
    const isAdmin = useIsAnimeAdmin();
    const [pending, setPending] = React.useState(null);
    const [recovering, setRecovering] = React.useState(false);
    const [result, setResult] = React.useState(null);

    const sequence = React.useRef(0);
    const onRecoveredRef = React.useRef(onRecovered);
    onRecoveredRef.current = onRecovered;

    const reload = React.useCallback(() => {
        const id = ++sequence.current;
        return api
            .seasonFolderOperations()
            .pending()
            .then(res => {
                if (id === sequence.current) {
                    setPending(res.data.pending ?? null);
                }
            })
            .catch(err => console.error("Could not check the pending season folder operation", err));
    }, [api]);

    React.useEffect(() => {
        reload();
    }, [reload, libraryVersion, pendingCheckVersion]);

    const recover = React.useCallback(() => {
        if (!pending) {
            return;
        }
        modal.confirm({
            title: `Run the recovery of operation #${pending.id}?`,
            content: PENDING_STATE_CATALOG[pending.state] ?? "The recovery completes or undoes the operation, reading its journal.",
            okText: "Run recovery",
            onOk: () => {
                setRecovering(true);
                let recovered = false;
                // A 409 (library busy) means the recovery did not start: nothing moved
                let refused = false;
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
                    .then(res => {
                        recovered = true;
                        setResult({
                            operation: res.data.operation ?? null,
                            problems: res.data.problems ?? [],
                        });
                    })
                    // withLoadingMessage already shows the error (409 while the library is busy)
                    .catch(err => {
                        refused = err?.response?.status === 409;
                    })
                    .finally(() => {
                        setRecovering(false);
                        if (refused) {
                            // Nothing changed on disk: only the banner checks again (the tables keep their page)
                            reload();
                            return;
                        }
                        // Files may have moved (also when the recovery failed half way): tables, open details and
                        // every banner (this one too) reload
                        notifyLibraryChanged();
                        if (recovered) {
                            onRecoveredRef.current?.();
                        }
                    });
            },
        });
    }, [pending, modal, api, notifyLibraryChanged, reload]);

    const clearResult = React.useCallback(() => setResult(null), []);

    return { pending, reload, recover: isAdmin ? recover : null, recovering, result, clearResult };
}

/**
 * The banners of a page: the pending operation (with "Run recovery" for admins) and the result of the last recovery
 *
 * @param pendingOperation the usePendingOperation() result
 */
export function PendingOperationBanner({ pendingOperation }) {
    const { pending, recovering, recover, result, clearResult } = pendingOperation;
    return (
        <>
            {pending && <PendingOperationAlert pending={pending} recovering={recovering} onRecover={recover} />}
            {result && <RecoveryResultAlert result={result} onClose={clearResult} />}
        </>
    );
}
