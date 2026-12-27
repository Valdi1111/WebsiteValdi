import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import CssCleanupModal from "@BooksBundle/components/editor/CssCleanupModal";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { useFileOperations } from "@BooksBundle/components/editor/FileOperations";
import ProblemList from "@BooksBundle/components/editor/ProblemList";
import { formatBytes } from "@CoreBundle/format-utils";
import { ClearOutlined, DeleteOutlined, ReloadOutlined, WarningFilled } from "@ant-design/icons";
import { Alert, App, Badge, Button, Empty, Flex, Table, Tabs, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The reports of the whole book (GET …/editor/reports, README §6.16): {links: {broken, not_checked}, files:
 * {available, reason, certain, unused, unread}, classes: {unused, undefined, defined, used, certain, unread,
 * style_problems}, scripts, skipped, not_well_formed, checked}. It reads the working copy: write the pending tabs
 * first (flushAll).
 *
 * @returns {Promise<object>}
 */
export function fetchReports(api, bookId) {
    return api.editor().request(bookId, "GET", "/reports").then(res => res.data);
}

/**
 * "Showing the first N of M" under a list the server cut ({rows, total, capped})
 */
function CappedNote({ list }) {
    if (!list?.capped) {
        return null;
    }
    return <Text type="secondary" style={{ display: "block", padding: "4px 8px" }}>
        Showing the first {list.rows.length} of {list.total}.
    </Text>;
}

/**
 * The files that could not be read, or are not well-formed, and why: each opens at its first line
 *
 * @param {Array<{path: string, reason: string}>} files
 */
function UnreadFiles({ files }) {
    const { openAt } = useEditor();
    return <ul style={{ margin: "4px 0 0", paddingInlineStart: 20 }}>
        {files.slice(0, 10).map(file => <li key={file.path}>
            <Typography.Link onClick={() => openAt(file.path, { line: 1, column: 1 })}>{baseName(file.path)}</Typography.Link>
            <Text type="secondary">: {file.reason}</Text>
        </li>)}
        {files.length > 10 && <li><Text type="secondary">and {files.length - 10} more</Text></li>}
    </ul>;
}

/**
 * The broken links (a missing file, a fragment its page does not have) and the fragments not checked (their page
 * could not be read or is not well-formed), in a ProblemList: a click opens the file at the link
 */
function BrokenLinks({ links, loading, checked }) {
    const problems = React.useMemo(() => [
        ...(links?.broken.rows ?? []).map(row => ({ ...row, severity: "error" })),
        ...(links?.not_checked.rows ?? []).map(row => ({ ...row, severity: "warning" })),
    ], [links]);
    return <>
        <ProblemList problems={problems} loading={loading} emptyText={checked ? "No broken link" : "Not checked yet"}/>
        <CappedNote list={links?.broken}/>
        <CappedNote list={links?.not_checked}/>
    </>;
}

/**
 * The files nothing uses, each with a box; "Delete selected…" opens the delete of the file operations (its dialog
 * lists the references left first, README §6.10). Offered only when the report is sure: every file in use was read
 * and is well-formed. The files whose name a used file holds where no reference was found are listed apart, as maybe
 * used, without a box.
 */
function UnusedFiles({ files, scripts, loading, onDelete }) {
    const { filesByPath, openAt } = useEditor();
    const [selected, setSelected] = React.useState([]);
    // The files deleted since the check (by this panel or the Book Browser) leave the list
    const rows = React.useMemo(() => (files?.unused ?? []).filter(file => filesByPath.has(file.path)), [files, filesByPath]);
    const maybeUsed = React.useMemo(() => (files?.maybe_used ?? []).filter(file => filesByPath.has(file.path)), [files, filesByPath]);
    const selectable = Boolean(files?.available && files.certain);
    const ticked = selected.filter(path => rows.some(row => row.path === path));

    React.useEffect(() => setSelected([]), [files]);

    if (files && !files.available) {
        return <Alert type="info" showIcon title="Unused files cannot be listed" description={files.reason} style={{ margin: 8 }}/>;
    }
    const columns = [
        {
            key: "file",
            title: "File",
            ellipsis: { showTitle: false },
            render: (_, file) => <Tooltip title={file.path} mouseEnterDelay={0.6}>
                <Typography.Link onClick={() => openAt(file.path, { line: 1, column: 1 })}>{baseName(file.path)}</Typography.Link>
            </Tooltip>,
        },
        { key: "type", title: "Type", width: 180, ellipsis: true, render: (_, file) => <Text type="secondary">{file.media_type}</Text> },
        { key: "size", title: "Size", width: 90, render: (_, file) => formatBytes(file.size) },
        {
            key: "referenced",
            title: "Only used by",
            width: 220,
            ellipsis: { showTitle: false },
            render: (_, file) => file.referenced_by.length > 0 && <Tooltip title={file.referenced_by.join(", ")} mouseEnterDelay={0.6}>
                <Text type="secondary">{file.referenced_by.map(baseName).join(", ")}</Text>
            </Tooltip>,
        },
    ];
    return <Flex vertical gap={4}>
        {files && !files.certain && <Alert
            type="warning"
            showIcon
            title="Not sure: no file is offered for deletion"
            description={<>
                Some files in use could not be read or are not well-formed, and may use any of these. Repair them
                (Mend) or fix their encoding, then check again.
                <UnreadFiles files={files.unread}/>
            </>}
            style={{ margin: "4px 8px" }}
        />}
        {scripts?.length > 0 && <Alert
            type="warning"
            showIcon
            title={`The book has ${scripts.length} script(s): ${scripts.slice(0, 3).map(baseName).join(", ")}${scripts.length > 3 ? "…" : ""}`}
            description="A script may load files by names no report can see: check before deleting."
            style={{ margin: "4px 8px" }}
        />}
        {selectable && rows.length > 0 && <Flex align="center" gap={8} style={{ padding: "0 8px" }}>
            <Button
                size="small"
                danger
                icon={<DeleteOutlined/>}
                disabled={ticked.length === 0}
                onClick={() => onDelete(ticked)}
            >
                Delete selected ({ticked.length})…
            </Button>
            <Text type="secondary">The delete shows what still refers to them first.</Text>
        </Flex>}
        <Table
            size="small"
            rowKey="path"
            columns={columns}
            dataSource={rows}
            loading={loading}
            pagination={false}
            scroll={{ x: 720 }}
            sticky
            rowSelection={selectable ? { selectedRowKeys: ticked, onChange: keys => setSelected(keys) } : undefined}
            locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={files ? "Every file is used" : "Not checked yet"}/> }}
        />
        {maybeUsed.length > 0 && <>
            <Text type="secondary" style={{ padding: "8px 8px 0" }}>
                <WarningFilled/> Maybe used: nothing refers to these files, but a file in use names them where no
                reference was found (image-set(), longdesc, a script…). They are not offered for deletion.
            </Text>
            <Table
                size="small"
                rowKey="path"
                columns={[
                    ...columns,
                    {
                        key: "mentioned",
                        title: "Named in",
                        width: 220,
                        ellipsis: { showTitle: false },
                        render: (_, file) => <Tooltip title={file.mentioned_by.join(", ")} mouseEnterDelay={0.6}>
                            <Text type="secondary">{file.mentioned_by.map(baseName).join(", ")}</Text>
                        </Tooltip>,
                    },
                ]}
                dataSource={maybeUsed}
                pagination={false}
                scroll={{ x: 920 }}
            />
        </>}
    </Flex>;
}

