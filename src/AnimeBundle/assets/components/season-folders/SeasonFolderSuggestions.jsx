import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import {
    errorDetail,
    formatOffset,
    normalizeFolder,
    seriesFolderOf,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { FILMS_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import {
    AppstoreAddOutlined,
    FolderAddOutlined,
    FolderOutlined,
    ReloadOutlined,
    StepForwardOutlined,
    VideoCameraOutlined,
    WarningOutlined,
} from "@ant-design/icons";
import { Alert, Button, Flex, Form, Spin, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

// Muted lines of the section (loading, origin of a series folder, tracker error...)
const smallText = { fontSize: 12 };

/**
 * The kinds of suggestion (the "kind" of a SeasonFolderSuggestion): the icon of the button, and what the folder is,
 * the first line of its tooltip
 */
const SUGGESTION_KIND_CATALOG = {
    continue: {
        icon: <StepForwardOutlined />,
        description: suggestion => suggestion.after_episode !== null && suggestion.after_episode !== undefined
            ? `The folder already has other episodes, up to episode ${suggestion.after_episode}: this anime continues after them.`
            : "The folder already has other episodes: this anime continues after them.",
    },
    existing: {
        icon: <FolderOutlined />,
        description: () => "The folder exists and has no other episode.",
    },
    new_season: {
        icon: <FolderAddOutlined />,
        description: () => "The season folder does not exist yet: the operation creates it.",
    },
    new_series: {
        icon: <AppstoreAddOutlined />,
        description: () => "The series folder and its season folder do not exist yet: the operation creates them.",
    },
};

/**
 * Last segment of a folder: "/DrStone/Stagione 3" -> "Stagione 3"
 */
function lastSegment(folder) {
    return folder.slice(folder.lastIndexOf("/") + 1);
}

/**
 * Text of a suggestion button: "Continue Stagione 3 after episode 22 (+22)", "Use Stagione 2", "New Stagione 5",
 * "New series: /Name/Stagione 1". An unknown kind shows its folder and offset.
 *
 * @param {SeasonFolderSuggestion} suggestion
 */
function suggestionLabel(suggestion) {
    const season = lastSegment(suggestion.folder);
    switch (suggestion.kind) {
        case "continue": {
            const after = suggestion.after_episode !== null && suggestion.after_episode !== undefined
                ? ` after episode ${suggestion.after_episode}`
                : "";
            const offset = suggestion.offset === 0 ? "offset 0" : formatOffset(suggestion.offset);
            return `Continue ${season}${after} (${offset})`;
        }
        case "existing":
            return `Use ${season}`;
        case "new_season":
            return `New ${season}`;
        case "new_series":
            return `New series: ${suggestion.folder}`;
        default:
            return `${suggestion.folder} (${formatOffset(suggestion.offset)})`;
    }
}

/**
 * Why the offset of a suggestion is only a guess (its "confirm"), null when it is not
 *
 * @param {?string} confirm
 * @param {?string} firstEpisode the lowest provider episode of the anime's downloads
 */
function confirmText(confirm, firstEpisode) {
    switch (confirm) {
        case null:
        case undefined:
            return null;
        case "no_downloads":
            return "The anime has no download yet: check the offset.";
        case "no_episode_number":
            return "The provider episodes of the anime are not numbers: check the offset.";
        case "first_episode":
            return firstEpisode !== null && firstEpisode !== undefined
                ? `The first provider episode is ${firstEpisode}: check the offset.`
                : "The first provider episode is not where the numbering would start: check the offset.";
        default:
            return "Check the offset.";
    }
}

/**
 * Where a series folder comes from, for the line above its buttons; null for an unknown source
 *
 * @param {{source: string, anime: ?{id: number, title: ?string}}} group
 * @param {?string} providerName the series name of the provider file name
 */
function sourceText(group, providerName) {
    switch (group.source) {
        case "current":
            return "this anime's series folder";
        case "related":
            return group.anime
                ? `season folder of ${group.anime.title ?? `#${group.anime.id}`}`
                : "season folder of an earlier part of the series";
        case "file_name":
            // The name is worth showing only when the folder is not named like it ("MobPsycho1002" -> "/MobPsycho100")
            return providerName && providerName !== lastSegment(group.folder)
                ? `from the provider file name (${providerName})`
                : "from the provider file name";
        default:
            return null;
    }
}

/**
 * The suggestions grouped by series folder (the parent of their folder), in the order of the server: the groups in
 * the order of their first suggestion, the suggestions of a group in their own order. A series folder without
 * suggestions (e.g. the season folder of an earlier part that is missing on disk) has no group.
 *
 * @param {SeasonFolderSuggestions} data
 * @return {{folder: string, source: string, exists: boolean, anime: ?{id: number, title: ?string}, suggestions: SeasonFolderSuggestion[]}[]}
 */
function groupSuggestions(data) {
    const seriesFolders = new Map((data.series_folders ?? []).map(series => [normalizeFolder(series.folder), series]));
    const groups = new Map();
    for (const suggestion of data.suggestions ?? []) {
        const parent = seriesFolderOf(suggestion.folder);
        if (!groups.has(parent)) {
            const series = seriesFolders.get(parent) ?? null;
            groups.set(parent, {
                folder: parent,
                // The suggestion knows the source of its series folder too, should the list miss it
                source: series?.source ?? suggestion.series_source,
                exists: series?.exists ?? suggestion.kind !== "new_series",
                anime: series?.anime ?? null,
                suggestions: [],
            });
        }
        groups.get(parent).suggestions.push(suggestion);
    }
    return [...groups.values()];
}

/**
 * Tooltip of a suggestion button: what the folder is, its full path, the offset, and why the offset needs a check.
 *
 * @param {SeasonFolderSuggestion} suggestion
 * @param {?string} firstEpisode
 */
function SuggestionTooltip({ suggestion, firstEpisode }) {
    const kind = SUGGESTION_KIND_CATALOG[suggestion.kind];
    const warning = confirmText(suggestion.confirm, firstEpisode);
    const providerContinues = suggestion.kind === "continue" && suggestion.offset === 0;
    return (
        <>
            {kind && <div>{kind.description(suggestion)}</div>}
            <div>Folder: {suggestion.folder}</div>
            <div>Episode offset: {formatOffset(suggestion.offset)}</div>
            {providerContinues && <div>The provider already continues the numbering: no offset is needed.</div>}
            {warning && <div><WarningOutlined /> {warning}</div>}
        </>
    );
}

/**
 * Folder and offset suggestions of the season folder dialog (SeasonFolderModal), shown under the folder and the
 * episode offset: one button per season folder, grouped by series folder. A click fills BOTH fields of the form with
 * the folder and the offset of the suggestion (onPick): it never applies anything, and nothing is filled without a
 * click, so a pre-filled dialog (the library check) keeps its values. The dialog then reloads its preview for the new
 * inputs, as for any change, and only "Apply" executes.
 *
 * The server (GET /{tracker}/anime/{id}/season-folder-suggestions, SeasonFolderSuggester) looks at the series folders
 * of the anime, most trusted first: its own (edit), the ones of the earlier parts of the series on the tracker
 * (prequels and parents), and the one the provider file name gives. In every existing one it suggests its "Stagione N"
 * folders and a new season folder; a series folder of the file name that does not exist gives a new series folder.
 *
 * - Each group starts with a muted line: the series folder, where it comes from ("this anime's series folder",
 *   "season folder of <earlier part>", "from the provider file name") and "new folder" when it does not exist yet.
 * - Buttons: "Continue Stagione 3 after episode 22 (+22)" (an existing season folder with other episodes; "(offset 0)"
 *   when the provider already continues the numbering), "Use Stagione 2" (an existing season folder with nothing
 *   else in it), "New Stagione 5" (a new season folder), "New series: /Name/Stagione 1". The tooltip gives the full
 *   folder and the offset. A suggestion whose offset is only a guess (no download yet, provider episodes that are not
 *   numbers, or a first provider episode that is not where the numbering would start) has a warning icon, and its
 *   tooltip says why.
 * - The button matching the current folder AND offset of the form is shown as selected.
 * - States: loading ("Looking for suggestions..."), a failed request (muted, with the server detail and a retry), the
 *   library disk unreadable (a warning with the server message, no suggestion), the tracker not read completely (a
 *   muted line, its error in the tooltip: some or all earlier parts may be missing, the anime's own series folder and
 *   the file name still give their suggestions), no suggestion at all.
 *
 * The suggestions are loaded when the dialog is open and again only when the tracker or the anime changes (never on
 * the folder or offset typed); the answer for a previous anime is ignored, and its buttons are hidden while the new
 * one loads. The first request can take a few seconds (the tracker is read, then cached by the server for a day).
 * Each answer for the current anime (null after an error) is given to `onLoaded`: the dialog reads from it whether
 * there is a films library and which library a new season folder starts on.
 *
 * In the films library (`library` "films") there is one suggestion: the "Title (Year)" folder of the anime (the title
 * of the tracker without the characters a folder name cannot hold, the year of the tracker), "new folder" when it does
 * not exist yet, and a warning when the tracker gave no year (add it by hand: Plex needs it).
 *
 * @param {boolean} open whether the dialog is open (nothing is loaded while it is closed)
 * @param {string} tracker the tracker of the anime
 * @param {?number} animeId the anime (nothing is shown without it)
 * @param {?string} library the library of the form: "films" shows the film folder, anything else the series ones
 * @param {(data: ?SeasonFolderSuggestions) => void} [onLoaded] each answer for the current anime (null after an error)
 * @param {?string} folder the folder of the form, to show the matching suggestion as selected
 * @param {?number} offset the episode offset of the form, idem
 * @param {(folder: string, offset: number) => void} onPick fills the folder and the offset of the form
 */
export default function SeasonFolderSuggestions({ open, tracker, animeId, library = null, onLoaded, folder, offset, onPick }) {
    const api = useBackendApi();
    const { token } = theme.useToken();
    // The latest api without reloading when its object changes: only the tracker and the anime reload
    const apiRef = React.useRef(api);
    apiRef.current = api;
    const onLoadedRef = React.useRef(onLoaded);
    onLoadedRef.current = onLoaded;

    const key = open && tracker && animeId ? `${tracker}:${animeId}` : null;
    // {key, data, error}: the answer (or the error) and the tracker and anime it was asked for
    const [result, setResult] = React.useState(null);
    const [reloadToken, setReloadToken] = React.useState(0);

    React.useEffect(() => {
        if (key === null) {
            return undefined;
        }
        // A late answer for a previous anime (or a closed dialog) is dropped
        let current = true;
        apiRef.current.seasonFolders().suggestions(tracker, animeId)
            .then(res => {
                if (current) {
                    setResult({ key, data: res.data, error: null });
                    onLoadedRef.current?.(res.data);
                }
            })
            .catch(err => {
                if (current) {
                    setResult({ key, data: null, error: errorDetail(err, "The request failed.") });
                    onLoadedRef.current?.(null);
                }
            });
        return () => {
            current = false;
        };
    }, [key, tracker, animeId, reloadToken]);

    // Only the answer for the current anime is shown: another one means it is still loading
    const shown = result !== null && result.key === key ? result : null;
    const data = shown?.data ?? null;
    const groups = React.useMemo(() => data === null ? [] : groupSuggestions(data), [data]);

    if (key === null) {
        return null;
    }

    const currentFolder = folder ? normalizeFolder(folder) : null;
    const isSelected = suggestion => currentFolder !== null
        && normalizeFolder(suggestion.folder) === currentFolder
        && offset === suggestion.offset;

    let content;
    if (shown === null) {
        content = (
            <Flex gap={8} align="center">
                <Spin size="small" />
                <Text type="secondary" style={smallText}>Looking for suggestions...</Text>
            </Flex>
        );
    } else if (shown.error !== null) {
        content = (
            <Flex gap={4} align="center" wrap>
                <Text type="secondary" style={smallText}>No suggestion could be loaded: {shown.error}</Text>
                <Button
                    size="small"
                    type="link"
                    icon={<ReloadOutlined />}
                    onClick={() => {
                        setResult(null);
                        setReloadToken(count => count + 1);
                    }}
                >
                    Retry
                </Button>
            </Flex>
        );
    } else if (data.unreachable) {
        content = <Alert type="warning" showIcon title={data.unreachable} />;
    } else if (library === FILMS_LIBRARY) {
        const film = data.film ?? null;
        const selected = film !== null && currentFolder === normalizeFolder(film.folder);
        content = film === null ? (
            <Text type="secondary" style={smallText}>No suggestion: the tracker gave no title. Type the folder as "Title (Year)".</Text>
        ) : (
            <Flex vertical gap={4}>
                <div style={{ overflowWrap: "anywhere" }}>
                    <Text type="secondary" style={smallText}>
                        <VideoCameraOutlined /> The film folder, named as Plex recognizes it{!film.exists && " · new folder"}
                    </Text>
                </div>
                <Flex wrap gap={6}>
                    <Tooltip title={<><div>Title on the tracker: {film.title}</div><div>Folder: {film.folder}</div></>}>
                        <Button
                            size="small"
                            type={selected ? "primary" : "default"}
                            icon={film.year ? (film.exists ? <FolderOutlined /> : <FolderAddOutlined />) : <WarningOutlined style={selected ? undefined : { color: token.colorWarning }} />}
                            aria-pressed={selected}
                            onClick={() => onPick(film.folder, 0)}
                            style={{ maxWidth: "100%", height: "auto", minHeight: token.controlHeightSM, whiteSpace: "normal", overflowWrap: "anywhere", textAlign: "start" }}
                        >
                            {`Use ${film.folder}`}
                        </Button>
                    </Tooltip>
                </Flex>
                {!film.year && (
                    <Text type="secondary" style={smallText}>
                        <WarningOutlined /> The tracker gave no year: add it to the folder name, e.g. "{film.folder.replace(/^\//, "")} (2022)".
                    </Text>
                )}
            </Flex>
        );
    } else {
        // The walk of the earlier parts goes on past an anime it cannot read: some or all of them may be missing,
        // while the anime's own series folder (edit) and the file name still give their suggestions
        const trackerLabel = TRACKER_CATALOG[tracker]?.label ?? "The tracker";
        const trackerText = `${trackerLabel} could not be read completely: suggestions from the earlier parts of the series may be missing.`;
        content = (
            <Flex vertical gap={8}>
                {groups.map(group => {
                    const source = sourceText(group, data.provider_name);
                    return (
                        <div key={group.folder}>
                            <div style={{ marginBottom: 4, overflowWrap: "anywhere" }}>
                                <Text type="secondary" style={smallText}>
                                    <FolderOutlined /> {group.folder}
                                    {source && ` · ${source}`}
                                    {!group.exists && " · new folder"}
                                </Text>
                            </div>
                            <Flex wrap gap={6}>
                                {group.suggestions.map(suggestion => {
                                    const selected = isSelected(suggestion);
                                    const needsCheck = confirmText(suggestion.confirm, data.first_episode) !== null;
                                    const icon = needsCheck
                                        // On the selected (primary) button the icon keeps the text color
                                        ? <WarningOutlined style={selected ? undefined : { color: token.colorWarning }} />
                                        : (SUGGESTION_KIND_CATALOG[suggestion.kind]?.icon ?? <FolderOutlined />);
                                    return (
                                        <Tooltip
                                            key={suggestion.folder}
                                            title={<SuggestionTooltip suggestion={suggestion} firstEpisode={data.first_episode} />}
                                        >
                                            <Button
                                                size="small"
                                                type={selected ? "primary" : "default"}
                                                icon={icon}
                                                aria-pressed={selected}
                                                onClick={() => onPick(suggestion.folder, suggestion.offset)}
                                                // A long path wraps instead of overflowing the drawer on a phone
                                                style={{
                                                    maxWidth: "100%",
                                                    height: "auto",
                                                    minHeight: token.controlHeightSM,
                                                    whiteSpace: "normal",
                                                    overflowWrap: "anywhere",
                                                    textAlign: "start",
                                                }}
                                            >
                                                {suggestionLabel(suggestion)}
                                            </Button>
                                        </Tooltip>
                                    );
                                })}
                            </Flex>
                        </div>
                    );
                })}
                {groups.length === 0 && (
                    <Text type="secondary" style={smallText}>No suggestion: choose or type the folder.</Text>
                )}
                {data.tracker_error && (
                    <Tooltip title={data.tracker_error}>
                        <Text type="secondary" style={smallText}>
                            <WarningOutlined /> {trackerText}
                        </Text>
                    </Tooltip>
                )}
            </Flex>
        );
    }

    return (
        <Form.Item
            label="Suggestions"
            tooltip="A suggestion fills the folder and the episode offset: the preview below shows what happens, and nothing changes until Apply."
        >
            {content}
        </Form.Item>
    );
}
