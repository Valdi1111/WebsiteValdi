import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { MARC_RELATOR_OPTIONS } from "@BooksBundle/components/editor/marcRelators";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import {
    ArrowDownOutlined,
    ArrowUpOutlined,
    DeleteOutlined,
    ExclamationCircleFilled,
    LockOutlined,
    PlusOutlined,
    ReloadOutlined,
    SaveOutlined,
    TagsOutlined,
} from "@ant-design/icons";
import { Alert, App, AutoComplete, Button, Col, Divider, Drawer, Flex, Form, Input, Row, Skeleton, Space, Tag, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

// The formats the server checks on the values that change (EpubMetadataEditor). The groups of the date are the parts
// isDate() checks: year, month, day, hours, minutes, seconds, offset hours, offset minutes
const DATE_PATTERN = /^(\d{4})(?:-(\d{2})(?:-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-](\d{2}):(\d{2}))?)?)?)?$/;
const LANGUAGE_PATTERN = /^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/;
const ROLE_PATTERN = /^[A-Za-z0-9:._-]{1,50}$/;
const SERIES_INDEX_PATTERN = /^\d{1,4}(\.\d{1,2})?$/;

const daysInMonth = (year, month) => [31, year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][month - 1];

/**
 * Whether a value is a W3CDTF date that exists, as EpubMetadataEditor::isDate() checks it: the pattern alone takes
 * "2021-02-30" or "25:61", which the library cannot read. A year from 1, hours 0-23, minutes and seconds 0-59, a time
 * zone offset within ±14:00. The days of a month from a table: Date.UTC() reads the years 0-99 as 1900-1999.
 *
 * @param {string} text
 */
function isDate(text) {
    const match = DATE_PATTERN.exec(text);
    if (!match) {
        return false;
    }
    const [year, month, day, hours, minutes, seconds, offsetHours, offsetMinutes] = match.slice(1).map(part => part === undefined ? null : Number(part));
    return year >= 1
        && (month === null || (month >= 1 && month <= 12))
        && (day === null || (day >= 1 && day <= daysInMonth(year, month)))
        && (hours === null || (hours <= 23 && minutes <= 59 && (seconds ?? 0) <= 59))
        && (offsetHours === null || (offsetMinutes <= 59 && offsetHours * 60 + offsetMinutes <= 14 * 60));
}

const matches = pattern => text => pattern.test(text);

/**
 * A format rule that accepts the value the book already has: a book often carries values that do not follow the
 * rules ("en_US"), and keeping them must not stop the other changes. The server checks the same way.
 *
 * @param {(text: string) => boolean} isValid
 * @param {string} message
 * @param {(getFieldValue: Function) => ?string} originalOf the value the element had when it was read
 */
function formatRule(isValid, message, originalOf) {
    return ({ getFieldValue }) => ({
        validator: (_, value) => {
            const text = String(value ?? "").trim();
            return text === "" || isValid(text) || text === (originalOf(getFieldValue) ?? null)
                ? Promise.resolve()
                : Promise.reject(new Error(message));
        },
    });
}

/**
 * The value a row of a list had when it was read: by the index of its element, which a move does not change
 */
const originalRow = (rows, getFieldValue, path) => {
    const index = getFieldValue([...path, "index"]);
    return index === null || index === undefined ? null : rows.find(row => row.index === index) ?? null;
};

const clean = value => {
    const text = String(value ?? "").trim();
    return text === "" ? null : text;
};

/**
 * The body of PUT …/metadata from the values of the form (README §6.12): each row with the index of its element (null
 * for a new one), the snake_case keys the server expects
 */