/**
 * A list of classes, one row per class and file: the class, the file, the line (a click opens the file there), and
 * how many times a page uses it (count)
 */
function ClassTable({ list, loading, checked, emptyText, withCount = false }) {
    const { openAt } = useEditor();
    const rows = React.useMemo(() => (list?.rows ?? []).map((row, index) => ({ ...row, key: index })), [list]);
    const columns = [
        {
            key: "class",
            title: "Class",
            ellipsis: true,
            sorter: (a, b) => a.class.localeCompare(b.class),
            render: (_, row) => <Text code>{row.class}</Text>,
        },
        {
            key: "file",
            title: "File",
            width: 220,
            ellipsis: { showTitle: false },
            render: (_, row) => <Tooltip title={row.path} mouseEnterDelay={0.6}><span>{baseName(row.path)}</span></Tooltip>,
        },
        { key: "line", title: "Line", width: 80, render: (_, row) => `${row.line}:${row.column}` },
        ...(withCount ? [{ key: "count", title: "Uses", width: 70, render: (_, row) => row.count }] : []),
    ];
    return <>
        <Table
            size="small"
            rowKey="key"
            columns={columns}
            dataSource={rows}
            loading={loading}
            pagination={false}
            scroll={{ x: 560 }}
            sticky
            locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={checked ? emptyText : "Not checked yet"}/> }}
            onRow={row => ({ onClick: () => openAt(row.path, { line: row.line, column: row.column }), style: { cursor: "pointer" } })}
        />
        <CappedNote list={list}/>
    </>;
}

