import { errorDetail, settlePool } from "@CoreBundle/api-utils";
import { sortResults, stopsEveryItem } from "@CoreBundle/components/selection/bulkResult";
import { formatCount } from "@CoreBundle/format-utils";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { Alert, App, Button, Flex, Modal, Progress, theme as antdTheme, Typography } from "antd";
import React from "react";

const { Text } = Typography;

// Names shown in the confirmation, before "and 12 more"
const NAMES_SHOWN = 5;

const LIST_STYLE = { margin: 0, paddingInlineStart: 20, wordBreak: 'break-word' };

const leftAsTheyWere = (count, noun) => `${formatCount(count, noun)} left as ${count === 1 ? 'it was' : 'they were'}`;

/**
 * An action on many items: one request per item, to the same endpoint the action on a single item uses.
 *
 * @template T
 * @typedef {Object} BulkAction
 * @property {T[]} items
 * @property {(item: T, isStopped: () => boolean) => Promise<*>} task the request for one item, without a toast of its own.
 *           A task with many requests asks isStopped() before each one, and rejects when it left something out
 * @property {number} atOnce the most requests running at the same time
 * @property {string} noun what the items are, singular: "book"
 * @property {string} past what the action does to them, after "12 books" and "could not be": "deleted"
 * @property {(count: number) => string} doing title while it runs: "Deleting 12 books"
 * @property {(item: T) => React.ReactNode} nameOf
 * @property {(item: T) => React.Key} [keyOf] its `id` by default
 * @property {?{title: string, okText: string, description?: React.ReactNode, danger?: boolean}} [confirm] what is asked
 *           first; without it the action starts at once
 * @property {(outcome: {done: T[], left: T[]}) => void} [onFinish] once at the end of every run, "Try again" included,
 *           even when it was stopped: `left` are the items that failed or were not started. This is where the page loads
 *           its list again and keeps `left` selected
 */

/**
 * Runs an action on many items, in one dialog that goes from the confirmation (how many, and the first names) to the
 * progress and, when something is left, to the result.
 *
 * - "Stop" starts no other item; the requests already sent finish. An error that every other item would get too stops
 *   the run by itself (stopsEveryItem).
 * - When every item is done the dialog closes with a toast. Otherwise it lists what failed, each with the server's
 *   message, says how many were not started, and "Try again" runs those only.
 * - Leaving the page stops the run like "Stop", and its outcome is dropped: the next page loads its own list.
 *
 * The page renders `dialog` anywhere. It can hold its live updates back while `running` is true: every item may publish
 * one, and onFinish loads the list again anyway.
 *
 * @returns {{run: (action: BulkAction) => void, running: boolean, dialog: React.ReactNode}} `run` is stable
 */
