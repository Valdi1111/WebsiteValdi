import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import {
    blockEnd,
    dropInTree,
    entriesFromHeadings,
    fromTree,
    headingKey,
    indent,
    move,
    newEntry,
    outdent,
    payloadOf,
    removeBlock,
    toTree,
} from "@BooksBundle/components/editor/tocEntries";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import {
    ArrowDownOutlined,
    ArrowUpOutlined,
    CloseOutlined,
    DeleteOutlined,
    ExclamationCircleFilled,
    FileTextOutlined,
    MenuFoldOutlined,
    MenuUnfoldOutlined,
    PlusOutlined,
    ReloadOutlined,
    SaveOutlined,
    SubnodeOutlined,
    ThunderboltOutlined,
    UnorderedListOutlined,
    WarningFilled,
} from "@ant-design/icons";
import { Alert, App, Button, Card, Drawer, Empty, Flex, Form, Input, Select, Skeleton, Space, Table, Tag, Tooltip, Tree, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

const LEVELS = [1, 2, 3, 4, 5, 6].map(level => ({ value: level, label: `Up to h${level}` }));

/**
 * The table of contents editor of the EPUB editor (README §6.12), like Sigil's, in a drawer on the right:
 * - the table of contents of the book (from the nav, or the NCX of an EPUB 2) as a tree: titles, targets (a file and
 *   an id of it), indent and outdent, order (also by drag and drop), entries added and removed;
 * - "Generate from headings": the headings h1–h6 of the pages of the spine, each with a checkbox, up to a level; the
 *   proposal goes into the tree below, where it can be changed, and nothing is written before Save;
 * - Save writes the nav and the NCX (and the ids the new entries need in their headings) with runChange(), so the
 *   open tabs of those files reload.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 */
export default function TocDrawer({ open, onClose }) {
    const api = useBackendApi();
    const { bookId, flushAll, runChange } = useEditor();
    const { message, modal } = App.useApp();
    const { isMobile, size, resizable } = useDrawerSize("min(1100px, 95vw)");

    const [toc, setToc] = React.useState(null);
    const [entries, setEntries] = React.useState([]);
    const [dirty, setDirty] = React.useState(false);
    const [selectedKey, setSelectedKey] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [saving, setSaving] = React.useState(false);
    const [generating, setGenerating] = React.useState(false);
    const [proposal, setProposal] = React.useState(null);
    // path => {loading, anchors, truncated, error}: the ids of the files, asked for when an entry points to them
    const [anchors, setAnchors] = React.useState({});

    const showToc = React.useCallback(data => {
        setToc(data);
        setEntries(data.entries.map(entry => newEntry({ ...entry, heading_index: null, heading_text: null })));
        setDirty(false);
        setSelectedKey(null);
        // The pages may have new ids
        setAnchors({});
    }, []);

    const load = React.useCallback(() => {
        setLoading(true);
        setError(null);
        setProposal(null);
        flushAll()
            .then(() => api.editor().request(bookId, "GET", "/toc"))
            .then(res => showToc(res.data), err => setError(err.response?.data?.detail ?? err.message))
            .finally(() => setLoading(false));
    }, [api, bookId, flushAll, showToc]);

    React.useEffect(() => {
        if (open) {
            load();
        } else {
            setToc(null);
            setProposal(null);
        }
    }, [open, load]);

    const changeEntries = React.useCallback(next => {
        if (next) {
            setEntries(next);
            setDirty(true);
        }
    }, []);

    const generate = React.useCallback(() => {
        setGenerating(true);
        flushAll()
            .then(() => api.editor().request(bookId, "POST", "/toc/generate"))
            .then(res => setProposal({ ...res.data, generation: Date.now() }), err => message.error(err.response?.data?.detail ?? err.message))
            .finally(() => setGenerating(false));
    }, [api, bookId, flushAll, message]);

    /**
     * Runs then() at once, or after a confirmation when the entries have changes not written yet
     */
    const unlessDirty = React.useCallback((then, okText) => {
        if (!dirty) {
            then();
            return;
        }
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: "Discard the changes to the table of contents?",
            content: "They are not written into the book's nav and NCX yet.",
            okText,
            okButtonProps: { danger: true },
            onOk: then,
        });
    }, [dirty, modal]);

    const close = React.useCallback(() => unlessDirty(onClose, "Discard"), [unlessDirty, onClose]);
    // Not load itself, which replaces the entries
    const reload = React.useCallback(() => unlessDirty(load, "Read again"), [unlessDirty, load]);

    const save = React.useCallback(() => {
        if (entries.length === 0) {
            message.error("The table of contents needs at least one entry.");
            return;
        }
        const invalid = entries.find(entry => entry.title.trim() === "" || !entry.path);
        if (invalid) {
            setSelectedKey(invalid.key);
            message.error(invalid.title.trim() === "" ? "Every entry needs a title." : `"${invalid.title}" has no target: choose a file.`);
            return;
        }
        setSaving(true);
        runChange(() => api.editor().request(bookId, "PUT", "/toc", payloadOf(toc.etag, entries)))
            .then(data => {
                showToc(data.result.toc);
                const added = data.result.ids_added.length;
                message.success(`Table of contents written${added > 0 ? `, ${added} id(s) added to headings` : ""}`);
                data.result.warnings.forEach(warning => message.warning(warning, 8));
            }, err => {
                if (err.response?.status === 409) {
                    modal.confirm({
                        icon: <ExclamationCircleFilled/>,
                        title: "The nav or the NCX changed",
                        content: "One of them was changed (in its tab?) since the table of contents was read. Read it again? The changes made here are lost.",
                        okText: "Read again",
                        onOk: load,
                    });
                    return;
                }
                message.error(err.response?.data?.detail ?? err.message ?? "The table of contents could not be written.");
            })
            .finally(() => setSaving(false));
    }, [entries, toc, runChange, api, bookId, showToc, message, modal, load]);

    // The ids of the file of the selected entry, asked for once
    const selected = entries.find(entry => entry.key === selectedKey) ?? null;
    const selectedPath = selected?.path ?? null;
    React.useEffect(() => {
        if (!open || !selectedPath || anchors[selectedPath]) {
            return;
        }
        setAnchors(current => ({ ...current, [selectedPath]: { loading: true, anchors: [], truncated: false, error: null } }));
        api.editor().request(bookId, "GET", `/toc/anchors/${api.editor().encodePath(selectedPath)}`).then(
            res => setAnchors(current => ({ ...current, [selectedPath]: { loading: false, anchors: res.data.anchors, truncated: res.data.truncated, error: null } })),
            err => setAnchors(current => ({ ...current, [selectedPath]: { loading: false, anchors: [], truncated: false, error: err.response?.data?.detail ?? err.message } })),
        );
    }, [open, selectedPath, anchors, api, bookId]);

    const targets = [toc?.nav?.path, toc?.ncx?.path].filter(Boolean).map(baseName);

    return <Drawer
        open={open}
        onClose={close}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        title={<Space><UnorderedListOutlined/>Table of contents</Space>}
        extra={<Space wrap>
            <Button icon={<ThunderboltOutlined/>} onClick={generate} loading={generating} disabled={!toc || saving} aria-label="Generate from headings">
                {isMobile ? null : "Generate from headings"}
            </Button>
            <Tooltip title="Read the table of contents again from the working copy"><Button icon={<ReloadOutlined/>} onClick={reload} disabled={loading || saving} aria-label="Reload"/></Tooltip>
        </Space>}
        footer={<Flex justify="end" gap={8}>
            <Button onClick={close} disabled={saving}>Cancel</Button>
            <Button type="primary" icon={<SaveOutlined/>} onClick={save} loading={saving} disabled={!toc || !dirty}>Save</Button>
        </Flex>}
        styles={{ body: { display: "flex", flexDirection: "column", gap: 12 } }}
    >
        {error && <Alert type="error" showIcon title="The table of contents cannot be read" description={error}/>}
        {!error && (loading || !toc) ? <Skeleton active paragraph={{ rows: 10 }}/> : toc && <>
            <Text type="secondary">
                {targets.length > 0
                    ? `Read from ${toc.source === "ncx" ? baseName(toc.ncx.path) : baseName(toc.nav?.path ?? "")}; Save writes ${targets.join(" and ")}.`
                    : "The book has neither a nav nor an NCX: the table of contents cannot be written here."}
            </Text>
            {toc.nav?.error && <Alert type="error" showIcon title={`${baseName(toc.nav.path)} cannot be changed`} description={toc.nav.error}/>}
            {toc.ncx?.error && <Alert type="error" showIcon title={`${baseName(toc.ncx.path)} cannot be changed`} description={toc.ncx.error}/>}
            {toc.warnings.map(warning => <Alert key={warning} type="warning" showIcon title={warning}/>)}
            {/* A new generation is a new list: its boxes start from its own headings, not the previous list's */}
            {proposal && <HeadingProposal
                key={proposal.generation}
                proposal={proposal}
                onUse={next => {
                    changeEntries(next);
                    setSelectedKey(null);
                    setProposal(null);
                }}
                onClose={() => setProposal(null)}
            />}
            <TocTree
                entries={entries}
                onChange={changeEntries}
                selectedKey={selectedKey}
                onSelect={setSelectedKey}
                anchors={anchors}
            />
        </>}
    </Drawer>;
}

