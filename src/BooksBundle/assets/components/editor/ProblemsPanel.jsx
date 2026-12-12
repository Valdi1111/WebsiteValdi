import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import MendModal from "@BooksBundle/components/editor/MendModal";
import ProblemList from "@BooksBundle/components/editor/ProblemList";
import { MedicineBoxOutlined, ReloadOutlined } from "@ant-design/icons";
import { Alert, App, Button, Flex, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/** The requests of the page already done (the panel is mounted again each time it opens) */
const handledRequests = new WeakSet();

/**
 * The well-formedness of the whole book (GET …/editor/problems, README §6.9): {problems: [{path, line, column,
 * severity, message, source}], checked, not_well_formed: [{path, etag, mendable}], skipped: [{path, reason}]}.
 * It reads the working copy: write the pending tabs first (flushAll).
 *
 * @returns {Promise<object>}
 */
export function fetchProblems(api, bookId) {
    return api.editor().request(bookId, "GET", "/problems").then(res => res.data);
}

/**
 * The warning of the Save confirmation when some files are not well-formed (Save goes on if asked: Sigil saves them
 * too)
 *
 * @param {Array<{path: string}>} files the files that are not well-formed
 */
export function NotWellFormedWarning({ files }) {
    return <Alert
        type="warning"
        showIcon
        title={`${files.length} file(s) are not well-formed`}
        description={<>
            Reading systems may show {files.length === 1 ? "this page" : "these pages"} wrongly, or not at all
            ({files.slice(0, 3).map(file => baseName(file.path)).join(", ")}{files.length > 3 ? "…" : ""}).
            The book can be saved anyway, or the problems shown instead.
        </>}
    />;
}

/**
 * The "Problems" panel of the editor (README §6.9): the well-formedness of every XML-based file of the book, and a
 * few checks of the package document, in a ProblemList (a click opens the file at the line); "Check again"; Mend
 * for the XHTML files that are not well-formed (MendModal).
 *
 * The page tells it what to do (request, a new object each time):
 * - "check": check the book (the pending tabs written first);
 * - "show": show a result already fetched (the Save confirmation's), without checking again;
 * - "mend": check the book, and open Mend for the files given (paths: the current file).
 *
 * @param {?{action: "check"|"show"|"mend", result?: object, paths?: string[]}} request
 */
export default function ProblemsPanel({ request }) {
    const api = useBackendApi();
    const { bookId, flushAll } = useEditor();
    const { message } = App.useApp();
    const [result, setResult] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    // The files of the Mend dialog ([{path, etag?}]), null while it is closed
    const [mendFiles, setMendFiles] = React.useState(null);

    const check = React.useCallback(() => {
        setLoading(true);
        return flushAll()
            .catch(() => message.warning("A tab could not be written: the check reads the files as the working copy has them."))
            .then(() => fetchProblems(api, bookId))
            .then(setResult, err => message.error(err.response?.data?.detail ?? "The book could not be checked."))
            .finally(() => setLoading(false));
    }, [api, bookId, flushAll, message]);

    React.useEffect(() => {
        // A request is done once: the panel opened again later (openPanel) only checks the book again
        const fresh = request && !handledRequests.has(request);
        if (fresh) {
            handledRequests.add(request);
        }
        if (fresh && request.action === "show" && request.result) {
            setResult(request.result);
            return;
        }
        check();
        if (fresh && request.action === "mend" && request.paths?.length) {
            setMendFiles(request.paths.map(path => ({ path })));
        }
    }, [request, check]);

    const notWellFormed = result?.not_well_formed ?? [];
    const mendable = notWellFormed.filter(file => file.mendable);
    const skipped = result?.skipped ?? [];

    return <Flex vertical>
        <Flex align="center" gap={8} wrap style={{ padding: "4px 8px" }}>
            <Button size="small" icon={<ReloadOutlined/>} onClick={check} loading={loading}>Check again</Button>
            {result && <Text type="secondary">
                {notWellFormed.length > 0
                    ? `${notWellFormed.length} of ${result.checked} XML file(s) not well-formed`
                    : `All ${result.checked} XML file(s) well-formed`}
            </Text>}
            {skipped.length > 0 && <Tooltip title={skipped.map(file => <div key={file.path}>{file.path}: {file.reason}</div>)}>
                <Text type="warning">{skipped.length} not checked</Text>
            </Tooltip>}
            {mendable.length > 0 && <Tooltip title="Repair the XHTML files that are not well-formed, as Sigil's Mend: the changes are shown before they are written">
                <Button size="small" icon={<MedicineBoxOutlined/>} onClick={() => setMendFiles(mendable)}>
                    Mend {mendable.length} file(s)…
                </Button>
            </Tooltip>}
        </Flex>
        <ProblemList
            problems={result?.problems ?? []}
            loading={loading}
            emptyText={result ? "Every XML file is well-formed" : "Not checked yet"}
        />
        <MendModal files={mendFiles} onClose={() => setMendFiles(null)} onApplied={check}/>
    </Flex>;
}
