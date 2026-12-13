import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import SeasonFolderModal from "@AnimeBundle/components/season-folders/SeasonFolderModal";
import { findSeasonFolder } from "@AnimeBundle/components/season-folders/findSeasonFolder";
import { errorDetail, formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { OneLine } from "@CoreBundle/components/detail/DetailDrawer";
import { EditOutlined, FolderAddOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { App, Button, Spin, Tooltip, Typography } from "antd";
import { FILMS_LIBRARY, LibraryTag, libraryPath } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text, Link } = Typography;

/**
 * The trigger tracker of a download (the tracker its folder and offset come from), as {tracker, tracker_id}, or
 * null when it has none or the tracker is unknown to the interface.
 *
 * @param {?Object} download a download of GET /downloads/{id}: its `trackers` (keyed by tracker name) carry `is_trigger`
 */
export function triggerTrackerOf(download) {
    const trigger = Object.values(download?.trackers ?? {}).find(t => t?.is_trigger) ?? null;
    return trackerTarget(trigger?.tracker, trigger?.tracker_id);
}

/**
 * {tracker, tracker_id} when both are usable for a season folder (a known tracker and a positive id, a numeric
 * string included), null otherwise
 */
export function trackerTarget(tracker, trackerId) {
    const id = trackerId === null || trackerId === undefined || trackerId === "" ? NaN : Number(trackerId);
    if (!tracker || !TRACKER_CATALOG[tracker] || !Number.isSafeInteger(id) || id <= 0) {
        return null;
    }
    return { tracker, tracker_id: id };
}

const IDLE_LOOKUP = { status: "idle", season: null, error: null };
const LOADING_LOOKUP = { status: "loading", season: null, error: null };

/**
 * The season folder of one anime, looked up when the tracker or the id change, and again when `reloadToken` changes
 * (after the association was created or edited). Nothing is looked up while either is null.
 *
 * status: "idle" (nothing to look up), "loading", "none" (the server answered 404), "found" (season is the season
 * folder) or "error" (any other failure, with its message: never taken for "none").
 *
 * @param {?string} tracker
 * @param {?number} animeId
 * @param {number} reloadToken
 * @returns {{status: 'idle'|'loading'|'none'|'found'|'error', season: ?Object, error: ?string}}
 */
export function useSeasonFolderLookup(tracker, animeId, reloadToken = 0) {
    const api = useBackendApi();
    const key = tracker && animeId ? `${tracker}:${animeId}:${reloadToken}` : null;
    // {key, status, season, error}: the answer, for the key it was asked for
    const [result, setResult] = React.useState(null);

    React.useEffect(() => {
        if (key === null) {
            // Nothing kept: when the same anime is looked up again (the details reopened), its old answer is stale
            setResult(null);
            return undefined;
        }
        // A late answer for another key is dropped
        let active = true;
        findSeasonFolder(api, tracker, animeId).then(
            season => {
                if (active) {
                    setResult({ key, status: season ? "found" : "none", season, error: null });
                }
            },
            err => {
                if (active) {
                    setResult({ key, status: "error", season: null, error: errorDetail(err, "The season folder could not be checked.") });
                }
            }
        );
        return () => {
            active = false;
        };
    }, [api, key, tracker, animeId]);

    if (key === null) {
        return IDLE_LOOKUP;
    }
    return result?.key === key ? result : LOADING_LOOKUP;
}

/**
 * Opens SeasonFolderModal for one anime of a given tracker from outside the season folders page (the detail drawer,
 * the downloads table, the library check): to create its season folder, with the anime prefilled, or to edit the
 * existing one.
 *
 * - openDialog(tracker, animeId, season, prefill): opens it right away; season is the existing season folder (edit),
 *   or null (create).
 * - checkAndOpen(tracker, animeId, ref, prefill): looks the season folder up first (404: create), then opens the
 *   dialog in the right mode. `checking` is the `ref` of the lookup running (default "tracker:id"), to show a loading
 *   state on the button that asked for it; a failed lookup is shown as an error message and opens nothing.
 *
 * `prefill` is optional ({folder, offset, library, parts}, any may be null): the dialog opens with them instead of
 * its usual initial values (see initialFolder/initialOffset/initialLibrary/initialParts of SeasonFolderModal), in
 * whichever mode the season folder calls for. Without it the dialog opens exactly as before.
 *
 * `dialog` must be rendered by the caller outside any table row: React events bubble through portals, so a click in
 * the dialog would also reach the row's onClick. For the same reason of nesting it is never rendered inside the
 * detail drawer: the drawer's provider renders its own next to the drawer, so that it opens above it.
 *
 * @param {() => void} [onApplied] after a successful creation or edit (the dialog closes itself)
 * @param {() => void} [onFailed] after a failed execution
 */
export function useSeasonFolderDialog({ onApplied, onFailed } = {}) {
    const api = useBackendApi();
    const { message } = App.useApp();
    // {key, tracker, animeId, season, prefill}
    const [target, setTarget] = React.useState(null);
    const [open, setOpen] = React.useState(false);
    const [checking, setChecking] = React.useState(null);
    const sequence = React.useRef(0);
    const checkingRef = React.useRef(null);

    const openDialog = React.useCallback((tracker, animeId, season = null, prefill = null) => {
        // A new key builds a new dialog that already has these props when it opens (its form reads them then)
        const key = ++sequence.current;
        setTarget({ key, tracker, animeId, season, prefill });
        setOpen(true);
    }, []);

    const checkAndOpen = React.useCallback((tracker, animeId, ref = `${tracker}:${animeId}`, prefill = null) => {
        // One lookup at a time: a second click while one runs is ignored
        if (checkingRef.current !== null) {
            return;
        }
        checkingRef.current = ref;
        setChecking(ref);
        findSeasonFolder(api, tracker, animeId)
            .then(
                season => openDialog(tracker, animeId, season, prefill),
                err => message.error(errorDetail(err, "The season folder could not be checked."), 5)
            )
            .finally(() => {
                checkingRef.current = null;
                setChecking(null);
            });
    }, [api, message, openDialog]);

    const dialog = target && (
        <SeasonFolderModal
            key={target.key}
            open={open}
            setOpen={setOpen}
            tracker={target.tracker}
            season={target.season}
            initialAnimeId={target.season ? null : target.animeId}
            initialFolder={target.prefill?.folder ?? null}
            initialOffset={target.prefill?.offset ?? null}
            initialLibrary={target.prefill?.library ?? null}
            initialParts={target.prefill?.parts ?? null}
            onApplied={onApplied}
            onFailed={onFailed}
        />
    );

    return { openDialog, checkAndOpen, checking, dialog };
}

/**
 * Button of the season folder of one anime (a download's trigger tracker, or an anime of the list), from a lookup
 * done when the detail opens (useSeasonFolderLookup): "Associate folder" when the anime has none, "Edit association"
 * when it has one. When the lookup failed, the button looks the season folder up again on click and opens the dialog
 * in the right mode. An admin action: the details show it only to anime admins.
 *
 * @param {{tracker: string, tracker_id: number}} trigger the anime
 * @param lookup the useSeasonFolderLookup() result for that anime
 * @param {boolean} checking a click-time lookup is running
 * @param {(season: ?Object) => void} onOpen opens the dialog: create (null) or edit (the season folder)
 * @param {() => void} onCheckAndOpen looks the season folder up, then opens the dialog
 */
export function SeasonFolderButton({ trigger, lookup, checking, onOpen, onCheckAndOpen }) {
    const trackerLabel = TRACKER_CATALOG[trigger.tracker]?.label ?? trigger.tracker;
    switch (lookup.status) {
        case "none":
            return (
                <Tooltip title={`The ${trackerLabel} anime ${trigger.tracker_id} has no season folder: choose its folder and offset`}>
                    <Button size="small" icon={<FolderAddOutlined />} onClick={() => onOpen(null)}>
                        Associate folder
                    </Button>
                </Tooltip>
            );
        case "found":
            return (
                <Tooltip title={`Season folder: ${lookup.season.folder}, offset ${formatOffset(lookup.season.episode_offset ?? 0)}`}>
                    <Button size="small" icon={<EditOutlined />} onClick={() => onOpen(lookup.season)}>
                        Edit association
                    </Button>
                </Tooltip>
            );
        case "error":
            return (
                <Tooltip title={`${lookup.error} Click to check again.`}>
                    <Button size="small" icon={<FolderOpenOutlined />} loading={checking} onClick={onCheckAndOpen}>
                        Season folder...
                    </Button>
                </Tooltip>
            );
        default:
            return (
                <Button size="small" icon={<FolderOpenOutlined />} loading disabled>
                    Season folder
                </Button>
            );
    }
}

/**
 * The season folder of one anime as a detail value, from the same lookup as SeasonFolderButton: its folder, which
 * opens the season folder detail of that tracker and anime, and its offset; "None" when the anime has no season
 * folder, the error when the lookup failed. Shown to every user: only the button is for admins.
 *
 * @param {string} tracker the tracker of the anime (a download's trigger tracker, not the one selected in the page)
 * @param {number} animeId
 * @param lookup the useSeasonFolderLookup() result for that anime
 */
export function SeasonFolderLink({ tracker, animeId, lookup }) {
    const { openDetail } = useDetailDrawer();
    switch (lookup.status) {
        case "found":
            return (
                <OneLine>
                    <div style={{ display: "flex", alignItems: "center", gap: 6 }}>
                        {/* Link only takes a boolean ellipsis: the tooltip is around it */}
                        <LibraryTag library={lookup.season.library} />
                        <Tooltip title={`Open the season folder ${libraryPath(lookup.season.library, lookup.season.folder)}`}>
                            <Link
                                ellipsis
                                style={{ minWidth: 0 }}
                                onClick={() => openDetail({ type: "season_folder", tracker, id: animeId })}
                            >
                                {lookup.season.folder}
                            </Link>
                        </Tooltip>
                        <Text type="secondary" style={{ flex: "none", whiteSpace: "nowrap" }}>
                            {/* A film has no offset */}
                            {lookup.season.library === FILMS_LIBRARY
                                ? (lookup.season.parts ? "film in parts" : "film")
                                : `offset ${formatOffset(lookup.season.episode_offset ?? 0)}`}
                        </Text>
                    </div>
                </OneLine>
            );
        case "none":
            return <Text type="secondary">None: the files go to the temp folder</Text>;
        case "error":
            return <Text type="danger">{lookup.error}</Text>;
        case "loading":
            return <Spin size="small" />;
        default:
            return <Text type="secondary">-</Text>;
    }
}