/**
 * The classes the selectors mention that no page uses, with the warnings: pages not read or not well-formed (the
 * list is not sure), scripts (which may set classes), style sheets CSS reads with errors; and "Remove N unused
 * rule(s)…" (CssCleanupModal), while the list is sure
 */
function UnusedClasses({ classes, scripts, loading, checked, onCleanup }) {
    let cleanupHint = "Remove the rules whose every selector needs a class that no page uses: the changes are shown first";
    if (classes && !classes.certain) {
        cleanupHint = "Not while some pages could not be read or are not well-formed";
    } else if (classes && !classes.removable_rules) {
        cleanupHint = "No rule of the style sheets has only unused classes (the <style> elements of the pages are not changed)";
    }
    const problems = React.useMemo(() => (classes?.style_problems ?? []).map(problem => ({ ...problem, severity: "warning" })), [classes]);
    return <Flex vertical gap={4}>
        <Text type="secondary" style={{ padding: "4px 8px 0" }}>
            Classes mentioned by the selectors of the style sheets and of the &lt;style&gt; elements, that no page uses
            in a class attribute.
        </Text>
        {classes && !classes.certain && <Alert
            type="warning"
            showIcon
            title="Not sure: some pages could not be read or are not well-formed"
            description={<>They may use any of these classes.<UnreadFiles files={classes.unread}/></>}
            style={{ margin: "4px 8px" }}
        />}
        {scripts?.length > 0 && <Text type="warning" style={{ padding: "0 8px" }}>
            <WarningFilled/> The book has scripts, which may set classes no report can see.
        </Text>}
        {classes && <Flex style={{ padding: "0 8px" }}>
            <Tooltip title={cleanupHint}>
                <Button size="small" icon={<ClearOutlined/>} disabled={!classes.certain || !classes.removable_rules} onClick={onCleanup}>
                    Remove {classes.removable_rules || ""} unused rule(s)…
                </Button>
            </Tooltip>
        </Flex>}
        <ClassTable list={classes?.unused} loading={loading} checked={checked} emptyText="Every class is used"/>
        {problems.length > 0 && <>
            <Text type="warning" style={{ padding: "4px 8px 0" }}>
                <WarningFilled/> {problems.length} error(s) in the style sheets, read as CSS reads them:
            </Text>
            <ProblemList problems={problems}/>
        </>}
    </Flex>;
}

/**
 * The "Reports" panel of the editor (README §6.16), like Sigil's reports: the broken links, the unused files (with
 * their delete), the unused CSS classes (with the cleanup of the unused rules) and the classes no selector mentions,
 * each in a tab; "Check again"; the files that could not be read. It writes the pending tabs before asking the server.
 *
 * @param {*} [request] checks the book again when it changes (the Tools menu can set it to Date.now() at each click)
 */
