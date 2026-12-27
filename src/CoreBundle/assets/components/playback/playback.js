/**
 * Where a video or an audio was left, in whole seconds
 *
 * @typedef {{position: number, duration: number}} SavedPosition
 */

/**
 * Where a player reads and writes the position of its file
 *
 * @typedef {Object} Playback
 * @property {() => Promise<{position: ?number, duration: ?number}>} load nulls when it was never played
 * @property {(position: number, duration: number) => void} save
 */

// Seconds of playback between two saves
const SAVE_EVERY = 12;
// Seconds of playback before the first save: a file only looked at keeps the position it had
const NOT_BEFORE = 5;
// Dragging the progress bar moves the video many times: only where it stops counts
const SEEK_DELAY = 1000;

// The rest is the credits
const WATCHED_FROM = 0.95;

/**
 * Whether it was played to the end, or near enough: then it starts from the beginning again
 *
 * @param {SavedPosition} saved
 * @returns {boolean}
 */
export function isWatched({ position, duration }) {
    return position >= duration * WATCHED_FROM;
}

/**
 * "12:34", "1:02:34"
 *
 * @param {number} seconds
 * @returns {string}
 */
export function formatPosition(seconds) {
    const pad = number => String(number).padStart(2, "0");
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor(seconds / 60) % 60;
    return `${hours > 0 ? `${hours}:${pad(minutes)}` : minutes}:${pad(seconds % 60)}`;
}

/**
 * How much of a file was played, in words: "12:34 of 23:40", or that it was played to the end
 *
 * @param {SavedPosition} saved
 * @param {string} type "video" or "audio"
 * @returns {string}
 */
export function describePlayback(saved, type) {
    if (isWatched(saved)) {
        return type === "audio" ? "Played" : "Watched";
    }
    return `${formatPosition(saved.position)} of ${formatPosition(saved.duration)}`;
}

/**
 * Saves the position of a player: every few seconds while it plays, when it is paused, when another point is chosen, and
 * when the player or the page is left.
 *
 * @param {HTMLMediaElement} media
 * @param {(position: number, duration: number, played: number) => void} save `played`: the seconds played so far
 * @returns {() => void} stops, after a last save
 */
export function trackPlayback(media, save) {
    let played = 0;
    let lastPosition = null;
    let lastTime = media.currentTime;
    let seekTimer = null;

    const send = () => {
        const position = Math.floor(media.currentTime);
        const duration = Math.floor(media.duration);
        // Without a duration it is not loaded yet, or it has no end
        if (played < NOT_BEFORE || !Number.isFinite(duration) || duration < 1 || position === lastPosition) {
            return;
        }
        lastPosition = position;
        save(Math.min(position, duration), duration, played);
    };
    const onSeeked = () => {
        clearTimeout(seekTimer);
        seekTimer = setTimeout(send, SEEK_DELAY);
    };
    // A phone can close a page in the background without telling it
    const onVisibilityChange = () => document.hidden && send();

    const timer = setInterval(() => {
        // A player that waits for its data is not paused, but it stays where it is
        const moved = media.currentTime !== lastTime;
        lastTime = media.currentTime;
        if (media.paused || !moved) {
            return;
        }
        played += 1;
        if (played % SAVE_EVERY === 0) {
            send();
        }
    }, 1000);
    // The end of the file is a pause too
    media.addEventListener("pause", send);
    media.addEventListener("seeked", onSeeked);
    window.addEventListener("pagehide", send);
    document.addEventListener("visibilitychange", onVisibilityChange);

    return () => {
        clearInterval(timer);
        clearTimeout(seekTimer);
        media.removeEventListener("pause", send);
        media.removeEventListener("seeked", onSeeked);
        window.removeEventListener("pagehide", send);
        document.removeEventListener("visibilitychange", onVisibilityChange);
        send();
    };
}

/**
 * The position of a file of a file manager, on the server
 *
 * @param {import("@CoreBundle/components/file-manager/FileManagerApi").FileManagerAPI} api
 * @param {string} id
 * @param {?import("@CoreBundle/components/file-manager/playback/usePositions").Positions} [positions] the ones shown in
 *        the page, to change with it
 * @returns {Playback}
 */
export function filePlayback(api, id, positions = null) {
    return {
        load: () => api.fmPosition(id).then(res => res.data),
        save: (position, duration) => {
            positions?.set(id, { position, duration });
            // Nothing to tell the user: the next save is a few seconds away
            api.fmSavePosition(id, position, duration).catch(() => {});
        },
    };
}
