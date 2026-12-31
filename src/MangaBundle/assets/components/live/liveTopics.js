/**
 * Mercure topic of the manga site. It is an identifier for the hub only, so it keeps the production host on dev too.
 * The server side is src/MangaBundle/src/Service/Live/MangaTopics.php: keep both in step.
 */

/** For every reader: `{type: "covers", series: number[]}`, the series with covers that were not there before */
export const CHANGES_TOPIC = "https://manga.valdi.ovh/changes";
