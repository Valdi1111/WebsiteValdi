import { formatBytes, formatCount } from "../../../CoreBundle/assets/format-utils.js";

/**
 * What a deletion takes away, for its confirmation
 *
 * @param {{series: number, parts: number, missing: number, size: number, users: number}} removal
 * @param {boolean} onDisk false when everything that is deleted is already gone from the disk
 * @returns {string[]} sentences
 */
export function describeRemoval({ series, parts, missing, size, users }, onDisk) {
    const what = [series > 0 && `${series.toLocaleString()} series`, (parts > 0 || series === 0) && formatCount(parts, 'part')].filter(Boolean);
    const sentences = [`${what.join(' with ')}${onDisk ? `, ${formatBytes(size)} on the disk` : ''}.`];
    if (!onDisk) {
        sentences.push('Nothing of it is on the disk any more.');
    } else if (missing > 0) {
        sentences.push(`${formatCount(missing, 'part')} ${missing === 1 ? 'is' : 'are'} not on the disk any more.`);
    }
    if (users > 0) {
        sentences.push(`${formatCount(users, 'user')} ${users === 1 ? 'has' : 'have'} a progress there, which is lost for good.`);
    }
    return sentences;
}

/**
 * What goes from the disk when the files are deleted too
 *
 * @param {{series: number, other_files: number}} removal `other_files`: what is in the folders of the series and the site
 *        does not list
 * @returns {string}
 */
export function describeFiles({ series, other_files: others = 0 }) {
    if (series === 0) {
        return 'The files are deleted for good: this cannot be undone.';
    }
    const [folders, inside] = series === 1 ? ['The whole folder goes', 'it'] : ['The whole folders go', 'them'];
    return `${folders}${others > 0 ? `, with ${formatCount(others, 'other file')} in ${inside}` : ''}: this cannot be undone.`;
}
