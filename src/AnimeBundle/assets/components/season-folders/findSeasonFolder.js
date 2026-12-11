/**
 * The season folder of an anime, or null when it has none (the server answers 404). Any other failure rejects: it
 * must never be taken for "no season folder". No error handling: callers decide how to show a failure.
 *
 * A module of its own: the dialog, its anime search and the download shortcuts all use it.
 *
 * @param {AnimeBundleAPI} api
 * @param {string} tracker
 * @param {number} animeId
 * @returns {Promise<?{id: number, tracker: string, folder: string, episode_offset: number, created: string}>}
 */
export function findSeasonFolder(api, tracker, animeId) {
    return api
        .seasonFolders()
        .getId(tracker, animeId)
        .then(res => res.data, err => err?.response?.status === 404 ? null : Promise.reject(err));
}
