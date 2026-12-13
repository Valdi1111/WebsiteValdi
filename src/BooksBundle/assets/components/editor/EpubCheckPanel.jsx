import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import ProblemList from "@BooksBundle/components/editor/ProblemList";
import { LoadingOutlined, SafetyCertificateOutlined } from "@ant-design/icons";
import { Alert, Button, Flex, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/** How often the run is asked again while a worker has not finished it (ms) */
const POLL_QUEUED = 5000;
const POLL_RUNNING = 3000;

/**
 * EPUBCheck on the working copy (README §6.13), in the panel under the tabs: the run is a job of the server's
 * "books_editor" queue, so the panel shows where it is and asks again every few seconds while it is queued or
 * running (a worker makes it; development has none unless one is started by hand).
 *
 * - The status line: queued since…, running since…, checked at… with the counts, or failed with the reason; a run
 *   left queued or running too long ("stale") says so and may be started again; "Results older than the latest
 *   changes" once a file changed since it was checked (asked again after each write, when the editor's state
 *   changes).
 * - Run again writes the pending tabs first, so EPUBCheck checks what the user sees.
 * - The problems in a ProblemList: a click opens the file at the line. While a new run is on its way, the problems of
 *   the last finished one stay in view.
 *
 * @param {number} runRequest set by "Run EPUBCheck" of the Tools menu: a run is started when it is not 0
 * @param {() => void} onRunRequestHandled puts runRequest back to 0, so the panel does not start again when it opens
 */
export default function EpubCheckPanel({ runRequest = 0, onRunRequestHandled }) {
    const api = useBackendApi();
    const { bookId, state, flushAll } = useEditor();
    const { token } = theme.useToken();

    const [run, setRun] = React.useState(null);
    const [lastDone, setLastDone] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [starting, setStarting] = React.useState(false);
    // Answers may come back out of order (a poll, a start, a refresh after a write): the newest request wins
    const sent = React.useRef(0);
    const applied = React.useRef(0);
    // The last answer was a 404: the book is no longer open in the editor, asking again is pointless
    const [gone, setGone] = React.useState(false);

    // Resolves to whether the request worked. keepError: the answer does not clear the error shown (the reason a
    // start failed stays while the run is read after it)
    const request = React.useCallback((method, { keepError = false } = {}) => {
        const id = ++sent.current;
        return api.editor().request(bookId, method, "/epubcheck").then(res => {
            if (id < applied.current) {
                return true;
            }
            applied.current = id;
            setRun(res.data);
            setGone(false);
            if (!keepError) {
                setError(null);
            }
            if (res.data.status === "done") {
                setLastDone(res.data);
            }
            return true;
        }, err => {
            if (id >= applied.current) {
                setError(err.response?.data?.detail ?? err.message ?? (method === "POST" ? "EPUBCheck could not be started." : "The run could not be read."));
                setGone(err.response?.status === 404);
            }
            return false;
        });
    }, [api, bookId]);

    const load = React.useCallback(() => request("GET"), [request]);

    // After a start that failed (EPUBCheck not installed, a tab that could not be written...), the run is read all
    // the same: the panel opened by the Tools menu has not read it yet
    const start = React.useCallback(() => {
        setStarting(true);
        setError(null);
        return flushAll()
            .then(() => request("POST"), err => {
                setError(err.response?.data?.detail ?? err.message ?? "A file could not be written: EPUBCheck was not started.");
                return false;
            })
            .then(started => started || request("GET", { keepError: true }))
            .finally(() => setStarting(false));
    }, [flushAll, request]);

    // "Run EPUBCheck" of the Tools menu, when the panel opens or while it is open
    const startedOnOpen = React.useRef(runRequest !== 0);
    React.useEffect(() => {
        if (runRequest !== 0) {
            onRunRequestHandled?.();
            start();
        }
    }, [runRequest, onRunRequestHandled, start]);

    // The run as it is on the server, when the panel opens without starting one
    React.useEffect(() => {
        if (!startedOnOpen.current) {
            load();
        }
    }, [load]);

    // Asked again while a worker has it, also after a request that failed (the server restarting...); not for a
    // stale run (no worker is coming for it: Run again replaces it), nor once the book is no longer open
    const status = run?.status ?? null;
    const waiting = status === "queued" || status === "running";
    const polling = waiting && !run.stale && !gone;
    React.useEffect(() => {
        if (!polling) {
            return undefined;
        }
        const timer = setInterval(load, status === "running" ? POLL_RUNNING : POLL_QUEUED);
        return () => clearInterval(timer);
    }, [polling, status, load]);

    // After a write the state of the editor changes: a finished run may no longer match the files
    const finished = React.useRef(false);
    finished.current = run?.status === "done";
    const firstState = React.useRef(true);
    React.useEffect(() => {
        if (firstState.current) {
            firstState.current = false;
            return undefined;
        }
        if (!finished.current) {
            return undefined;
        }
        const timer = setTimeout(load, 800);
        return () => clearTimeout(timer);
    }, [state, load]);

    // A run on its way is not started twice, unless it is stale
    const busy = waiting && !run.stale;
    const shown = run?.status === "done" ? run : waiting ? lastDone : null;

    return <Flex vertical style={{ height: "100%" }}>
        <Flex vertical gap={8} style={{ padding: "8px 12px", borderBottom: shown ? `${token.lineWidth}px ${token.lineType} ${token.colorSplit}` : undefined }}>
            <Flex gap={8} align="center" wrap justify="space-between">
                <RunStatus run={run} unread={error !== null} showingPrevious={waiting && lastDone !== null}/>
                <Button
                    size="small"
                    icon={<SafetyCertificateOutlined/>}
                    onClick={start}
                    loading={starting}
                    disabled={run?.available === false || busy}
                >
                    {run && run.status !== "none" ? "Run again" : "Run EPUBCheck"}
                </Button>
            </Flex>
            {run?.available === false
                ? <Alert type="error" showIcon title="EPUBCheck is not installed on the server." description="Install it with scripts/install-epubcheck.sh (see the deploy guide)."/>
                : error && <Alert type="error" showIcon title={error}/>}
            <RunNotes run={run}/>
        </Flex>
        {shown && <div style={{ flex: 1, minHeight: 0 }}>
            <ProblemList problems={shown.problems ?? []} emptyText="EPUBCheck found no problems"/>
        </div>}
    </Flex>;
}

/**
 * One line: where the run is
 */
function RunStatus({ run, unread, showingPrevious }) {
    if (run === null) {
        return unread
            ? <Text type="secondary">The last run could not be read.</Text>
            : <Text type="secondary"><LoadingOutlined/> Reading the last run…</Text>;
    }
    const previous = showingPrevious ? " The list shows the previous results." : "";
    switch (run.status) {
        case "queued":
            return <Text>
                {!run.stale && <LoadingOutlined/>} Queued since {formatTime(run.queued_at)} ({elapsed(run.queued_at)}), waiting for a worker of the books_editor queue.{previous}
            </Text>;
        case "running":
            return <Text>
                {!run.stale && <LoadingOutlined/>} Running since {formatTime(run.started_at)} ({elapsed(run.started_at)}).{previous}
            </Text>;
        case "done":
            return <Text>
                Checked at {formatTime(run.finished_at)}{run.version ? ` with EPUBCheck ${run.version}` : ""}: {countsText(run.counts)}.
            </Text>;
        case "failed":
            return <Text type="danger">EPUBCheck failed at {formatTime(run.finished_at)}.</Text>;
        default:
            return <Text type="secondary">EPUBCheck has not checked this working copy yet.</Text>;
    }
}

/**
 * The warnings under the status line: a stale run, a failure's reason, results older than the files
 */
function RunNotes({ run }) {
    if (!run) {
        return null;
    }
    if (run.stale && run.status === "queued") {
        return <Alert type="warning" showIcon title="No worker has taken the run for 15 minutes." description="Is the worker of the books_editor queue running? Run again to queue it anew."/>;
    }
    if (run.stale && run.status === "running") {
        return <Alert type="warning" showIcon title="The run never finished: its worker was probably stopped." description="Run it again."/>;
    }
    if (run.status === "failed") {
        return <Alert type="error" showIcon title={run.error ?? "EPUBCheck failed."}/>;
    }
    if (run.status === "done" && run.changed) {
        return <Alert type="warning" showIcon title="Results older than the latest changes: run EPUBCheck again to check the files as they are now."/>;
    }
    return null;
}

function countsText(counts) {
    if (!counts) {
        return "no results";
    }
    const parts = [
        [counts.error, "error", "errors"],
        [counts.warning, "warning", "warnings"],
        [counts.info, "info", "infos"],
    ].filter(([count]) => count > 0).map(([count, one, many]) => `${count} ${count === 1 ? one : many}`);
    return parts.length > 0 ? parts.join(", ") : "no problems";
}

/** The time of a date of the server; the date too when it is not today */
function formatTime(iso) {
    if (!iso) {
        return "?";
    }
    const date = new Date(iso);
    return date.toDateString() === new Date().toDateString() ? date.toLocaleTimeString() : date.toLocaleString();
}

/** How long ago, roughly */
function elapsed(iso) {
    const minutes = Math.floor((Date.now() - new Date(iso).getTime()) / 60000);
    if (!(minutes >= 1)) {
        return "less than a minute";
    }
    if (minutes < 60) {
        return `${minutes} min`;
    }
    return `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}