function payloadOf(values, metadata) {
    const person = row => ({ index: row.index ?? null, name: String(row.name ?? "").trim(), role: clean(row.role), file_as: clean(row.file_as) });
    const value = row => ({ index: row.index ?? null, value: String(row.value ?? "").trim() });
    return {
        etag: metadata.etag,
        title: String(values.title ?? "").trim(),
        creators: (values.creators ?? []).map(person),
        contributors: (values.contributors ?? []).map(person),
        languages: (values.languages ?? []).map(value),
        publisher: clean(values.publisher),
        date: clean(values.date),
        description: clean(values.description),
        subjects: (values.subjects ?? []).map(value),
        identifiers: (values.identifiers ?? []).map(row => ({ index: row.index ?? null, value: String(row.value ?? "").trim(), scheme: clean(row.scheme) })),
        rights: clean(values.rights),
        series: clean(values.series),
        series_index: clean(values.series_index),
    };
}

/**
 * The values of the form for the metadata as the server read them
 */
function formValues(metadata) {
    return {
        title: metadata.title ?? "",
        creators: metadata.creators,
        contributors: metadata.contributors,
        languages: metadata.languages,
        publisher: metadata.publisher ?? "",
        date: metadata.date ?? "",
        description: metadata.description ?? "",
        subjects: metadata.subjects,
        identifiers: metadata.identifiers,
        rights: metadata.rights ?? "",
        series: metadata.series ?? "",
        series_index: metadata.series_index ?? "",
    };
}

/**
 * The metadata editor of the EPUB editor (README §6.12), a drawer on the right: the metadata of the package document
 * of the working copy, read when it opens (after the pending tabs are written) and written back with runChange(), so
 * an open tab of the package document reloads. Title, creators and languages first, then the other Dublin Core
 * fields, the contributors and the series.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {(metadata: object) => void} [onSaved] called with the metadata after a write
 */
export default function MetadataDrawer({ open, onClose, onSaved }) {
    const api = useBackendApi();
    const { bookId, flushAll, runChange } = useEditor();
    const { message, modal } = App.useApp();
    const { size, resizable } = useDrawerSize("min(820px, 95vw)");
    const [form] = Form.useForm();
    const [metadata, setMetadata] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [saving, setSaving] = React.useState(false);

    const load = React.useCallback(() => {
        setLoading(true);
        setError(null);
        // The tabs first: the metadata are read from what the user sees
        flushAll()
            .then(() => api.editor().request(bookId, "GET", "/metadata"))
            .then(res => setMetadata(res.data), err => setError(err.response?.data?.detail ?? err.message))
            .finally(() => setLoading(false));
    }, [api, bookId, flushAll]);

    React.useEffect(() => {
        if (open) {
            load();
        } else {
            setMetadata(null);
        }
    }, [open, load]);

    /**
     * Runs then() at once, or after a confirmation when the form has changes not written yet: what would be sent,
     * compared with what was read (a row added then removed is no change)
     */
    const unlessDirty = React.useCallback((then, okText) => {
        const dirty = metadata !== null && !loading && !error
            && JSON.stringify(payloadOf(form.getFieldsValue(true), metadata)) !== JSON.stringify(payloadOf(formValues(metadata), metadata));
        if (!dirty) {
            then();
            return;
        }
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: "Discard the changes to the metadata?",
            content: "They are not written into the working copy yet.",
            okText,
            okButtonProps: { danger: true },
            onOk: then,
        });
    }, [metadata, loading, error, form, modal]);

    const close = React.useCallback(() => unlessDirty(onClose, "Discard"), [unlessDirty, onClose]);
    // Not load itself: the metadata read again have the same etag, and the form would be reset without a word
    const reload = React.useCallback(() => unlessDirty(load, "Read again"), [unlessDirty, load]);

    const save = React.useCallback(() => {
        form.validateFields().then(() => {
            // The whole store: the rows keep their index, which no field shows
            const values = form.getFieldsValue(true);
            setSaving(true);
            runChange(() => api.editor().request(bookId, "PUT", "/metadata", payloadOf(values, metadata)))
                .then(data => {
                    setMetadata(data.result);
                    message.success(data.changed.length > 0 ? "Metadata written into the working copy" : "Nothing changed");
                    onSaved?.(data.result);
                }, err => {
                    if (err.response?.status === 409) {
                        modal.confirm({
                            icon: <ExclamationCircleFilled/>,
                            title: "The package document changed",
                            content: "It was changed (in its tab?) since the metadata were read. Read them again? The changes made here are lost.",
                            okText: "Read again",
                            onOk: load,
                        });
                        return;
                    }
                    message.error(err.response?.data?.detail ?? err.message ?? "The metadata could not be written.");
                })
                .finally(() => setSaving(false));
        }, () => message.warning("Some fields are not valid."));
    }, [form, runChange, api, bookId, metadata, message, modal, onSaved, load]);

    return <Drawer
        open={open}
        onClose={close}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        title={<Space><TagsOutlined/>Metadata</Space>}
        extra={<Tooltip title="Read the metadata again from the working copy">
            <Button icon={<ReloadOutlined/>} onClick={reload} disabled={loading || saving} aria-label="Reload"/>
        </Tooltip>}
        footer={<Flex justify="end" gap={8}>
            <Button onClick={close} disabled={saving}>Cancel</Button>
            <Button type="primary" icon={<SaveOutlined/>} onClick={save} loading={saving} disabled={!metadata || loading}>Save</Button>
        </Flex>}
    >
        {error && <Alert type="error" showIcon title="The metadata cannot be read" description={error}/>}
        {!error && (loading || !metadata)
            ? <Skeleton active paragraph={{ rows: 10 }}/>
            : metadata && <MetadataForm key={metadata.etag} form={form} metadata={metadata}/>}
    </Drawer>;
}