/**
 * The headings proposed for the table of contents: a checkbox each (Sigil's class "sigil_not_in_toc" unchecked), a
 * level up to which they are taken; "Use these headings" puts them into the tree, replacing its entries
 */
function HeadingProposal({ proposal, onUse, onClose }) {
    const { openAt } = useEditor();
    const { token } = theme.useToken();
    const [maxLevel, setMaxLevel] = React.useState(6);
    const [checked, setChecked] = React.useState(() => new Set(proposal.headings.filter(heading => !heading.excluded).map(headingKey)));
    const used = proposal.headings.filter(heading => heading.level <= maxLevel && checked.has(headingKey(heading))).length;

    const columns = [
        {
            key: "level",
            title: "Level",
            width: 70,
            render: (_, heading) => <Tag>{`h${heading.level}`}</Tag>,
        },
        {
            key: "title",
            title: "Heading",
            render: (_, heading) => <span style={{ paddingInlineStart: (heading.level - 1) * 12 }}>
                {heading.title || <Text type="secondary">(no text)</Text>}
            </span>,
        },
        {
            key: "file",
            title: "File",
            width: 180,
            ellipsis: { showTitle: false },
            render: (_, heading) => <Tooltip title={`${heading.path}, line ${heading.line}`} mouseEnterDelay={0.6}>
                <Typography.Link onClick={() => openAt(heading.path, { line: heading.line })}>{baseName(heading.path)}</Typography.Link>
            </Tooltip>,
        },
        {
            key: "id",
            title: "Id",
            width: 130,
            ellipsis: true,
            render: (_, heading) => heading.id ?? <Tooltip title="Added to the heading at Save, if the entry is kept"><Text type="secondary">{`+ ${heading.new_id}`}</Text></Tooltip>,
        },
    ];

    return <Card
        size="small"
        title={`Headings of the pages (${proposal.headings.length})`}
        extra={<Space wrap>
            <Select size="small" value={maxLevel} onChange={setMaxLevel} options={LEVELS} style={{ width: 110 }}/>
            <Button size="small" type="primary" disabled={used === 0} onClick={() => onUse(entriesFromHeadings(proposal.headings, checked, maxLevel))}>
                {`Use ${used} heading(s)`}
            </Button>
            <Button size="small" type="text" icon={<CloseOutlined/>} onClick={onClose} aria-label="Close the headings"/>
        </Space>}
        styles={{ body: { padding: 0 } }}
    >
        {proposal.skipped.length > 0 && <Alert
            type="warning"
            showIcon
            banner
            title={`${proposal.skipped.length} page(s) skipped`}
            description={<ul style={{ margin: 0, paddingInlineStart: 16 }}>
                {proposal.skipped.map(page => <li key={page.path}><Text code>{baseName(page.path)}</Text> {page.reason}</li>)}
            </ul>}
        />}
        <Table
            size="small"
            rowKey={headingKey}
            dataSource={proposal.headings}
            columns={columns}
            pagination={false}
            scroll={{ x: 640, y: 280 }}
            locale={{ emptyText: <Empty description="The pages of the spine have no headings"/> }}
            onRow={heading => ({ style: heading.level > maxLevel ? { color: token.colorTextDisabled } : undefined })}
            rowSelection={{
                selectedRowKeys: [...checked],
                onChange: keys => setChecked(new Set(keys)),
                getCheckboxProps: heading => ({ disabled: heading.level > maxLevel }),
            }}
        />
    </Card>;
}

