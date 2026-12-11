import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import SeasonFolderModal from "@AnimeBundle/components/season-folders/SeasonFolderModal";
import { findSeasonFolder } from "@AnimeBundle/components/season-folders/findSeasonFolder";
import { errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { App } from "antd";
import React from "react";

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
 * Opens SeasonFolderModal for one anime of a given tracker from outside the season folders page (a download, the
 * library check): to create its season folder, with the anime prefilled, or to edit the existing one.
 *
 * - openDialog(tracker, animeId, season, prefill): opens it right away; season is the existing season folder (edit),
 *   or null (create).
 * - checkAndOpen(tracker, animeId, ref, prefill): looks the season folder up first (404: create), then opens the
 *   dialog in the right mode. `checking` is the `ref` of the lookup running (default "tracker:id"), to show a loading
 *   state on the button that asked for it; a failed lookup is shown as an error message and opens nothing.
 *
 * `prefill` is optional ({folder, offset}, either may be null): the dialog opens with that folder and offset instead
 * of its usual initial values (see initialFolder/initialOffset of SeasonFolderModal), in whichever mode the season
 * folder calls for. Without it the dialog opens exactly as before.
 *
 * `dialog` must be rendered by the caller outside any table row: React events bubble through portals, so a click in
 * the dialog would also reach the row's onClick.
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
            onApplied={onApplied}
            onFailed={onFailed}
        />
    );

    return { openDialog, checkAndOpen, checking, dialog };
}