/**
 * The form of the metadata, built again for each version of the package document (key: its etag)
 */
function MetadataForm({ form, metadata }) {
    const initialValues = React.useMemo(() => formValues(metadata), [metadata]);
    const obfuscated = metadata.font_obfuscation.idpf || metadata.font_obfuscation.adobe;

    // The form instance outlives this <Form> (the drawer keeps it for Save), and a new <Form> keeps the values the
    // instance already holds over its initialValues: without a reset, rows would keep the indexes of the file before
    // a Save (a new row sent again as new, a removed row's index given to another), and a reopened drawer the
    // changes discarded when it was closed
    React.useEffect(() => {
        form.resetFields();
    }, [form, metadata]);

    return <Form form={form} layout="vertical" initialValues={initialValues} requiredMark={false}>
        <Text type="secondary" style={{ display: "block", marginBottom: 16 }}>
            {`${metadata.opf_path} · EPUB ${metadata.version}`}
            {metadata.modified && ` · last modified ${metadata.modified}`}
            {metadata.epub3 && " · a change sets the modification date (dcterms:modified) to now"}
        </Text>
        <Form.Item name="title" label="Title" rules={[{ required: true, whitespace: true, message: "The book needs a title." }]}>
            <Input/>
        </Form.Item>
        <PeopleList name="creators" label="Creators" addLabel="Add a creator" original={metadata.creators}/>
        <ValueList
            name="languages"
            label="Languages"
            addLabel="Add a language"
            placeholder="en, it, pt-BR…"
            minimum={1}
            pattern={LANGUAGE_PATTERN}
            patternMessage="A language tag: en, it, pt-BR…"
            original={metadata.languages}
        />

        <Divider titlePlacement="start">Publication</Divider>
        <Row gutter={16}>
            <Col xs={24} sm={14}>
                <Form.Item name="publisher" label="Publisher"><Input allowClear/></Form.Item>
            </Col>
            <Col xs={24} sm={10}>
                <Form.Item
                    name="date"
                    label="Publication date"
                    tooltip="YYYY, YYYY-MM or YYYY-MM-DD"
                    rules={[formatRule(isDate, "A date written YYYY, YYYY-MM or YYYY-MM-DD.", () => metadata.date)]}
                >
                    <Input allowClear placeholder="YYYY-MM-DD"/>
                </Form.Item>
            </Col>
        </Row>
        <Form.Item name="description" label="Description">
            <Input.TextArea autoSize={{ minRows: 3, maxRows: 12 }}/>
        </Form.Item>
        <ValueList name="subjects" label="Subjects" addLabel="Add a subject" original={metadata.subjects}/>
        <Form.Item name="rights" label="Rights"><Input allowClear/></Form.Item>

        <Divider titlePlacement="start">Series</Divider>
        <Row gutter={16}>
            <Col xs={16} sm={18}>
                <Form.Item
                    name="series"
                    label="Series"
                    tooltip={metadata.epub3 ? "Written as an EPUB 3 collection (and as Calibre's series when the book has one)" : "Written as Calibre's series (EPUB 2 has none of its own)"}
                >
                    <Input allowClear/>
                </Form.Item>
            </Col>
            <Col xs={8} sm={6}>
                <Form.Item name="series_index" label="Volume" rules={[formatRule(matches(SERIES_INDEX_PATTERN), "A number: 1, 2.5…", () => metadata.series_index)]}>
                    <Input allowClear/>
                </Form.Item>
            </Col>
        </Row>

        <Divider titlePlacement="start">Identifiers</Divider>
        {obfuscated && <Alert
            type="info"
            showIcon
            style={{ marginBottom: 12 }}
            title="The book has obfuscated fonts"
            description="Their key comes from an identifier (locked below): changing it would make the fonts unreadable."
        />}
        <IdentifierList metadata={metadata}/>

        <Divider titlePlacement="start">Contributors</Divider>
        <PeopleList name="contributors" label={null} addLabel="Add a contributor" original={metadata.contributors}/>
    </Form>;
}