export default function useBulkAction() {
    const { message } = App.useApp();
    const { token } = antdTheme.useToken();
    // {action, step: 'confirm' | 'running' | 'result', items, finished, done, failed, skipped, stopping, stoppedByError}:
    // `items` are the ones of this run, `done` counts the ones of every run
    const [job, setJob] = React.useState(null);
    // Kept while the dialog closes, so that its content does not vanish during the animation
    const [open, setOpen] = React.useState(false);
    // Read by afterClose, which must see the latest value (another action may have opened the dialog again meanwhile)
    const openRef = React.useRef(false);
    const show = React.useCallback(shown => {
        openRef.current = shown;
        setOpen(shown);
    }, []);
    // The run in progress, null when none: {stopped, byError}
    const current = React.useRef(null);

    const mounted = React.useRef(true);
    React.useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    const start = React.useCallback(async (action, items, doneBefore) => {
        const run = { stopped: false, byError: false };
        current.current = run;
        show(true);
        setJob({ action, step: 'running', items, finished: 0, done: doneBefore, stopping: false });

        const isStopped = () => run.stopped || !mounted.current;
        const results = await settlePool(items, action.atOnce, item => action.task(item, isStopped), {
            shouldContinue: () => !isStopped(),
            onSettled: result => {
                if (result.status === 'rejected' && stopsEveryItem(result.reason)) {
                    run.stopped = true;
                    run.byError = true;
                }
                setJob(previous => ({ ...previous, finished: previous.finished + 1 }));
            },
        });
        current.current = null;
        if (!mounted.current) {
            return;
        }

        const { done, failed, skipped, left } = sortResults(items, results);
        const total = doneBefore + done.length;
        action.onFinish?.({ done, left });
        if (left.length === 0) {
            show(false);
            message.success(`${formatCount(total, action.noun)} ${action.past}`);
            return;
        }
        failed.forEach(({ reason }) => console.error("Bulk action:", reason));
        setJob({
            action,
            step: 'result',
            items: left,
            done: total,
            failed: failed.map(({ item, reason }) => ({ item, detail: errorDetail(reason) })),
            skipped,
            stoppedByError: run.byError,
        });
    }, [message, show]);

    const run = React.useCallback(action => {
        if (current.current || action.items.length === 0) {
            return;
        }
        if (action.confirm) {
            setJob({ action, step: 'confirm', items: action.items, done: 0 });
            show(true);
        } else {
            start(action, action.items, 0);
        }
    }, [start, show]);

    const stop = () => {
        // Over already: the dialog is closing
        if (!current.current) {
            return;
        }
        current.current.stopped = true;
        setJob(previous => ({ ...previous, stopping: true }));
    };
    const close = () => show(false);

    let dialog = null;
    if (job) {
        const { action, step, items } = job;
        const keyOf = action.keyOf ?? (item => item.id);
        const content = {
            confirm: () => ({
                title: <><ExclamationCircleFilled style={{ color: token.colorWarning, marginInlineEnd: 8 }}/>{action.confirm.title}</>,
                body: <>
                    <ul style={LIST_STYLE}>
                        {items.slice(0, NAMES_SHOWN).map(item => <li key={keyOf(item)}>{action.nameOf(item)}</li>)}
                    </ul>
                    {items.length > NAMES_SHOWN && <Text type="secondary">
                        and {(items.length - NAMES_SHOWN).toLocaleString()} more
                    </Text>}
                    {action.confirm.description}
                </>,
                // The key gives each step its own buttons, and so the focus
                footer: <>
                    <Button key="cancel" autoFocus={action.confirm.danger} onClick={close}>Cancel</Button>
                    <Button
                        key="ok"
                        type="primary"
                        danger={action.confirm.danger}
                        autoFocus={!action.confirm.danger}
                        onClick={() => start(action, items, 0)}
                    >
                        {action.confirm.okText}
                    </Button>
                </>,
            }),
            running: () => ({
                title: action.doing(items.length),
                body: <>
                    <Progress percent={Math.round((job.finished / items.length) * 100)} status="active" showInfo={false}/>
                    <Text role="status">{job.finished.toLocaleString()} of {items.length.toLocaleString()}</Text>
                </>,
                footer: <Button key="stop" autoFocus loading={job.stopping} onClick={stop}>
                    {job.stopping ? "Stopping…" : "Stop"}
                </Button>,
            }),
            result: () => ({
                title: job.failed.length > 0
                    ? `${formatCount(job.failed.length, action.noun)} could not be ${action.past}`
                    : `Stopped: ${leftAsTheyWere(job.skipped.length, action.noun)}`,
                body: <>
                    {job.failed.length > 0 && <Alert
                        type="error"
                        description={<ul style={{ ...LIST_STYLE, maxHeight: 240, overflowY: 'auto' }}>
                            {job.failed.map(({ item, detail }) => <li key={keyOf(item)}>
                                <Text strong>{action.nameOf(item)}</Text>: {detail}
                            </li>)}
                        </ul>}
                    />}
                    {job.failed.length > 0 && job.skipped.length > 0 && <Text>
                        {job.stoppedByError ? "Stopped at this error" : "Stopped"}: {leftAsTheyWere(job.skipped.length, action.noun)}.
                    </Text>}
                    {job.done > 0 && <Text>{formatCount(job.done, action.noun)} {action.past}.</Text>}
                </>,
                footer: <>
                    <Button key="close" onClick={close}>Close</Button>
                    <Button key="again" type="primary" autoFocus onClick={() => start(action, items, job.done)}>
                        {job.failed.length > 0 ? "Try again" : "Go on"} ({items.length.toLocaleString()})
                    </Button>
                </>,
            }),
        }[step]();

        dialog = <Modal
            open={open}
            title={content.title}
            footer={content.footer}
            onCancel={close}
            // Only "Stop" ends a run
            closable={step !== 'running'}
            keyboard={step !== 'running'}
            mask={{ closable: step === 'confirm' }}
            afterClose={() => openRef.current || setJob(null)}
        >
            <Flex vertical gap={12}>{content.body}</Flex>
        </Modal>;
    }

    return { run, running: job?.step === 'running' && open, dialog };
}