export default function ReportsPanel({ request }) {
    const api = useBackendApi();
    const { bookId, filesByPath, flushAll, openAt } = useEditor();
    const { message } = App.useApp();
    const [result, setResult] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [tab, setTab] = React.useState("links");
    const { actions, element } = useFileOperations({ selected: null, onOpen: file => openAt(file.path) });
    const [cleanupOpen, setCleanupOpen] = React.useState(false);
    // The files asked to be deleted: once they are gone, the book is checked again
    const deleting = React.useRef(null);

    const check = React.useCallback(() => {
        setLoading(true);
        return flushAll()
            .catch(() => message.warning("A tab could not be written: the reports read the files as the working copy has them."))
            .then(() => fetchReports(api, bookId))
            .then(data => {
                setResult(data);
                setError(null);
            }, err => setError(err.response?.data?.detail ?? err.message ?? "The book could not be checked."))
            .finally(() => setLoading(false));
    }, [api, bookId, flushAll, message]);

    React.useEffect(() => {
        check();
    }, [check, request]);

    React.useEffect(() => {
        if (deleting.current && deleting.current.every(path => !filesByPath.has(path))) {
            deleting.current = null;
            check();
        }
    }, [filesByPath, check]);

    const remove = React.useCallback(paths => {
        deleting.current = paths;
        actions.remove(paths);
    }, [actions]);

    const links = result?.links;
    const unusedFiles = [...(result?.files?.unused ?? []), ...(result?.files?.maybe_used ?? [])].filter(file => filesByPath.has(file.path));
    const skipped = result?.skipped ?? [];
    const notWellFormed = result?.not_well_formed ?? [];
    const count = (number, warn = false) => <Badge count={number} showZero={false} overflowCount={9999} color={warn ? "orange" : "gray"} size="small" style={{ marginInlineStart: 6 }}/>;

    const items = [
        {
            key: "links",
            label: <>Broken links{count(links?.broken.total ?? 0, true)}</>,
            children: <BrokenLinks links={links} loading={loading} checked={result !== null}/>,
        },
        {
            key: "files",
            label: <>Unused files{count(unusedFiles.length)}</>,
            children: <UnusedFiles files={result?.files} scripts={result?.scripts} loading={loading} onDelete={remove}/>,
        },
        {
            key: "classes",
            label: <>Unused classes{count(result?.classes.unused.total ?? 0)}</>,
            children: <UnusedClasses
                classes={result?.classes}
                scripts={[...(result?.scripts ?? []), ...(result?.inline_scripts ?? [])]}
                loading={loading}
                checked={result !== null}
                onCleanup={() => setCleanupOpen(true)}
            />,
        },
        {
            key: "undefined",
            label: <>Undefined classes{count(result?.classes.undefined.total ?? 0)}</>,
            children: <Flex vertical gap={4}>
                <Text type="secondary" style={{ padding: "4px 8px 0" }}>
                    Classes the pages use that no selector mentions. They are only reported: the pages stay as they are.
                </Text>
                <ClassTable list={result?.classes.undefined} loading={loading} checked={result !== null} emptyText="Every class used has a rule" withCount/>
            </Flex>,
        },
    ];

    return <Flex vertical>
        <Flex align="center" gap={8} wrap style={{ padding: "4px 8px" }}>
            <Button size="small" icon={<ReloadOutlined/>} onClick={check} loading={loading}>Check again</Button>
            {result && <Text type="secondary">
                {result.checked.files} file(s) read, {result.checked.pages} page(s), {result.checked.style_sheets} style sheet(s)
            </Text>}
            {skipped.length > 0 && <Tooltip title={skipped.map(file => <div key={file.path}>{file.path}: {file.reason}</div>)}>
                <Text type="warning"><WarningFilled/> {skipped.length} not read</Text>
            </Tooltip>}
            {notWellFormed.length > 0 && <Tooltip title={notWellFormed.map(path => <div key={path}>{path}</div>)}>
                <Text type="warning"><WarningFilled/> {notWellFormed.length} not well-formed</Text>
            </Tooltip>}
        </Flex>
        {error && <Alert type="error" showIcon title={error} style={{ margin: "0 8px 4px" }}/>}
        <Tabs size="small" activeKey={tab} onChange={setTab} items={items} tabBarStyle={{ margin: "0 8px" }}/>
        {element}
        <CssCleanupModal open={cleanupOpen} onClose={() => setCleanupOpen(false)} onApplied={check}/>
    </Flex>;
}
