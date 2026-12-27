import { DateTime } from "luxon";

/**
 * The date of a volume, as far as RanobeDB knows it: "12 Jan 2027", "Jan 2027", "2027"
 *
 * @param {string} date "2027-01-12", "2027-01", "2027", or "" without any date
 * @returns {string}
 */
export default function formatReleaseDate(date) {
    if (date === "") {
        return "No date yet";
    }
    const format = ["yyyy", "LLL yyyy", "d LLL yyyy"][date.split("-").length - 1];
    return DateTime.fromISO(date).setLocale("en-US").toFormat(format);
}
