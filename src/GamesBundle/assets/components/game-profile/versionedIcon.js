/**
 * The address of an icon with the day in it: the sites of the games change the picture and keep the address, and a browser
 * can keep the old one for long.
 *
 * @param {string} url
 * @param {Date} [now]
 * @returns {string}
 */
export default function versionedIcon(url, now = new Date()) {
    return `${url}${url.includes("?") ? "&" : "?"}v=${now.toISOString().slice(0, 10)}`;
}
