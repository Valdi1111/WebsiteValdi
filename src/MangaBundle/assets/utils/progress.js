/** "volume" or "chapter" when all the parts are, else "part" */
const nounOf = ({ parts_count: parts, volumes_count: volumes }) => (volumes === 0 ? 'chapter' : volumes === parts ? 'volume' : 'part');

/**
 * "12 / 40 chapters", or "40 chapters" when none is read
 *
 * @param {Object} series
 * @returns {string}
 */
export function seriesProgress(series) {
    const { parts_count: count, finished_count: finished } = series;
    return `${finished > 0 ? `${finished} / ` : ''}${count} ${nounOf(series)}${count === 1 ? '' : 's'}`;
}

/** @param {Object} series */
export const isSeriesRead = ({ parts_count: count, finished_count: finished }) => count > 0 && finished === count;
