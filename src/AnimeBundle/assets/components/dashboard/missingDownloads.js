import { errorDetail } from "../../../../CoreBundle/assets/api-utils.js";
import { stopsEveryItem } from "../../../../CoreBundle/assets/components/selection/bulkResult.js";
import { formatCount } from "../../../../CoreBundle/assets/format-utils.js";

/**
 * The "Download" action on the missing episodes of the dashboard (see the README of the bundle, "Dashboard").
 *
 * Without components and aliases: the tests import it.
 */

// The link of each episode is looked for twice, one at a time: more in one request could reach the time limit of the server
const EPISODES_PER_REQUEST = 50;

const LIBRARY_UNREADABLE = "The library could not be read, so a file added by hand would look missing. Try again when it is back.";

const OTHER_PAGE = "Open its row to look on another page.";

// The server took the anime of the other tracker for the download, which has no season folder
const IN_TEMP = "Its file would go to the temp folder, because the anime is not in the list of this tracker";

const RETRIED = ["failed", "cancelled"];
const GONE = "file_missing";

/**
 * Whether a download with this reason is queued again. The one of a file that is gone only when it is asked for: the
 * file may have been deleted on purpose
 */
const isRetried = (reason, again) => RETRIED.includes(reason) || (again && reason === GONE);

const isNeverDownloaded = ({ reason }) => reason === "never_downloaded";

/**
 * How many episodes of these rows the action is about
 *
 * @param {MissingAnime[]} rows
 * @returns {{neverDownloaded: number, retried: number, gone: number, notOut: number}} notOut: they are not counted as
 *          missing, but the page is looked at for them too
 */
export function countEpisodes(rows) {
    const countOf = reasons => rows
        .flatMap(row => row.reasons)
        .reduce((total, { reason, count }) => total + (reasons.includes(reason) ? count : 0), 0);
    return {
        neverDownloaded: countOf(["never_downloaded"]),
        retried: countOf(RETRIED),
        gone: countOf([GONE]),
        notOut: rows.reduce((total, row) => total + (row.reasons.some(isNeverDownloaded) ? row.not_out : 0), 0),
    };
}

/**
 * Whether the action has something to do for this anime
 *
 * @param {MissingAnime} row
 * @param {boolean} again also the episodes whose file is gone
 */
export function hasWork(row, again) {
    return row.reasons.some(item => isNeverDownloaded(item) || isRetried(item.reason, again));
}

/**
 * An error like the one of a refused request, for useBulkAction: a 503 also stops the other anime
 */
function refusal(status, detail) {
    return Object.assign(new Error(detail), { response: { status, data: { detail } } });
}

/**
 * Queues the missing episodes of one anime: retries its failed and cancelled downloads, and adds the never downloaded
 * episodes that its provider page has, with the requests of "Add download" (a preview, then only what it would tick).
 *
 * What is missing is read again first. The rows of the page may be old, and "Try again" runs on the same ones: a
 * download that was queued meanwhile must not be queued twice, and one that has its file again would replace it.
 *
 * @param {AnimeBundleAPI} api
 * @param {string} tracker
 * @param {number} id the anime, which has a season folder
 * @param {Object} options
 * @param {boolean} options.again also downloads again the episodes whose file is gone
 * @param {() => boolean} options.isStopped asked before each request that queues something: what is left is then not sent
 * @param {(search: MissingEpisodesSearch) => ?string} options.notFoundText the episodes the page does not have
 * @param {(row: DownloadRequestRow) => string} options.outcomeText why an episode is not queued
 * @returns {Promise<void>} rejected when something is left, with what was queued and the reasons in response.data.detail
 */
export async function downloadMissing(api, tracker, id, { again, isStopped, notFoundText, outcomeText }) {
    const { data: { missing } } = await api.seasonFolders().details(tracker, id);
    if (!missing.disk_read) {
        throw refusal(503, LIBRARY_UNREADABLE);
    }
    const own = missing.rows.filter(row => row.anime_id === id);
    let queued = 0;
    const problems = [];
    // One refused request does not stop the next one, unless it would fail in the same way
    const attempt = async (request, prefix = "") => {
        try {
            await request();
        } catch (err) {
            if (stopsEveryItem(err)) {
                throw err;
            }
            problems.push(prefix + errorDetail(err));
        }
    };

    // A download with several episodes may have several rows
    const retries = new Map(own.filter(row => isRetried(row.reason, again)).map(row => [row.download_id, row.episodes]));
    let stopped = false;
    for (const [downloadId, episodes] of retries) {
        stopped ||= isStopped();
        if (stopped) {
            break;
        }
        await attempt(async () => {
            await api.downloads().retry(downloadId);
            queued += 1;
        }, `Episode ${episodes}: `);
    }

    // Reason => episodes: many are often refused for the same one
    const refused = new Map();
    const add = async (url, episodeUrls, save) => {
        const { data } = await api.downloads().add({ url, all: false, filter: true, manual: true, save, episode_urls: episodeUrls });
        const isInTemp = row => row.default_selected && row.no_season_folder === true;
        data.results.filter(row => !row.default_selected || isInTemp(row)).forEach(row => {
            const reason = isInTemp(row) ? IN_TEMP : outcomeText(row);
            refused.set(reason, [...(refused.get(reason) ?? []), row.provider_episode]);
        });
        if (data.missing.length > 0) {
            problems.push(`${formatCount(data.missing.length, "episode")} ${data.missing.length === 1 ? "is" : "are"} no longer on the page`);
        }
        return data.results.filter(row => row.default_selected && !isInTemp(row)).map(row => row.episode_url);
    };
    const addFromPage = async () => {
        const { data: search } = await api.listAnime().searchMissing(tracker, id);
        if (search.status === "library_unreachable") {
            throw refusal(503, search.message);
        }
        if (["no_page", "unreadable", "other_anime"].includes(search.status)) {
            problems.push(search.status === "unreadable" ? `The provider page could not be read: ${search.message}` : search.message, OTHER_PAGE);
        }
        const notFound = notFoundText(search);
        if (notFound) {
            problems.push(notFound, OTHER_PAGE);
        }
        for (let start = 0; start < search.episodes.length; start += EPISODES_PER_REQUEST) {
            stopped ||= isStopped();
            if (stopped) {
                return;
            }
            const found = search.episodes.slice(start, start + EPISODES_PER_REQUEST).map(episode => episode.episode_url);
            const chosen = await add(search.page_url, found, false);
            if (chosen.length > 0) {
                queued += (await add(search.page_url, chosen, true)).length;
            }
        }
    };
    if (own.some(isNeverDownloaded) && !stopped) {
        await attempt(addFromPage);
    }
    refused.forEach((episodes, reason) => problems.push(`${episodes.length === 1 ? "Episode" : "Episodes"} ${episodes.join(", ")}: ${reason}`));

    if (stopped) {
        problems.push("Stopped before the end");
    }
    if (problems.length > 0) {
        throw refusal(409, [...(queued > 0 ? [`${formatCount(queued, "download")} queued`] : []), ...problems]
            .map(text => /[.!?]$/.test(text) ? text : `${text}.`)
            .join(" "));
    }
}
