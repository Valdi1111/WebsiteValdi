import { PROVIDER_CATALOG, TRACKER_TAG_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { trackerTarget } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import LibraryCheckRecordsTable from "@AnimeBundle/components/library-check/LibraryCheckRecordsTable";
import {
    libraryCheckClassConfig,
    LibraryCheckClassTag,
    recordHasClass,
    relinkRecords,
    REMOVED_ACTION_CATALOG,
    removedActionRecords,
} from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import {
    DeleteOutlined,
    DownloadOutlined,
    ExportOutlined,
    FolderOpenOutlined,
    FolderOutlined,
    LinkOutlined,
    UndoOutlined,
} from "@ant-design/icons";
import { Alert, Button, Collapse, Space, Tag, Tooltip, Typography } from "antd";
import { FILMS_LIBRARY, libraryPath } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text } = Typography;

const breakAll = { wordBreak: "break-all" };

// A link in the panel header must not open or close the panel
const stopPropagation = event => event.stopPropagation();

/**
 * Where the series comes from: its tracker anime (a link to the tracker page), or, for downloads without a trigger
 * tracker, the provider and its anime page
 */
function SeriesSourceTags({ series }) {
    if (series.tracker) {
        const tag = TRACKER_TAG_CATALOG[series.tracker];
        const config = TRACKER_CATALOG[series.tracker];
        const text = `${tag?.text ?? series.tracker} #${series.tracker_id ?? "?"}`;
        return config && series.tracker_id ? (
            <Tag color={tag?.color} style={{ marginInlineEnd: 0 }}>
                <a href={config.buildAnimeUrl(series.tracker_id)} target="_blank" rel="noopener noreferrer" onClick={stopPropagation}>
                    {text} <ExportOutlined />
                </a>
            </Tag>
        ) : (
            <Tag color={tag?.color} style={{ marginInlineEnd: 0 }}>{text}</Tag>
        );
    }
    const provider = PROVIDER_CATALOG[series.provider];
    return (
        <>
            <Tooltip title="These downloads have no trigger tracker: they are grouped by provider and anime page">
                <Tag color={provider?.color} style={{ marginInlineEnd: 0 }}>{provider?.text ?? series.provider ?? "No tracker"}</Tag>
            </Tooltip>
            {series.anime_page && (
                <a href={series.anime_page} target="_blank" rel="noopener noreferrer" onClick={stopPropagation}>
                    Anime page <ExportOutlined />
                </a>
            )}
        </>
    );
}

/**
 * How a season folder numbers the files: "offset +12" in the series library, "film" or "film in parts" in the films one
 */
function fitText(place) {
    if (place?.library === FILMS_LIBRARY) {
        return place.parts ? "film in parts" : "film";
    }
    return `offset ${formatOffset(place?.offset)}`;
}

/**
 * The current season folder of the series: folder and offset (or film), or "No season folder"
 */
function SeasonFolderLabel({ seasonFolder }) {
    if (!seasonFolder) {
        return <Text type="secondary"><FolderOutlined /> No season folder</Text>;
    }
    return (
        <Tooltip title="Current season folder of the anime and its episode offset">
            <Text type="secondary" style={breakAll}>
                <FolderOutlined /> {libraryPath(seasonFolder.library, seasonFolder.folder)} · {fitText(seasonFolder)}
            </Text>
        </Tooltip>
    );
}

/**
 * Header of a series panel: title, tracker (or provider), current season folder and the classes of its records
 */
export function LibraryCheckSeriesHeader({ series }) {
    return (
        <Space wrap size={[8, 4]}>
            <Text strong>{series.title}</Text>
            <SeriesSourceTags series={series} />
            <SeasonFolderLabel seasonFolder={series.season_folder} />
            {(series.classes ?? []).map(cls => <LibraryCheckClassTag key={cls} value={cls} />)}
        </Space>
    );
}

/**
 * Right side of a series panel header: how many records have issues and how many notes there are
 */
