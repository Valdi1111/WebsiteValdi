import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import { useCallback, useEffect, useRef, useState } from "react";

/**
 * Tracks the live progress of the pull operations (sync, imports) of a game profile, and triggers
 * `onOperationCompleted` once per finished (completed or failed) operation id: a failed operation may have written
 * part of its pulls (backup batches, earlier banners).
 *
 * - **Mercure:** the progress updates come on `mercureTopic` (the user's topic for this provider, given by the pulls
 *   overview) through the CoreBundle useMercureSubscription, which renews the site's Mercure cookie and reconnects by
 *   itself. The topic carries the operations of every profile of the user: only the `pulls:operation_progress`
 *   updates whose operation belongs to `profileId` are applied.
 * - **Polling:** while an operation is queued or running, its status is polled every second
 *   (`fetchOperationStatus`) whenever the stream cannot be relied on: it is not open (connecting, dropped, refused,
 *   stopped for good) or there is no topic. The overview gives a `null` topic when the site's cookie does not include
 *   it (the cookie could not be set), and nothing is subscribed then.
 * - **Reconnection:** when the stream opens again after a drop or a refusal, the status of the operation shown is
 *   fetched once, if it is still queued or running: its updates may have been missed meanwhile.
 * - **Silence:** while an operation is queued or running and the stream is open, its status is fetched once whenever
 *   no update came for SILENCE_MS: a stream can be open and silent (a later cookie without this profile's topic, or
 *   updates lost), and nothing else would notice.
 * - Every fetched status (polling, reconnection, silence) is applied only if the same operation is still shown and
 *   still unfinished: an update that finished it while the request ran is newer, and nothing would correct it.
 *
 * @param {{
 *     mercureTopic: ?string,
 *     profileId: string|number,
 *     fetchOperationStatus: (operationId: string) => Promise<{data: {operation: ?Object}}>,
 *     onOperationCompleted?: (operation: Object) => void,
 * }} options `mercureTopic` is undefined until the overview has loaded, null when the cookie lacks it; `profileId` is
 *   the game profile of the page (a route parameter: compared as a string)
 * @returns {{
 *     activeOperation: ?Object,
 *     applyOperationUpdate: (operation: Object) => void,
 *     mergeInitialOperation: (operation: Object) => void,
 *     dismissOperation: () => void,
 * }}
 */
/** An operation that got no update for this long while the stream is open is read once (ms) */
export const SILENCE_MS = 15000;

export default function usePullOperationProgress({
    mercureTopic,
    profileId,
    fetchOperationStatus,
    onOperationCompleted,
}) {
    const completedRefreshedIdsRef = useRef(new Set());
    const [activeOperation, setActiveOperation] = useState(null);
    // The operation shown, for the reconnection handler (read after an await)
    const activeOperationRef = useRef(null);
    activeOperationRef.current = activeOperation;

    // When the last update of the operation came (stream, fetch or initial state)
    const lastUpdateAtRef = useRef(Date.now());

    const applyOperationUpdate = useCallback((nextOp) => {
        if (!nextOp || !nextOp.id) {
            return;
        }
        lastUpdateAtRef.current = Date.now();
        setActiveOperation(nextOp);
    }, []);

    // A fetched status, applied only while the same operation is shown and unfinished
    const applyFetchedOperation = useCallback((res) => {
        const operation = res?.data?.operation;
        const shown = activeOperationRef.current;
        if (operation && shown?.id === operation.id && (shown.status === "queued" || shown.status === "running")) {
            applyOperationUpdate(operation);
        }
    }, [applyOperationUpdate]);

    const mergeInitialOperation = useCallback((initialOp) => {
        if (!initialOp || !initialOp.id) {
            return;
        }
        setActiveOperation((prev) =>
            prev && prev.id === initialOp.id ? { ...prev, ...initialOp } : initialOp
        );
    }, []);

    const dismissOperation = useCallback(() => {
        setActiveOperation(null);
    }, []);

    // Trigger refresh callback once whenever a tracked operation finishes, also when it failed
    useEffect(() => {
        if (
            activeOperation &&
            (activeOperation.status === "completed" || activeOperation.status === "failed") &&
            !completedRefreshedIdsRef.current.has(activeOperation.id)
        ) {
            completedRefreshedIdsRef.current.add(activeOperation.id);
            onOperationCompleted?.(activeOperation);
        }
    }, [activeOperation, onOperationCompleted]);

    // The operation shown, again, if it may have changed while the stream was down
    const resyncActiveOperation = () => {
        const current = activeOperationRef.current;
        if (!current?.id || (current.status !== "queued" && current.status !== "running") || !fetchOperationStatus) {
            return;
        }
        Promise.resolve(fetchOperationStatus(current.id))
            .then(applyFetchedOperation)
            .catch(() => {
                // The polling or the next update catches up
            });
    };

    // Mercure real-time progress updates
    const { connected } = useMercureSubscription(
        [mercureTopic],
        (payload) => {
            // The user's topic also carries the operations of their other profiles
            if (
                payload?.action === "pulls:operation_progress" &&
                payload?.operation &&
                String(payload.operation.profile_id) === String(profileId)
            ) {
                applyOperationUpdate(payload.operation);
            }
        },
        { onReconnect: resyncActiveOperation }
    );

    // HTTP polling while an operation is active and the stream cannot be relied on (not open, or no topic)
    const activeOperationId = activeOperation?.id;
    const activeOperationStatus = activeOperation?.status;
    const isOperationRunning =
        activeOperationStatus === "queued" || activeOperationStatus === "running";
    const shouldPoll = !connected || !mercureTopic;

    useEffect(() => {
        if (!shouldPoll || !isOperationRunning || !activeOperationId || !fetchOperationStatus) {
            return;
        }

        const intervalId = setInterval(() => {
            Promise.resolve(fetchOperationStatus(activeOperationId))
                .then(applyFetchedOperation)
                .catch(() => {
                    // Keep polling silently on transient failures
                });
        }, 1000);

        return () => clearInterval(intervalId);
    }, [shouldPoll, isOperationRunning, activeOperationId, fetchOperationStatus, applyFetchedOperation]);

    // The stream is open but the operation has been silent for too long: read it once
    useEffect(() => {
        if (shouldPoll || !isOperationRunning || !activeOperationId || !fetchOperationStatus) {
            return;
        }
        lastUpdateAtRef.current = Date.now();
        const intervalId = setInterval(() => {
            if (Date.now() - lastUpdateAtRef.current < SILENCE_MS) {
                return;
            }
            // Counts as an update, so a hub that stays silent is read every SILENCE_MS, not every check
            lastUpdateAtRef.current = Date.now();
            Promise.resolve(fetchOperationStatus(activeOperationId))
                .then(applyFetchedOperation)
                .catch(() => {
                    // The next check tries again
                });
        }, 5000);

        return () => clearInterval(intervalId);
    }, [shouldPoll, isOperationRunning, activeOperationId, fetchOperationStatus, applyFetchedOperation]);

    return {
        activeOperation,
        applyOperationUpdate,
        mergeInitialOperation,
        dismissOperation,
    };
}
