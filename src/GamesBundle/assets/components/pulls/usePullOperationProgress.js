import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import { useCallback, useEffect, useRef, useState } from "react";

/**
 * Tracks the live progress of the pull operations (sync, imports) of a game profile, and triggers
 * `onOperationCompleted` once per finished (completed or failed) operation id: a failed operation may have written
 * part of its pulls (backup batches, earlier banners).
 *
 * - **Mercure:** the progress updates come on `mercureTopic` (the profile's topic given by the pulls overview) through
 *   the CoreBundle useMercureSubscription, which renews the site's Mercure cookie and reconnects by itself. Only the
 *   `pulls:operation_progress` updates with an operation are applied.
 * - **Polling:** while an operation is queued or running, its status is polled every second
 *   (`fetchOperationStatus`) whenever the stream cannot be relied on: it is not open (connecting, dropped, refused,
 *   stopped for good) or there is no topic. The overview gives a `null` topic when the site's cookie could not include
 *   this profile (too many topics, or no cookie at all), and nothing is subscribed then.
 * - **Reconnection:** when the stream opens again after a drop or a refusal, the status of the operation shown is
 *   fetched once, if it is still queued or running: its updates may have been missed meanwhile. The answer is applied
 *   only if the same operation is still shown and still unfinished (not dismissed, replaced, or finished by an update
 *   that arrived while the request ran).
 *
 * @param {{
 *     mercureTopic: ?string,
 *     fetchOperationStatus: (operationId: string) => Promise<{data: {operation: ?Object}}>,
 *     onOperationCompleted?: (operation: Object) => void,
 * }} options `mercureTopic` is undefined until the overview has loaded, null when the cookie lacks the profile
 * @returns {{
 *     activeOperation: ?Object,
 *     applyOperationUpdate: (operation: Object) => void,
 *     mergeInitialOperation: (operation: Object) => void,
 *     dismissOperation: () => void,
 * }}
 */
export default function usePullOperationProgress({
    mercureTopic,
    fetchOperationStatus,
    onOperationCompleted,
}) {
    const completedRefreshedIdsRef = useRef(new Set());
    const [activeOperation, setActiveOperation] = useState(null);
    // The operation shown, for the reconnection handler (read after an await)
    const activeOperationRef = useRef(null);
    activeOperationRef.current = activeOperation;

    const applyOperationUpdate = useCallback((nextOp) => {
        if (!nextOp || !nextOp.id) {
            return;
        }
        setActiveOperation(nextOp);
    }, []);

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
            .then((res) => {
                const operation = res?.data?.operation;
                const shown = activeOperationRef.current;
                // An update that finished the operation meanwhile is newer than this answer: nothing would correct it
                if (operation && shown?.id === operation.id && (shown.status === "queued" || shown.status === "running")) {
                    applyOperationUpdate(operation);
                }
            })
            .catch(() => {
                // The polling or the next update catches up
            });
    };

    // Mercure real-time progress updates
    const { connected } = useMercureSubscription(
        [mercureTopic],
        (payload) => {
            if (payload?.action === "pulls:operation_progress" && payload?.operation) {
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
                .then((res) => {
                    if (res?.data?.operation) {
                        applyOperationUpdate(res.data.operation);
                    }
                })
                .catch(() => {
                    // Keep polling silently on transient failures
                });
        }, 1000);

        return () => clearInterval(intervalId);
    }, [shouldPoll, isOperationRunning, activeOperationId, fetchOperationStatus, applyOperationUpdate]);

    return {
        activeOperation,
        applyOperationUpdate,
        mergeInitialOperation,
        dismissOperation,
    };
}