export function LibraryCheckSeriesExtra({ series }) {
    const records = series.records?.length ?? 0;
    const notes = series.notes?.length ?? 0;
    return (
        <Text type="secondary" style={{ whiteSpace: "nowrap" }}>
            {records} record(s){notes > 0 ? ` · ${notes} note(s)` : ""}
        </Text>
    );
}

/**
 * "Open season folder": looks the season folder of the anime up (it may have changed since the check) and opens
 * the normal season folder drawer, to create it or to edit it, pre-filled with the given folder and offset. The
 * drawer shows its full preview: nothing changes until "Apply". Nothing is shown for a series without a tracker.
 * Also used by the result of a relink (RelinkDrawer), for the season folder that fits the relinked files.
 *
 * @param {{key: string, tracker: ?string, tracker_id: ?number}} series
 * @param {{folder: ?string, offset: ?number}} prefill
 * @param {string} refSuffix tells this button apart from the others of the series (its loading state)
 * @param seasonFolderDialog the useSeasonFolderDialog() of the page
 */
export function OpenSeasonFolderButton({ series, prefill, refSuffix, seasonFolderDialog }) {
    const target = trackerTarget(series.tracker, series.tracker_id);
    if (!target) {
        return null;
    }
    const ref = `library-check:${series.key}:${refSuffix}`;
    const prefillText = [
        prefill.folder ? `folder ${libraryPath(prefill.library, prefill.folder)}` : null,
        Number.isInteger(prefill.offset) ? `offset ${formatOffset(prefill.offset)}` : null,
    ].filter(Boolean).join(", ");
    return (
        <Tooltip
            title={`Opens the season folder drawer of this anime (create or edit, as needed) pre-filled with ${prefillText}. It shows the full preview first: nothing changes until you press Apply.`}
        >
            <Button
                size="small"
                icon={<FolderOpenOutlined />}
                loading={seasonFolderDialog.checking === ref}
                onClick={() => seasonFolderDialog.checkAndOpen(target.tracker, target.tracker_id, ref, prefill)}
            >
                Open season folder
            </Button>
        </Tooltip>
    );
}

/**
 * Why the series is listed: each class of its records, with its meaning and how many records have it
 */
