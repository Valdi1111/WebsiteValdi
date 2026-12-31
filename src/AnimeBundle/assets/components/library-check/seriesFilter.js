/**
 * Which series of the library check are listed (see LibraryCheckPage). Video files without a record are normal in a
 * library that is older than the site, so a series with nothing else to say is listed only when the filter asks for it.
 */

// Values of the filter that are not a class
export const NOTES_FILTER = "__notes";
export const UNOWNED_FILES_FILTER = "__unowned_files";

const isUnownedFiles = note => note.type === "unowned_files";

export const hasUnownedFiles = series => (series.notes ?? []).some(isUnownedFiles);

/**
 * Whether the series has a note other than its video files without a record
 */
export const hasOtherNotes = series => (series.notes ?? []).some(note => !isUnownedFiles(note));

/**
 * Whether the series has something to look at: a record with an issue, or a note other than its files without a record
 */
export const needsAttention = series => (series.classes ?? []).length > 0 || hasOtherNotes(series);

/**
 * Whether a series passes the filters: any of the selected values (without any, the series that need attention), and
 * the search text in its title, season folder or anime page
 *
 * @param {LibraryCheckSeries} series
 * @param {string[]} filter classes, NOTES_FILTER and UNOWNED_FILES_FILTER
 * @param {string} search lower case, "" for none
 */
export function seriesMatches(series, filter, search) {
    const matches = filter.length === 0 ? needsAttention(series) : filter.some(value => {
        switch (value) {
            case NOTES_FILTER:
                return hasOtherNotes(series);
            case UNOWNED_FILES_FILTER:
                return hasUnownedFiles(series);
            default:
                return (series.classes ?? []).includes(value);
        }
    });
    if (!matches) {
        return false;
    }
    return search === "" || [series.title, series.season_folder?.folder, series.anime_page]
        .filter(Boolean)
        .join(" ")
        .toLowerCase()
        .includes(search);
}
