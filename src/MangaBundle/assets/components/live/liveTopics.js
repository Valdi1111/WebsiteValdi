/**
 * Mercure topics of the manga site. They are identifiers for the hub only, so they keep the production host on dev too.
 * The server side is src/MangaBundle/src/Service/Live/MangaTopics.php: keep both in step.
 */

/** For every reader: `{type: "covers", series: number[]}`, the series with covers that were not there before */
export const CHANGES_TOPIC = "https://manga.valdi.ovh/changes";

/** For the admins: `{type: "operation", key, operation}`, how far an operation of the worker is (OperationProgress) */
export const OPERATIONS_TOPIC = "https://manga.valdi.ovh/operations";
