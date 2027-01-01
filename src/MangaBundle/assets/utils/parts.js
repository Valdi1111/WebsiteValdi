/** What can be done with the parts (volumes and chapters) of a series, and what is said of them */

/** @param {{state: string}} item a Series or a Part whose folder or file is gone from the disk */
export const isMissing = ({ state }) => state === 'missing';

/** @param {Object} part Part */
export const isReadable = part => !isMissing(part) && !part.error;

/**
 * "volume" or "chapter" when all of them are, else "part"
 *
 * @param {Object[]} parts Part[]
 * @returns {string}
 */
export function nounOf(parts) {
    const [first] = parts;
    return first && parts.every(part => part.kind === first.kind) ? first.kind : 'part';
}

/**
 * The parts with their `full_name`, which says which one it is where no cover and no folder is shown: its label, and its
 * file too when another part of the series has the same label.
 *
 * @param {Object[]} parts Part[], the ones of a series
 * @returns {Object[]}
 */
export function withFullNames(parts) {
    const byLabel = Map.groupBy(parts, ({ label }) => label);
    return parts.map(part => {
        const { label, path, name } = part;
        return { ...part, full_name: byLabel.get(label).length > 1 ? `${label} (${path || name})` : label };
    });
}

/** The most pages of the notice of a delay */
const NOTICE_PAGES = 5;

/**
 * Whether a part can be the notice of a delay, which has a number between two chapters and few pages. Some are true
 * extras: only the user can tell, and one that was left out of the count was already looked at.
 *
 * @param {Object} part Part
 * @returns {boolean}
 */
export function isNotice(part) {
    const { number, page_count: pages } = part;
    return isReadable(part) && part.counted && number !== null && !Number.isInteger(number) && pages > 0 && pages <= NOTICE_PAGES;
}

/** What is in brackets at the end of a name: the group that translated it, "[END]". With a digit it can be a season ("[Season 2]") */
const BRACKETS = /(?:\s*\[[^[\]\d]*])+$/;

/**
 * The chapters that are there twice: the files of the same folder with the same name, but for their format and the group
 * ("Chapter 12.cbz", "Chapter 12 [Group].cbz" and the folder "Chapter 12"). One that was left out of the count was
 * already looked at.
 *
 * @param {Object[]} parts Part[], the ones of a series
 * @returns {Object[][]} the files of each one
 */
export function doublesOf(parts) {
    const files = parts.filter(part => !isMissing(part) && part.counted);
    const byName = Map.groupBy(files, ({ folder, name }) => `${folder}/${name.replace(BRACKETS, '') || name}`.toLowerCase());
    return [...byName.values()].filter(({ length }) => length > 1);
}

/**
 * The parts that can take the place of one that is gone, the likely ones first: the same number and kind, then the same
 * number, then the others in their order.
 *
 * @param {Object} missing Part
 * @param {Object[]} parts Part[], the ones of its series
 * @returns {Object[]}
 */
export function relinkTargets(missing, parts) {
    const rank = ({ number, kind }) => {
        if (missing.number === null || number !== missing.number) {
            return 2;
        }
        return kind === missing.kind ? 0 : 1;
    };
    return parts.filter(part => part.id !== missing.id && !isMissing(part)).sort((a, b) => rank(a) - rank(b));
}

/**
 * How much of a series is in the library. Null when it cannot be told: the total is not known or is behind the library,
 * or the series has both volumes and chapters, and the volumes hold chapters too.
 *
 * @param {Object} series Series
 * @returns {?{have: number, total: number, noun: string}}
 */
export function ownedOf(series) {
    const { volumes_count: volumes, chapters_count: chapters, total_volumes: totalVolumes, total_chapters: totalChapters } = series;
    if (volumes > 0 && chapters > 0) {
        return null;
    }
    const [have, total, noun] = volumes > 0 ? [volumes, totalVolumes, 'volumes'] : [chapters, totalChapters, 'chapters'];
    return have > 0 && total >= have ? { have, total, noun } : null;
}

/**
 * What the user has read of a part, or why it cannot be read
 *
 * @param {Object} part Part
 * @returns {{text: string, problem: boolean}} no text for a part never opened
 */
export function readingState(part) {
    const { error, progress, page_count: pages } = part;
    if (isMissing(part)) {
        return { text: 'Not on the disk', problem: true };
    }
    if (error) {
        return { text: 'Cannot be read', problem: true };
    }
    if (!progress) {
        return { text: '', problem: false };
    }
    return { text: progress.finished ? 'Read' : `Page ${progress.page} / ${pages}`, problem: false };
}