/**
 * The buttons of a row: up, down, remove
 */
function RowButtons({ index, count, move, remove, canRemove = true, removeTitle = "Remove" }) {
    return <Space.Compact>
        <Button icon={<ArrowUpOutlined/>} disabled={index === 0} onClick={() => move(index, index - 1)} aria-label="Move up"/>
        <Button icon={<ArrowDownOutlined/>} disabled={index === count - 1} onClick={() => move(index, index + 1)} aria-label="Move down"/>
        <Tooltip title={removeTitle}>
            <Button icon={<DeleteOutlined/>} disabled={!canRemove} onClick={() => remove(index)} aria-label="Remove"/>
        </Tooltip>
    </Space.Compact>;
}

/**
 * Creators or contributors: the name, the role (a MARC relator code) and the name to sort by, in their order
 */
function PeopleList({ name, label, addLabel, original }) {
    return <Form.Item label={label} style={{ marginBottom: 8 }}>
        <Form.List name={name}>
            {(fields, { add, remove, move }) => <>
                {fields.map(({ key, name: row }) => <Row key={key} gutter={8} wrap={false} style={{ marginBottom: 8 }} align="top">
                    <Col flex="auto">
                        <Row gutter={8}>
                            <Col xs={24} sm={10}>
                                <Form.Item name={[row, "name"]} rules={[{ required: true, whitespace: true, message: "A name." }]} style={{ marginBottom: 4 }}>
                                    <Input placeholder="Name"/>
                                </Form.Item>
                            </Col>
                            <Col xs={10} sm={5}>
                                <Form.Item
                                    name={[row, "role"]}
                                    rules={[formatRule(matches(ROLE_PATTERN), "A relator code (aut, ill…).", getFieldValue => originalRow(original, getFieldValue, [name, row])?.role)]}
                                    style={{ marginBottom: 4 }}
                                >
                                    <AutoComplete
                                        options={MARC_RELATOR_OPTIONS}
                                        placeholder="Role"
                                        allowClear
                                        popupMatchSelectWidth={220}
                                        showSearch={{ filterOption: (input, option) => option.label.toLowerCase().includes(input.toLowerCase()) }}
                                    />
                                </Form.Item>
                            </Col>
                            <Col xs={14} sm={9}>
                                <Form.Item name={[row, "file_as"]} style={{ marginBottom: 4 }}>
                                    <Input placeholder="Sort as (Writer, Jane)"/>
                                </Form.Item>
                            </Col>
                        </Row>
                    </Col>
                    <Col flex="none">
                        <RowButtons index={row} count={fields.length} move={move} remove={remove}/>
                    </Col>
                </Row>)}
                <Button type="dashed" icon={<PlusOutlined/>} onClick={() => add({ index: null, name: "", role: name === "creators" ? "aut" : null, file_as: null })}>
                    {addLabel}
                </Button>
            </>}
        </Form.List>
    </Form.Item>;
}