function ClassExplanations({ series }) {
    const classes = series.classes ?? [];
    if (classes.length === 0) {
        return null;
    }
    const counts = {};
    for (const record of series.records ?? []) {
        for (const cls of new Set((record.issues ?? []).map(issue => issue.class))) {
            counts[cls] = (counts[cls] ?? 0) + 1;
        }
    }
    return (
        <div>
            <Text type="secondary">Why this series is listed:</Text>
            <ul style={{ margin: "4px 0 0", paddingInlineStart: 18 }}>
                {classes.map(cls => {
                    const config = libraryCheckClassConfig(cls);
                    return (
                        <li key={cls} style={{ marginBottom: 2 }}>
                            <LibraryCheckClassTag value={cls} count={counts[cls] ?? 0} />{" "}
                            <Text>{config.description ?? "No description for this class."}</Text>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/**
 * Missing files found elsewhere: the folder and offset that explain them (or the tied pairs, or why there is no
 * proposal). "Relink..." (see SeriesFixActions) points the records to those files, with a preview first.
 */
function RelinkBlock({ relink }) {
    const proposal = relink.proposal ?? null;
    const alternatives = relink.alternatives ?? [];
    const later = "\"Relink...\" above shows, record by record, the file each one would point to: nothing changes until you confirm.";
    return (
        <>
            {proposal && (
                <Alert
                    type="info"
                    showIcon
                    title={
                        <span style={breakAll}>
                            {proposal.explained} of {proposal.missing} missing episode(s) were found in{" "}
                            <Text code>{libraryPath(proposal.library, proposal.folder)}</Text>{" "}
                            {proposal.parts ? "named as the parts of a film" : `with offset ${formatOffset(proposal.offset)}`}
                        </span>
                    }
                    description={
                        <>
                            <div>
                                {proposal.parts
                                    ? "For each of them, that folder has a file named as its part (\"<name>_part<N>\"): it is marked \"Proposed\" in the Candidates column of the record."
                                    : `For each of them, that folder has a file whose name is the provider name with the episode number shifted by ${formatOffset(proposal.offset)}: it is marked "Proposed" in the Candidates column of the record.`}
                            </div>
                            <div>{later}</div>
                        </>
                    }
                />
            )}
            {alternatives.length > 0 && (
                <Alert
                    type="warning"
                    showIcon
                    title="No single proposal: these folders and offsets are equally likely"
                    description={
                        <>
                            <ul style={{ margin: 0, paddingInlineStart: 18 }}>
                                {alternatives.map((alternative, index) => (
                                    <li key={index} style={breakAll}>
                                        <Text code>{libraryPath(alternative.library, alternative.folder)}</Text>{" "}
                                        {alternative.parts ? "named as parts" : `with offset ${formatOffset(alternative.offset)}`}:
                                        {` ${alternative.explained} missing episode(s) explained`}
                                    </li>
                                ))}
                            </ul>
                            <div>
                                They explain the same number of missing episodes: check the candidates of each record
                                and choose by hand in "Relink...": no row starts ticked. {later}
                            </div>
                        </>
                    }
                />
            )}
            {!proposal && alternatives.length === 0 && (
                <Alert
                    type="info"
                    showIcon
                    title="Some missing episodes have candidate files, but no folder and offset explains enough of them to propose one"
                    description={`The candidates of each record are listed below, with the offset each one would need: check them by hand, and choose them in "Relink..." (no row starts ticked). ${later}`}
                />
            )}
        </>
    );
}

/**
 * The season folder that explains the files on disk (association_differs), or the current one when only the episode
 * numbers of the records are old (records_stale), with the button that opens the drawer pre-filled with it
 */
function AssociationBlock({ series, association, seasonFolderDialog }) {
    const hasTracker = trackerTarget(series.tracker, series.tracker_id) !== null;
    const current = series.season_folder;
    const button = (
        <OpenSeasonFolderButton
            series={series}
            prefill={{ folder: association.folder, offset: association.offset, library: association.library, parts: association.parts }}
            refSuffix="association"
            seasonFolderDialog={seasonFolderDialog}
        />
    );
    const drawerText = hasTracker
        ? "The drawer opens pre-filled and shows its full preview first: nothing changes until you press Apply."
        : "These downloads have no trigger tracker: a season folder cannot be opened from here.";

    if (association.kind === "records_stale") {
        return (
            <Alert
                type="info"
                showIcon
                title="Only the episode numbers of the records are old"
                description={
                    <>
                        <div style={breakAll}>
                            Folder and file names already match the season folder{" "}
                            <Text code>{libraryPath(association.library, association.folder)}</Text> ({fitText(association)});
                            only the episode numbers of the records
                            are old. Applying the season folder again with these values updates the records only: the
                            preview shows "Record only" rows and no file is moved.
                        </div>
                        <div>{drawerText}</div>
                    </>
                }
                action={button}
            />
        );
    }

    const files = association.files_to_move ?? 0;
    return (
        <Alert
            type="info"
            showIcon
            title={
                <span style={breakAll}>
                    The files fit season folder <Text code>{libraryPath(association.library, association.folder)}</Text>{" "}
                    ({fitText(association)}, {association.records} episode(s))
                </span>
            }
            description={
                <>
                    <div style={breakAll}>
                        {association.create || !current
                            ? "The anime has no season folder yet: creating this one "
                            : `The current season folder is ${libraryPath(current.library, current.folder)} (${fitText(current)}): changing it to this one `}
                        {files === 0
                            ? "moves no file: only the records (or the season folder alone) change."
                            : `moves ${files} file(s) into ${libraryPath(association.library, association.folder)}.`}
                    </div>
                    <div>{drawerText}</div>
                </>
            }
            action={button}
        />
    );
}

/**
 * Informative notes, not counted as problems: episode numbers that a different offset would fix without moving any
 * file, and video files without a record
 */
function NoteBlock({ series, note, index, seasonFolderDialog }) {
    if (note.type === "episode_numbers") {
        const folder = series.season_folder?.folder ?? null;
        const hasTracker = trackerTarget(series.tracker, series.tracker_id) !== null;
        let drawerText = "These downloads have no trigger tracker: a season folder cannot be opened from here.";
        if (hasTracker) {
            drawerText = folder
                ? `The drawer opens with the current folder ${folder} and offset ${formatOffset(note.offset)}.`
                : `The anime has no season folder: the drawer opens with offset ${formatOffset(note.offset)}, choose the folder there.`;
        }
        return (
            <Alert
                type="info"
                showIcon
                title={`Note: with offset ${formatOffset(note.offset)} the episode numbers would match the file names`}
                description={
                    <>
                        {note.message && <div>{note.message}</div>}
                        <div style={breakAll}>
                            {drawerText} Informative: not counted as a problem.
                        </div>
                    </>
                }
                action={
                    <OpenSeasonFolderButton
                        series={series}
                        prefill={{ folder, offset: note.offset }}
                        refSuffix={`note-${index}`}
                        seasonFolderDialog={seasonFolderDialog}
                    />
                }
            />
        );
    }

    if (note.type === "unowned_files") {
        const names = note.names ?? [];
        const count = note.count ?? names.length;
        return (
            <Collapse
                size="small"
                items={[{
                    key: "files",
                    label: (
                        <span style={breakAll}>
                            Note: {count} video file(s) without a record in <Text code>{libraryPath(note.library, note.folder)}</Text>
                        </span>
                    ),
                    children: (
                        <>
                            <Text type="secondary">
                                Informative, not counted as a problem: they may have been put there by hand.
                            </Text>
                            <ul style={{ margin: "4px 0 0", paddingInlineStart: 18 }}>
                                {names.map(name => <li key={name} style={breakAll}>{name}</li>)}
                            </ul>
                            {count > names.length && (
                                <Text type="secondary">
                                    ... and {count - names.length} more (only the first {names.length} are listed).
                                </Text>
                            )}
                        </>
                    ),
                }]}
            />
        );
    }

    if (note.type === "association_fits") {
        // Records and files already fit the proposed season folder: the association block above shows it, with its
        // button; the note only makes the series listed
        return null;
    }

    // A note type this page does not know yet: shown as the server wrote it
    return <Alert type="info" showIcon title={`Note: ${note.type}`} description={note.message ?? null} />;
}

/**
 * The fixes offered for a series, each opening its drawer (a preview first, nothing changes until it is confirmed):
 * - "Relink..." when records are moved (candidates found) or missing with no candidate (a file picked by hand);
 * - "Mark as removed..." when files or folders are missing, or completed records are moved (never highlighted: the
 *   tooltip says that "Relink..." is their usual fix);
 * - "Unmark..." and "Redownload..." when records are marked as removed (and "Unmark..." is highlighted when the file
 *   of a marked record is back on disk).
 * Each button shows how many records it is offered for. Nothing is shown when no fix applies.
 *
 * @param {LibraryCheckSeries} series
 * @param {(kind: 'relink'|'mark'|'unmark'|'redownload', series: LibraryCheckSeries) => void} onFix
 */
function SeriesFixActions({ series, onFix }) {
    if (!onFix) {
        return null;
    }
    const relinkable = relinkRecords(series);
    const moved = relinkable.filter(record => recordHasClass(record, ["moved"])).length;
    const toMark = removedActionRecords(series, "mark");
    const movedToMark = toMark.filter(record => recordHasClass(record, ["moved"])).length;
    const marked = removedActionRecords(series, "unmark");
    const markedBack = marked.filter(record => record.file_status === "present").length;
    if (relinkable.length === 0 && toMark.length === 0 && marked.length === 0) {
        return null;
    }

    const relinkTooltip = moved > 0
        ? "Point the records to the files found on disk (or to files you pick by hand): only their folder and file change. A preview comes first."
        : "No candidate was found for these missing files: point them to files you pick by hand (e.g. an OVA renamed in \"Stagione 0\"). A preview comes first.";

    return (
        <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
            <Text type="secondary">Fixes (each shows a preview first: nothing changes until you confirm):</Text>
            {relinkable.length > 0 && (
                <Tooltip title={relinkTooltip}>
                    <Button size="small" type={moved > 0 ? "primary" : "default"} icon={<LinkOutlined />} onClick={() => onFix("relink", series)}>
                        Relink... ({relinkable.length})
                    </Button>
                </Tooltip>
            )}
            {toMark.length > 0 && (
                <Tooltip
                    title={movedToMark > 0
                        ? `${REMOVED_ACTION_CATALOG.mark.buttonTooltip} For ${movedToMark} of them a file that could be theirs was found: "Relink..." is the usual fix, so they start unticked.`
                        : REMOVED_ACTION_CATALOG.mark.buttonTooltip}
                >
                    <Button size="small" icon={<DeleteOutlined />} onClick={() => onFix("mark", series)}>
                        {REMOVED_ACTION_CATALOG.mark.button} ({toMark.length})
                    </Button>
                </Tooltip>
            )}
            {marked.length > 0 && (
                <Tooltip
                    title={markedBack > 0
                        ? `${REMOVED_ACTION_CATALOG.unmark.buttonTooltip} ${markedBack} marked file(s) are back on disk.`
                        : REMOVED_ACTION_CATALOG.unmark.buttonTooltip}
                >
                    <Button size="small" type={markedBack > 0 ? "primary" : "default"} icon={<UndoOutlined />} onClick={() => onFix("unmark", series)}>
                        {REMOVED_ACTION_CATALOG.unmark.button} ({marked.length})
                    </Button>
                </Tooltip>
            )}
            {marked.length > 0 && (
                <Tooltip title={REMOVED_ACTION_CATALOG.redownload.buttonTooltip}>
                    <Button size="small" icon={<DownloadOutlined />} onClick={() => onFix("redownload", series)}>
                        {REMOVED_ACTION_CATALOG.redownload.button} ({marked.length})
                    </Button>
                </Tooltip>
            )}
        </div>
    );
}

/**
 * Body of a series panel: why it is listed, the fixes offered, the relink proposal, the season folder proposal, the
 * notes and the records with issues
 *
 * @param {LibraryCheckSeries} series
 * @param {(id: number) => void} onOpenDownload opens the details of a download
 * @param seasonFolderDialog the useSeasonFolderDialog() of the page
 * @param {(kind: 'relink'|'mark'|'unmark'|'redownload', series: LibraryCheckSeries) => void} [onFix] opens the drawer
 *        of a fix for the series (the drawers live at page level)
 */
export function LibraryCheckSeriesBody({ series, onOpenDownload, seasonFolderDialog, onFix }) {
    const records = series.records ?? [];
    const notes = series.notes ?? [];
    return (
        <Space orientation="vertical" size={12} style={{ width: "100%" }}>
            <ClassExplanations series={series} />
            <SeriesFixActions series={series} onFix={onFix} />
            {series.relink && <RelinkBlock relink={series.relink} />}
            {series.association && (
                <AssociationBlock series={series} association={series.association} seasonFolderDialog={seasonFolderDialog} />
            )}
            {notes.map((note, index) => (
                <NoteBlock key={index} series={series} note={note} index={index} seasonFolderDialog={seasonFolderDialog} />
            ))}
            {records.length > 0
                ? <LibraryCheckRecordsTable records={records} onOpenDownload={onOpenDownload} />
                : <Text type="secondary">No record of this series has an issue: only the notes above.</Text>}
        </Space>
    );
}
