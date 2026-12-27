import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { DOWNLOAD_FILE_STATUS_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import {
    errorDetail,
    formatOffset,
    IssueLines,
    normalizeFolder,
    ReorganizationDrawer,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { trackerTarget } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import { relinkRecords } from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import { OpenSeasonFolderButton } from "@AnimeBundle/components/library-check/LibraryCheckSeriesPanel";
import {
    breakAll,
    countRowIssues,
    DiffText,
    FixPreviewHeader,
    NotSelected,
    planRowsById,
    small,
    StateTag,
    Updating,
} from "@AnimeBundle/components/library-check/libraryFixShared";
import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { formatBytes, formatDateTimeFromIso } from "@CoreBundle/format-utils";
import {
    CheckOutlined,
    DeleteOutlined,
    ExclamationCircleOutlined,
    FolderOpenOutlined,
    FolderOutlined,
} from "@ant-design/icons";
import {
    Alert,
    Button,
    Descriptions,
    Divider,
    Empty,
    Modal,
    Segmented,
    Select,
    Space,
    Spin,
    Table,
    Tag,
    Tooltip,
    Typography,
    theme,
} from "antd";
import { FILMS_LIBRARY, LIBRARY_CATALOG, libraryPath, SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text } = Typography;

// Leftover pieces listed one by one in the confirmation; the others are counted
const CONFIRM_PIECES_LISTED = 10;

/**
 * Key of a chosen file (library + folder + name), the value of the target select: the same path in the two libraries
 * is two files
 */
const targetKey = target => JSON.stringify([target.library ?? SERIES_LIBRARY, target.folder, target.file]);

/**
 * A candidate of the report as a target: {library, folder, file, size, mtime, offset, proposed, manual, parts}
 */
function candidateTarget(candidate) {
    return {
        library: candidate.library ?? SERIES_LIBRARY,
        parts: candidate.parts === true,
        folder: candidate.folder,
        file: candidate.file,
        size: candidate.size ?? null,
        mtime: candidate.mtime ?? null,
        offset: candidate.offset ?? null,
        proposed: candidate.proposed === true,
        manual: false,
    };
}

/**
 * The initial target of every row (its proposed candidate, or none) and the ticked rows (the ones with a proposed
 * candidate: never on weaker evidence)
 */
function initialSelection(records) {
    const targets = {};
    const ticked = [];
    for (const record of records) {
        const proposed = (record.candidates ?? []).find(candidate => candidate.proposed) ?? null;
        targets[record.id] = proposed ? candidateTarget(proposed) : null;
        if (proposed) {
            ticked.push(record.id);
        }
    }
    return { targets, ticked };
}

/**
 * The library and folder the manual pick of a record opens with: the ones of its chosen file, of its candidates, the
 * season folder of the series, its own folder if it exists, or the folder proposed for the series
 *
 * @return {{library: string, folder: ?string}}
 */
function manualPickPlace(record, series, target) {
    const place = (library, folder) => ({ library: library ?? SERIES_LIBRARY, folder });
    if (target?.folder) {
        return place(target.library, target.folder);
    }
    const candidates = record.candidates ?? [];
    const candidate = candidates.find(c => c.proposed) ?? candidates[0] ?? null;
    if (candidate) {
        return place(candidate.library, candidate.folder);
    }
    if (series.season_folder?.folder) {
        return place(series.season_folder.library, series.season_folder.folder);
    }
    if (record.folder_exists && record.folder) {
        return place(record.library, record.folder);
    }
    const proposal = series.relink?.proposal ?? null;
    return place(proposal?.library, proposal?.folder ?? null);
}

/**
 * Why the target fits: the offset that computes exactly its name from the provider name, or a manual pick (no
 * offset computes it)
 */
function TargetReasonTag({ offset, originalFile, parts = false }) {
    if (parts && offset === 0) {
        return (
            <Tooltip title="The name of the record as a part of a film in parts (&quot;<name>_part<N>&quot;).">
                <Tag color="success" icon={<CheckOutlined />} style={{ marginInlineEnd: 0 }}>Film part</Tag>
            </Tooltip>
        );
    }
    if (offset === null || offset === undefined) {
        return (
            <Tooltip title="No offset turns the provider name of the record into this file name: the file was chosen by hand. A season folder applied later may rename it to the computed name; its preview will show it before anything happens.">
                <Tag color="warning" icon={<ExclamationCircleOutlined />} style={{ marginInlineEnd: 0 }}>Manual pick</Tag>
            </Tooltip>
        );
    }
    return (
        <Tooltip
            title={`The provider name of the record${originalFile ? ` (${originalFile})` : ""} with its episode number shifted by ${formatOffset(offset)} is exactly this file name.`}
        >
            <Tag color="success" icon={<CheckOutlined />} style={{ marginInlineEnd: 0 }}>
                Computed with offset {formatOffset(offset)}
            </Tag>
        </Tooltip>
    );
}

/**
 * The manual pick of a record: a folder of the library, then one of its video files that no record uses. The chosen
 * file is not checked against the provider name here: the preview says whether an offset explains it ("Manual pick"
 * otherwise).
 *
 * With a films library (`libraries` includes "films"), the library is chosen first: the folder tree and the files are
 * the ones of that library.
 *
 * @param {LibraryCheckRecord} record
 * @param {{library: string, folder: ?string}} initialPlace
 * @param {string[]} libraries the libraries the check read
 * @param {Map<string, number>} takenBy target key → id of the ticked row that chose that file
 * @param {() => void} onCancel
 * @param {(target: Object) => void} onPick
 */
function ManualPickModal({ record, initialPlace, libraries, takenBy, onCancel, onPick }) {
    const api = useBackendApi();
    const [library, setLibrary] = React.useState(initialPlace.library);
    const [folder, setFolder] = React.useState(initialPlace.folder ?? undefined);
    const [selected, setSelected] = React.useState(null);
    // {key, data, error}: the answer, for the folder it was asked for
    const [listing, setListing] = React.useState(null);

    const folderPath = folder ? normalizeFolder(folder) : null;
    const folderKey = folderPath === null ? null : JSON.stringify([library, folderPath]);

    React.useEffect(() => {
        if (folderKey === null) {
            return undefined;
        }
        // A late answer for another folder is dropped
        let active = true;
        api.libraryCheck()
            .unownedFiles(folderPath, library)
            .then(
                res => {
                    if (active) {
                        setListing({ key: folderKey, data: res.data, error: null });
                    }
                },
                err => {
                    if (active) {
                        setListing({ key: folderKey, data: null, error: errorDetail(err, "The files of the folder could not be listed.") });
                    }
                }
            );
        return () => {
            active = false;
        };
    }, [api, folderKey, folderPath, library]);

    const current = folderKey !== null && listing?.key === folderKey ? listing : null;
    const files = current?.data?.files ?? [];
    const chosen = files.find(file => file.file === selected) ?? null;

    const pick = () => {
        if (!chosen) {
            return;
        }
        onPick({
            library,
            parts: false,
            // The folder as the server answered it
            folder: current.data.folder ?? folderPath,
            file: chosen.file,
            size: chosen.size ?? null,
            mtime: chosen.mtime ?? null,
            offset: null,
            proposed: false,
            manual: true,
        });
    };

    let filesContent;
    if (folderKey === null) {
        filesContent = <Text type="secondary">Choose a folder to list its video files that no download record uses.</Text>;
    } else if (current === null) {
        filesContent = (
            <Spin spinning description="Reading the folder...">
                <div style={{ minHeight: 80 }} />
            </Spin>
        );
    } else if (current.error) {
        filesContent = <Alert type="error" showIcon title="The folder could not be read" description={current.error} />;
    } else if (current.data.exists === false) {
        filesContent = <Alert type="warning" showIcon title="This folder does not exist on disk" />;
    } else if (files.length === 0) {
        filesContent = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No video file without a record in this folder." />;
    } else {
        filesContent = (
            <Table
                size="small"
                rowKey="file"
                dataSource={files}
                pagination={files.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
                scroll={{ x: 640 }}
                rowSelection={{
                    type: "radio",
                    selectedRowKeys: selected ? [selected] : [],
                    onChange: keys => setSelected(keys[0] ?? null),
                }}
                onRow={file => ({ onClick: () => setSelected(file.file), style: { cursor: "pointer" } })}
                columns={[
                    {
                        title: "File",
                        dataIndex: "file",
                        render: name => {
                            const takenId = takenBy.get(targetKey({ library, folder: current.data.folder ?? folderPath, file: name }));
                            return (
                                <>
                                    <span style={breakAll}>{name}</span>
                                    {takenId !== undefined && takenId !== record.id && (
                                        <Tooltip title="Another ticked row already points to this file: the preview would refuse both.">
                                            <Tag color="warning" style={{ marginInlineStart: 6 }}>Chosen for #{takenId}</Tag>
                                        </Tooltip>
                                    )}
                                </>
                            );
                        },
                    },
                    { title: "Size", dataIndex: "size", width: 110, render: size => (size === null || size === undefined ? "-" : formatBytes(size)) },
                    { title: "Modified", dataIndex: "mtime", width: 190, render: mtime => formatDateTimeFromIso(mtime, "-") },
                ]}
            />
        );
    }

    return (
        <Modal
            open
            width={960}
            title={`Choose another file for download #${record.id}`}
            okText="Use this file"
            okButtonProps={{ disabled: chosen === null }}
            onOk={pick}
            onCancel={onCancel}
            destroyOnHidden
        >
            <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                <Descriptions
                    size="small"
                    column={1}
                    items={[
                        { key: "now", label: "Now", children: <span style={breakAll}>{libraryPath(record.library, record.folder, record.file) || "-"}</span> },
                        { key: "original", label: "Provider name", children: <span style={breakAll}>{record.original_file ?? "-"}</span> },
                        { key: "episode", label: "Provider episode", children: record.original_episode ?? "-" },
                    ]}
                />
                <Alert
                    type="warning"
                    showIcon
                    title="A manual pick is not checked against the provider name"
                    description="Choose it only when you know this is the file of the episode (e.g. an OVA renamed by hand). The preview marks it as a manual pick. A season folder applied later may rename it to the name computed from the provider name: its preview shows that before anything happens."
                />
                {libraries.includes(FILMS_LIBRARY) && (
                    <Segmented
                        value={library}
                        options={[SERIES_LIBRARY, FILMS_LIBRARY].map(value => ({ value, label: LIBRARY_CATALOG[value].label }))}
                        onChange={value => {
                            // Another library is another tree: the folder starts again
                            setLibrary(value);
                            setFolder(undefined);
                            setSelected(null);
                        }}
                    />
                )}
                <FileManagerTreeSelect
                    key={library}
                    apiUrl={library === FILMS_LIBRARY ? api.fmFilmUrl() : api.fmUrl()}
                    value={folder}
                    onChange={value => {
                        setFolder(value ?? undefined);
                        setSelected(null);
                    }}
                    showAddButton={false}
                    prefix={<FolderOpenOutlined />}
                    placeholder="Folder"
                    showSearch
                    treeLine
                    style={{ width: "100%" }}
                    styles={{
                        popup: { root: { maxHeight: 400, overflow: "auto" } },
                    }}
                />
                {filesContent}
            </Space>
        </Modal>
    );
}

/**
 * The file chosen for a row: its candidates (and its manual pick, if any) in a select, and "Choose another file..."
 */
function TargetChooser({ record, target, manualTarget, disabled, onChange, onPickManually }) {
    const options = (record.candidates ?? []).map(candidate => ({
        value: targetKey(candidate),
        label: `${libraryPath(candidate.library, candidate.folder, candidate.file)} (${candidate.parts ? "film part" : `offset ${formatOffset(candidate.offset)}`})${candidate.proposed ? " · proposed" : ""}`,
        target: candidateTarget(candidate),
    }));
    if (manualTarget && !options.some(option => option.value === targetKey(manualTarget))) {
        options.push({
            value: targetKey(manualTarget),
            label: `${libraryPath(manualTarget.library, manualTarget.folder, manualTarget.file)} (manual pick)`,
            target: manualTarget,
        });
    }

    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            {options.length > 0 ? (
                <Select
                    value={target ? targetKey(target) : undefined}
                    placeholder="Choose a file"
                    options={options.map(({ value, label }) => ({ value, label, title: label }))}
                    onChange={value => onChange(options.find(option => option.value === value).target)}
                    disabled={disabled}
                    popupMatchSelectWidth={false}
                    style={{ width: "100%" }}
                />
            ) : (
                <Text type="secondary" style={small}>No candidate was found: choose the file by hand.</Text>
            )}
            <Button
                size="small"
                type="link"
                icon={<FolderOpenOutlined />}
                onClick={onPickManually}
                disabled={disabled}
                style={{ padding: 0 }}
            >
                Choose another file...
            </Button>
        </Space>
    );
}

/**
 * What the relink does, for the confirmation: how many records change, which never completed here, the manual
 * picks and every leftover file deleted from disk
 */
function RelinkConfirmSummary({ plan }) {
    const s = plan.summary;
    const pieces = plan.rows.flatMap(row => row.pieces ?? []);
    const warnings = (plan.warnings?.length ?? 0) + countRowIssues(plan, "warnings");
    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            <Text>{s.rows} download(s): folder and file change.</Text>
            {s.become_completed > 0 && (
                <Text>
                    {s.become_completed} download(s) that never completed here become completed, with a completed
                    "relink" attempt.
                </Text>
            )}
            {s.manual > 0 && (
                <Text type="warning">
                    {s.manual} manual pick(s): the file name is not the one computed from the provider name.
                </Text>
            )}
            {s.pieces > 0 ? (
                <>
                    <Text strong type="danger">{s.pieces} leftover file(s) of old downloads are deleted from disk:</Text>
                    <ul style={{ margin: 0, paddingInlineStart: 18 }}>
                        {pieces.slice(0, CONFIRM_PIECES_LISTED).map((piece, index) => (
                            <li key={index} style={breakAll}>
                                <Text type="danger">{libraryPath(piece.library, piece.folder, piece.file)}</Text>
                                <Text type="secondary"> ({formatBytes(piece.size ?? 0)})</Text>
                            </li>
                        ))}
                    </ul>
                    {pieces.length > CONFIRM_PIECES_LISTED && (
                        <Text type="secondary">... and {pieces.length - CONFIRM_PIECES_LISTED} more (see the preview).</Text>
                    )}
                </>
            ) : (
                <Text>No file is deleted.</Text>
            )}
            <Text strong>No file is moved or renamed on disk.</Text>
            {warnings > 0 && <Text type="warning">{warnings} warning(s): check them in the preview.</Text>}
            <Text type="secondary">
                There is no undo button: the previous folder and file of each record are written in the anime library
                log (var/log/anime-library.log).
            </Text>
        </Space>
    );
}

const renderRelinkConfirm = plan => <RelinkConfirmSummary plan={plan} />;

/**
 * The next step proposed for one relinked series: the season folder that fits its files now (from a fresh check),
 * with the button that opens the normal season folder drawer pre-filled with it
 */
function NextStep({ next, seasonFolderDialog }) {
    const association = next.association ?? null;
    // No title when the fresh check does not list the series any more (nothing left to report)
    const title = next.title ?? "This series";
    if (!association) {
        return (
            <Alert
                type="info"
                showIcon
                title={title}
                description="No season folder change is proposed: the season folder of the series already fits the relinked files, or no folder and offset explains them. Run the check again to see the series as it is now."
            />
        );
    }

    const hasTracker = trackerTarget(next.tracker, next.tracker_id) !== null;
    const files = association.files_to_move ?? 0;
    let what;
    if (association.kind === "records_stale") {
        what = "Folder and file names already match it; only the episode numbers of the records are old: applying it again updates the records only.";
    } else if (association.create) {
        what = "The anime has no season folder yet: open the drawer to create this one.";
    } else {
        what = "The anime already has a season folder: open the drawer to change it to this one.";
    }

    return (
        <Alert
            type="info"
            showIcon
            title={
                <span style={breakAll}>
                    {title}: the files fit season folder <Text code>{libraryPath(association.library, association.folder)}</Text>{" "}
                    {association.library === FILMS_LIBRARY
                        ? (association.parts ? "as a film in parts" : "as a film")
                        : `with offset ${formatOffset(association.offset)}`}{" "}
                    ({association.records} episode(s))
                </span>
            }
            description={
                <>
                    <div>{what}</div>
                    <div style={breakAll}>
                        {files === 0
                            ? "No file would be moved: only the records change."
                            : `${files} file(s) would be moved into ${libraryPath(association.library, association.folder)}.`}
                    </div>
                    <div>
                        {hasTracker
                            ? "The drawer opens pre-filled and shows its full preview first: after a correct relink it shows only \"Unchanged\" or \"Record only\" rows. A rename you did not expect means a relinked row was wrong: do not apply it then."
                            : "These downloads have no trigger tracker: a season folder cannot be opened from here."}
                    </div>
                </>
            }
            action={
                <OpenSeasonFolderButton
                    series={{ key: next.series_key, tracker: next.tracker, tracker_id: next.tracker_id }}
                    prefill={{ folder: association.folder, offset: association.offset, library: association.library, parts: association.parts }}
                    refSuffix="relink-next"
                    seasonFolderDialog={seasonFolderDialog}
                />
            }
        />
    );
}

/**
 * What the relink did: the records changed, the warnings (e.g. a leftover piece that could not be deleted) and, per
 * series, the season folder that now fits
 */
function RelinkResult({ result, seasonFolderDialog }) {
    const applied = result.applied ?? [];
    const warnings = result.warnings ?? [];
    const next = result.next ?? [];
    return (
        <Space orientation="vertical" size={16} style={{ width: "100%" }}>
            <Alert
                type="success"
                showIcon
                title={`${applied.length} download(s) relinked`}
                description="Their folder and file now point to the chosen files. The report of the page is out of date: run the check again to see the library as it is now."
            />
            {warnings.length > 0 && (
                <Alert
                    type="warning"
                    showIcon
                    title="Warnings"
                    description={warnings.map((warning, index) => <div key={index}>{warning}</div>)}
                />
            )}
            <Table
                size="small"
                rowKey="download_id"
                dataSource={applied}
                pagination={applied.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
                scroll={{ x: 560 }}
                columns={[
                    { title: "Download", dataIndex: "download_id", width: 110, render: id => <Text strong>#{id}</Text> },
                    {
                        title: "File now",
                        key: "file",
                        render: (_, row) => (
                            <>
                                <div style={breakAll}>{row.file}</div>
                                <div style={breakAll}>
                                    <Text type="secondary" style={small}><FolderOutlined /> {libraryPath(row.library, row.folder)}</Text>
                                </div>
                            </>
                        ),
                    },
                    { title: "State", dataIndex: "state", width: 170, render: state => <StateTag state={state} /> },
                ]}
            />
            <Divider titlePlacement="start" style={{ margin: 0 }}>Next step: the season folder</Divider>
            {next.length === 0 ? (
                <Text type="secondary">No season folder proposal came back: run the check again to see the series as it is now.</Text>
            ) : (
                next.map((item, index) => (
                    <NextStep key={item.series_key ?? `next-${index}`} next={item} seasonFolderDialog={seasonFolderDialog} />
                ))
            )}
        </Space>
    );
}

/**
 * Relink: points the records of one series to files found on disk. Only the folder and the file of each record
 * change; a record that never completed here (created, error_*) also becomes completed with a completed "relink"
 * attempt, and the leftover pieces of its old download (.part, .ytdl...) are deleted. No file is moved or renamed,
 * the season folder, the episode numbers and the provider names are not touched.
 *
 * - One row per record of the series that is moved (candidates found), or missing with no candidate (only a manual
 *   pick can relink it). A row starts ticked with its proposed candidate; the others start unticked, and choosing a
 *   file (a candidate in the select, or "Choose another file...": a folder, then one of its video files that no record
 *   uses) ticks the row.
 * - The ticked rows with their files are previewed by the server (debounced, a late answer never replaces a newer
 *   one) and the preview is merged into the same table: state before → after, the file after the relink with the
 *   changed parts highlighted, its size and date, the offset that computes its name or "Manual pick", the leftover
 *   pieces deleted (red), and the errors and warnings of the row; the counters, global errors and warnings on top.
 * - "Relink" is enabled only when the preview shown is the one of the current selection and can be applied; it asks
 *   for a confirmation with the summary, then executes exactly that preview (its fingerprint). A 409 replaces the
 *   preview with the server's new one and shows why.
 * - Afterwards the drawer shows the result: the records changed, the warnings, and for each series the season folder
 *   that fits now, with "Open season folder" (the normal drawer pre-filled, in create or edit mode as the anime is).
 *
 * The props are read when the drawer is built: the page builds a new one (a new key) for each opening.
 *
 * @param {LibraryCheckSeries} series the series as the report shows it
 * @param seasonFolderDialog the useSeasonFolderDialog() of the page
 * @param {() => void} [onApplied] after a successful relink (the report is out of date)
 * @param {() => void} [onFailed] after a failed or refused relink
 */
export default function RelinkDrawer({ open, setOpen, series, libraries = [SERIES_LIBRARY], seasonFolderDialog, onApplied, onFailed }) {
    const api = useBackendApi();
    const { token } = theme.useToken();

    const records = React.useMemo(() => relinkRecords(series), [series]);
    const [selection, setSelection] = React.useState(() => initialSelection(records));
    const { targets, ticked } = selection;
    // Manual picks by record id: they stay in the select of their row after choosing a candidate again
    const [manualTargets, setManualTargets] = React.useState({});
    // The record whose manual pick is open
    const [picking, setPicking] = React.useState(null);
    // What the relink did, once applied
    const [result, setResult] = React.useState(null);

    // Body of the preview and of the execution: the ticked rows with their files, by id; null while nothing is ticked
    const request = React.useMemo(() => {
        if (!open || result !== null) {
            return null;
        }
        const rows = records
            .filter(record => ticked.includes(record.id) && targets[record.id])
            .map(record => ({ download_id: record.id, library: targets[record.id].library ?? SERIES_LIBRARY, folder: targets[record.id].folder, file: targets[record.id].file }))
            .sort((a, b) => a.download_id - b.download_id);
        return rows.length > 0 ? { rows } : null;
    }, [open, result, records, ticked, targets]);

    const fetchPreview = React.useCallback(data => api.libraryCheck().relinkPreview(data), [api]);
    const preview = useReorganizationPreview(request, `relink:${series.key}`, fetchPreview);

    const execute = React.useCallback(body => api
        .withLoadingMessage({
            key: "library-check-relink-loader",
            loadingContent: "Relinking the downloads...",
            successContent: "Downloads relinked",
            duration: 5,
        })
        .libraryCheck()
        .relink(body), [api]);

    const { apply, applying, applyError, clearApplyError } = useReorganizationApply(preview, execute, {
        confirmTitle: "Relink these downloads?",
        confirmContent: renderRelinkConfirm,
        okText: "Relink",
        onApplied: data => {
            setResult(data ?? {});
            onApplied?.();
        },
        onFailed: () => onFailed?.(),
    });

    const choose = React.useCallback((id, target) => {
        if (target.manual) {
            setManualTargets(current => ({ ...current, [id]: target }));
        }
        // Choosing a file ticks the row
        setSelection(current => ({
            targets: { ...current.targets, [id]: target },
            ticked: current.ticked.includes(id) ? current.ticked : [...current.ticked, id],
        }));
    }, []);

    // The files chosen by the ticked rows, to flag a file already chosen in the manual pick
    const takenBy = React.useMemo(() => {
        const map = new Map();
        for (const id of ticked) {
            if (targets[id]) {
                map.set(targetKey(targets[id]), id);
            }
        }
        return map;
    }, [ticked, targets]);

    const planRows = React.useMemo(() => planRowsById(preview.plan), [preview.plan]);
    // The rows shown come from the preview of another selection, or are being loaded again: dimmed
    const stale = !preview.fresh || preview.loading;
    const dim = { opacity: stale ? 0.5 : 1 };
    const rowOf = record => (ticked.includes(record.id) ? planRows.get(record.id) ?? null : null);
    const missingRow = () => (preview.loading ? <Updating /> : <Text type="secondary">-</Text>);

    const columns = [
        {
            title: <Tooltip title="Download and its state now → after the relink">Download</Tooltip>,
            dataIndex: "id",
            width: 170,
            render: (id, record) => {
                const row = rowOf(record);
                const changes = row && row.state_after && row.state_after !== row.state;
                return (
                    <>
                        <div><Text strong>#{id}</Text></div>
                        <Space size={4} wrap style={row ? dim : undefined}>
                            <StateTag state={row?.state ?? record.state} />
                            {changes && <>→ <StateTag state={row.state_after} /></>}
                        </Space>
                        {changes && (
                            <div style={dim}><Text type="secondary" style={small}>+ a completed "relink" attempt</Text></div>
                        )}
                    </>
                );
            },
        },
        {
            title: <Tooltip title="Folder and file of the record now, and whether its file is on disk">Current</Tooltip>,
            key: "current",
            width: 260,
            render: (_, record) => {
                const row = rowOf(record);
                const folder = row ? row.folder : record.folder;
                const library = row ? row.library : record.library;
                const file = row ? row.file : record.file;
                const status = DOWNLOAD_FILE_STATUS_CATALOG[row ? row.file_status : record.file_status];
                return (
                    <>
                        <div style={breakAll}>{file ?? <Text type="secondary">No file name</Text>}</div>
                        <div style={breakAll}>
                            <Text type="secondary" style={small}><FolderOutlined /> {folder ? libraryPath(library, folder) : "-"}</Text>
                        </div>
                        <Space size={[4, 4]} wrap style={{ marginTop: 2 }}>
                            {status && (
                                <Tooltip title={status.description}>
                                    <Tag color={status.color} icon={status.icon} style={{ marginInlineEnd: 0 }}>{status.text}</Tag>
                                </Tooltip>
                            )}
                            {record.folder_exists === false && (
                                <Tooltip title="The folder of the record does not exist on disk.">
                                    <Tag color="red" style={{ marginInlineEnd: 0 }}>Folder missing</Tag>
                                </Tooltip>
                            )}
                        </Space>
                        <div>
                            <Text type="secondary" style={small}>Provider episode {record.original_episode ?? "-"}</Text>
                        </div>
                    </>
                );
            },
        },
        {
            title: <Tooltip title="The file this record should point to: a candidate found by the check, or a file chosen by hand">Chosen file</Tooltip>,
            key: "target",
            width: 320,
            render: (_, record) => (
                <TargetChooser
                    record={record}
                    target={targets[record.id]}
                    manualTarget={manualTargets[record.id] ?? null}
                    disabled={applying}
                    onChange={target => choose(record.id, target)}
                    onPickManually={() => setPicking(record)}
                />
            ),
        },
        {
            title: <Tooltip title="Folder and file of the record after the relink (the changed parts are highlighted), the file found on disk, and why it fits">After the relink</Tooltip>,
            key: "after",
            width: 330,
            render: (_, record) => {
                if (!ticked.includes(record.id)) {
                    return <NotSelected />;
                }
                const row = rowOf(record);
                if (!row) {
                    return missingRow();
                }
                return (
                    <div style={dim}>
                        <div style={breakAll}>
                            <DiffText before={row.file} after={row.target_file} />
                        </div>
                        <div style={breakAll}>
                            <Text type="secondary" style={small}><FolderOutlined /> </Text>
                            <DiffText before={libraryPath(row.library, row.folder)} after={libraryPath(row.target_library, row.target_folder)} type="secondary" style={small} />
                        </div>
                        <Space size={[6, 2]} wrap style={small}>
                            {row.target_size === null || row.target_size === undefined
                                ? <Text type="danger">Not on disk</Text>
                                : <Text type="secondary">{formatBytes(row.target_size)}</Text>}
                            {row.target_mtime && <Text type="secondary">{formatDateTimeFromIso(row.target_mtime)}</Text>}
                        </Space>
                        {/* A download that no longer exists has no reason: its error says so */}
                        {row.state_after && (
                            <div style={{ marginTop: 2 }}>
                                <TargetReasonTag offset={row.offset} originalFile={record.original_file} parts={targets[record.id]?.parts === true || /_part\d+(\.[^.]*)?$/.test(row.target_file ?? "")} />
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: <Tooltip title="Leftover pieces of the old download of the record (.part, .ytdl...): deleted from disk after the relink">Deleted from disk</Tooltip>,
            key: "pieces",
            width: 230,
            render: (_, record) => {
                if (!ticked.includes(record.id)) {
                    return null;
                }
                const row = rowOf(record);
                if (!row) {
                    return missingRow();
                }
                const pieces = row.pieces ?? [];
                if (pieces.length === 0) {
                    return <Text type="secondary" style={{ ...small, ...dim }}>Nothing</Text>;
                }
                return (
                    <div style={dim}>
                        {pieces.map((piece, index) => (
                            <div key={index} style={breakAll}>
                                <Text type="danger"><DeleteOutlined /> {libraryPath(piece.library, piece.folder, piece.file)}</Text>
                                <Text type="secondary" style={small}> ({formatBytes(piece.size ?? 0)})</Text>
                            </div>
                        ))}
                        <Text type="danger" style={small}>Deleted after the relink.</Text>
                    </div>
                );
            },
        },
        {
            title: "Issues",
            key: "issues",
            width: 260,
            render: (_, record) => {
                const row = rowOf(record);
                return row ? (
                    <div style={dim}><IssueLines errors={row.errors ?? []} warnings={row.warnings ?? []} /></div>
                ) : null;
            },
        },
    ];

    const footer = result !== null ? (
        <Button type="primary" onClick={() => setOpen(false)}>Close</Button>
    ) : null;

    return (
        <ReorganizationDrawer
            open={open}
            title={<span>Relink: {series.title}</span>}
            onClose={() => setOpen(false)}
            okText="Relink"
            onOk={apply}
            okDisabled={!preview.canApply}
            loading={applying}
            footer={footer}
        >
            {result !== null ? (
                <RelinkResult result={result} seasonFolderDialog={seasonFolderDialog} />
            ) : (
                <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                    <Alert
                        type="info"
                        showIcon
                        title="What Relink does"
                        description={
                            <>
                                <div>
                                    Each ticked record is pointed to the file chosen for it: only its folder and file
                                    name change. A record that never completed here (queued or failed) also becomes
                                    completed, with a completed "relink" attempt, and the leftover pieces of its old
                                    download (.part, .ytdl...) are deleted from disk: they are listed in red.
                                </div>
                                <div>
                                    No file is moved or renamed; the season folder, the episode numbers and the provider
                                    names are not touched. Afterwards the result proposes the season folder that fits.
                                </div>
                                <div>
                                    Rows with a proposed file start ticked; the others need a file first (choosing one
                                    ticks the row). Nothing changes until you press Relink and confirm.
                                </div>
                            </>
                        }
                    />
                    <Divider titlePlacement="start" style={{ margin: 0 }}>Preview</Divider>
                    <FixPreviewHeader
                        preview={preview}
                        applyError={applyError}
                        onDismissApplyError={clearApplyError}
                        incompleteText="Tick at least one record with a chosen file to see what the relink does."
                        rowErrors={countRowIssues(preview.plan, "errors")}
                        rowWarnings={countRowIssues(preview.plan, "warnings")}
                        renderCounters={plan => (
                            <>
                                <Tag color={plan.summary.rows > 0 ? "processing" : "default"}>{plan.summary.rows} record(s) relinked</Tag>
                                <Tag color={plan.summary.become_completed > 0 ? "processing" : "default"}>
                                    Become completed: {plan.summary.become_completed}
                                </Tag>
                                <Tag color={plan.summary.pieces > 0 ? "error" : "default"}>
                                    Leftover files deleted: {plan.summary.pieces}
                                </Tag>
                                <Tag color={plan.summary.manual > 0 ? "warning" : "default"}>
                                    Manual picks: {plan.summary.manual}
                                </Tag>
                            </>
                        )}
                    />
                    <Table
                        size="small"
                        rowKey="id"
                        columns={columns}
                        dataSource={records}
                        scroll={{ x: 1600 }}
                        pagination={false}
                        rowSelection={{
                            selectedRowKeys: ticked,
                            onChange: keys => setSelection(current => ({ ...current, ticked: keys.map(Number) })),
                            getCheckboxProps: record => ({ disabled: applying || !targets[record.id] }),
                        }}
                        onRow={record => {
                            if (!ticked.includes(record.id)) {
                                return {};
                            }
                            const row = planRows.get(record.id);
                            // Errors in red, the rows that change in blue
                            return {
                                style: { background: row && (row.errors ?? []).length > 0 ? token.colorErrorBg : token.colorInfoBg },
                            };
                        }}
                    />
                    <Text type="secondary">
                        {records.length} record(s) of this series can be relinked; {ticked.length} ticked.
                    </Text>
                </Space>
            )}
            {picking && (
                <ManualPickModal
                    key={picking.id}
                    record={picking}
                    initialPlace={manualPickPlace(picking, series, targets[picking.id] ?? null)}
                    libraries={libraries}
                    takenBy={takenBy}
                    onCancel={() => setPicking(null)}
                    onPick={target => {
                        choose(picking.id, target);
                        setPicking(null);
                    }}
                />
            )}
        </ReorganizationDrawer>
    );
}