/**
 * A list of single values (languages, subjects)
 */
function ValueList({ name, label, addLabel, placeholder = null, minimum = 0, pattern = null, patternMessage = "", original }) {
    return <Form.Item label={label} style={{ marginBottom: 8 }} required={minimum > 0}>
        <Form.List
            name={name}
            rules={minimum > 0 ? [{ validator: (_, rows) => (rows?.length ?? 0) >= minimum ? Promise.resolve() : Promise.reject(new Error(`At least ${minimum}.`)) }] : []}
        >
            {(fields, { add, remove, move }, { errors }) => <>
                {fields.map(({ key, name: row }) => <Flex key={key} gap={8} style={{ marginBottom: 8 }}>
                    <Form.Item
                        name={[row, "value"]}
                        rules={[
                            { required: true, whitespace: true, message: "A value." },
                            ...(pattern ? [formatRule(matches(pattern), patternMessage, getFieldValue => originalRow(original, getFieldValue, [name, row])?.value)] : []),
                        ]}
                        style={{ flex: 1, marginBottom: 0 }}
                    >
                        <Input placeholder={placeholder}/>
                    </Form.Item>
                    <RowButtons index={row} count={fields.length} move={move} remove={remove} canRemove={fields.length > minimum}/>
                </Flex>)}
                <Form.ErrorList errors={errors}/>
                <Button type="dashed" icon={<PlusOutlined/>} onClick={() => add({ index: null, value: "" })}>{addLabel}</Button>
            </>}
        </Form.List>
    </Form.Item>;
}

/**
 * The identifiers: the unique one cannot be removed; one whose value is the key of obfuscated fonts cannot change
 * either. The scheme (opf:scheme) is EPUB 2 only.
 */
function IdentifierList({ metadata }) {
    const form = Form.useFormInstance();
    return <Form.List name="identifiers">
        {(fields, { add, remove, move }) => <>
            {fields.map(({ key, name: row }) => {
                const identifier = form.getFieldValue(["identifiers", row]) ?? {};
                const tags = <>
                    {identifier.unique && <Tooltip title="The identifier the package names as unique-identifier: it cannot be removed, and changing it makes reading systems see another book.">
                        <Tag color="blue">unique</Tag>
                    </Tooltip>}
                    {identifier.locked && <Tooltip title="The key of the book's obfuscated fonts: changing it would make them unreadable.">
                        <Tag icon={<LockOutlined/>}>fonts</Tag>
                    </Tooltip>}
                </>;
                return <Flex key={key} gap={8} style={{ marginBottom: 8 }} align="start">
                    {!metadata.epub3 && <Form.Item name={[row, "scheme"]} style={{ width: 120, marginBottom: 0 }}>
                        <Input placeholder="Scheme" disabled={identifier.locked}/>
                    </Form.Item>}
                    <Form.Item name={[row, "value"]} rules={[{ required: true, whitespace: true, message: "A value." }]} style={{ flex: 1, marginBottom: 0 }}>
                        <Input disabled={identifier.locked} suffix={tags}/>
                    </Form.Item>
                    <RowButtons
                        index={row}
                        count={fields.length}
                        move={move}
                        remove={remove}
                        canRemove={!identifier.unique && !identifier.locked}
                        removeTitle={identifier.unique ? "The unique identifier cannot be removed" : identifier.locked ? "The key of the obfuscated fonts cannot be removed" : "Remove"}
                    />
                </Flex>;
            })}
            <Button type="dashed" icon={<PlusOutlined/>} onClick={() => add({ index: null, value: "", scheme: null, unique: false, locked: false })}>Add an identifier</Button>
        </>}
    </Form.List>;
}