/**
 * The entries as a tree, with the buttons that change the selected one, and its title and target beside it
 */
function TocTree({ entries, onChange, selectedKey, onSelect, anchors }) {
    const { filesByPath } = useEditor();
    const { modal } = App.useApp();
    const { token } = theme.useToken();
    const [collapsed, setCollapsed] = React.useState(() => new Set());
    const tree = React.useMemo(() => toTree(entries), [entries]);
    const index = entries.findIndex(entry => entry.key === selectedKey);
    const selected = index >= 0 ? entries[index] : null;

    const expandedKeys = entries.filter((entry, position) => entries[position + 1]?.depth > entry.depth && !collapsed.has(entry.key)).map(entry => entry.key);
    const firstPage = [...filesByPath.values()].find(file => file.group === "text")?.path ?? null;

    const add = child => {
        const entry = newEntry({
            title: "New entry",
            path: selected?.path ?? firstPage,
            depth: selected ? selected.depth + (child ? 1 : 0) : 1,
        });
        const at = selected ? (child ? index + 1 : blockEnd(entries, index)) : entries.length;
        onChange([...entries.slice(0, at), entry, ...entries.slice(at)]);
        onSelect(entry.key);
    };
    const remove = () => {
        const doRemove = () => {
            const next = removeBlock(entries, index);
            onChange(next);
            onSelect(next[Math.min(index, next.length - 1)]?.key ?? null);
        };
        const children = blockEnd(entries, index) - index - 1;
        if (children > 0) {
            modal.confirm({ title: `Remove "${selected.title}" and its ${children} sub-entr${children === 1 ? "y" : "ies"}?`, okText: "Remove", okButtonProps: { danger: true }, onOk: doRemove });
        } else {
            doRemove();
        }
    };
    const update = fields => {
        if (Object.keys(fields).some(field => fields[field] !== selected[field])) {
            onChange(entries.map(entry => entry.key === selectedKey ? { ...entry, ...fields } : entry));
        }
    };

    const actions = [
        { key: "add", title: "Add an entry after this one", icon: <PlusOutlined/>, run: () => add(false), enabled: true },
        { key: "child", title: "Add a sub-entry", icon: <SubnodeOutlined/>, run: () => add(true), enabled: selected !== null },
        { key: "up", title: "Move up", icon: <ArrowUpOutlined/>, run: () => onChange(move(entries, index, -1)), enabled: selected !== null && move(entries, index, -1) !== null },
        { key: "down", title: "Move down", icon: <ArrowDownOutlined/>, run: () => onChange(move(entries, index, 1)), enabled: selected !== null && move(entries, index, 1) !== null },
        { key: "outdent", title: "One level up", icon: <MenuFoldOutlined/>, run: () => onChange(outdent(entries, index)), enabled: selected !== null && outdent(entries, index) !== null },
        { key: "indent", title: "One level down (under the entry before)", icon: <MenuUnfoldOutlined/>, run: () => onChange(indent(entries, index)), enabled: selected !== null && indent(entries, index) !== null },
        { key: "remove", title: "Remove (with its sub-entries)", icon: <DeleteOutlined/>, run: remove, enabled: selected !== null, danger: true },
    ];

    return <Flex gap={16} wrap style={{ alignItems: "flex-start" }}>
        <Flex vertical gap={8} style={{ flex: "1 1 340px", minWidth: 0 }}>
            <Space.Compact>
                {actions.map(action => <Tooltip key={action.key} title={action.title}>
                    <Button icon={action.icon} onClick={action.run} disabled={!action.enabled} danger={action.danger} aria-label={action.title}/>
                </Tooltip>)}
            </Space.Compact>
            {entries.length === 0
                ? <Empty description="No entries: add one, or generate them from the headings"/>
                : <Tree
                    treeData={tree}
                    draggable={{ icon: false }}
                    blockNode
                    showLine
                    selectedKeys={selectedKey ? [selectedKey] : []}
                    onSelect={keys => onSelect(keys[0] ?? null)}
                    expandedKeys={expandedKeys}
                    onExpand={(_, { node, expanded }) => setCollapsed(current => {
                        const next = new Set(current);
                        expanded ? next.delete(node.key) : next.add(node.key);
                        return next;
                    })}
                    onDrop={info => onChange(fromTree(dropInTree(tree, info)))}
                    titleRender={node => <Flex gap={6} align="baseline" style={{ minWidth: 0 }}>
                        {!node.entry.path && <Tooltip title="No target"><WarningFilled style={{ color: token.colorWarning }}/></Tooltip>}
                        {node.entry.path && !filesByPath.has(node.entry.path) && <Tooltip title="The book has no such file"><WarningFilled style={{ color: token.colorError }}/></Tooltip>}
                        <Text ellipsis style={{ minWidth: 0 }}>{node.entry.title || "(no title)"}</Text>
                        {node.entry.path && <Text type="secondary" ellipsis style={{ fontSize: token.fontSizeSM, flexShrink: 1, minWidth: 0 }}>
                            {`${baseName(node.entry.path)}${node.entry.fragment ? `#${node.entry.fragment}` : ""}`}
                        </Text>}
                    </Flex>}
                />}
        </Flex>
        <div style={{ flex: "1 1 300px", minWidth: 0 }}>
            {selected
                ? <EntryForm key={selected.key} entry={selected} onChange={update} anchors={selected.path ? anchors[selected.path] : null}/>
                : <Text type="secondary">Select an entry to change its title and its target. Drag the entries to move them.</Text>}
        </div>
    </Flex>;
}

/**
 * The title and the target of an entry: a page of the book, and an id of it (the top of the page without one)
 */
function EntryForm({ entry, onChange, anchors }) {
    const { filesByPath, openAt } = useEditor();
    const pages = [...filesByPath.values()].filter(file => file.group === "text");
    const fileOptions = pages.map(file => ({ value: file.path, label: baseName(file.path), title: file.path }));
    if (entry.path && !filesByPath.has(entry.path)) {
        fileOptions.unshift({ value: entry.path, label: `${baseName(entry.path)} (not in the book)`, title: entry.path });
    }

    const anchorOptions = (anchors?.anchors ?? []).map(anchor => ({
        value: anchor.id,
        label: `${anchor.id} · ${anchor.tag}${anchor.text ? `: ${anchor.text}` : ""}`,
    }));
    if (entry.fragment && !anchorOptions.some(option => option.value === entry.fragment)) {
        anchorOptions.unshift({
            value: entry.fragment,
            label: entry.heading_index !== null && entry.heading_index !== undefined
                ? `${entry.fragment} · new, added to the heading "${entry.heading_text}"`
                : `${entry.fragment} · not found in the page`,
        });
    }

    return <Form layout="vertical">
        <Form.Item label="Title" validateStatus={entry.title.trim() === "" ? "error" : undefined} help={entry.title.trim() === "" ? "A title." : undefined}>
            <Input value={entry.title} onChange={event => onChange({ title: event.target.value })}/>
        </Form.Item>
        <Form.Item label="File" validateStatus={entry.path ? undefined : "warning"} help={entry.path ? undefined : "Choose the page this entry opens."}>
            <Flex gap={8}>
                <Select
                    value={entry.path ?? undefined}
                    options={fileOptions}
                    onChange={path => onChange({ path, fragment: null, heading_index: null, heading_text: null })}
                    showSearch={{ optionFilterProp: "title" }}
                    placeholder="A page of the book"
                    style={{ flex: 1, minWidth: 0 }}
                />
                <Tooltip title="Open the file">
                    <Button icon={<FileTextOutlined/>} disabled={!entry.path || !filesByPath.has(entry.path)} onClick={() => openAt(entry.path)} aria-label="Open the file"/>
                </Tooltip>
            </Flex>
        </Form.Item>
        <Form.Item
            label="Position in the file"
            help={anchors?.error ?? (anchors?.truncated ? "Only the first ids of the page are listed." : undefined)}
            validateStatus={anchors?.error ? "warning" : undefined}
        >
            <Select
                value={entry.fragment ?? undefined}
                options={anchorOptions}
                onChange={fragment => onChange(fragment === entry.fragment ? {} : { fragment: fragment ?? null, heading_index: null, heading_text: null })}
                allowClear
                showSearch={{ optionFilterProp: "label" }}
                loading={anchors?.loading}
                disabled={!entry.path}
                placeholder="The top of the file"
                virtual
            />
        </Form.Item>
    </Form>;
}
