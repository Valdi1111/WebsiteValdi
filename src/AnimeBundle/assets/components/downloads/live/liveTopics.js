/**
 * Mercure topics of the live downloads. They are identifiers for the hub only, so like the Books topics they keep
 * the production host on dev too. The server side is src/AnimeBundle/src/Service/Live/AnimeTopics.php (published by
 * DownloadEventPublisher, granted in the site's Mercure cookie by AnimeTopicProvider): keep both in step.
 */

/**
 * Changes and progress of the downloads, for every reader of the downloads (ROLE_USER_ANIME):
 * `{type: "changed", ids}` and `{type: "progress", id, ...}`
 */
export const DOWNLOADS_TOPIC = "https://anime.valdi.ovh/downloads";

/**
 * Downloads that gave up, for the anime admins only (ROLE_ADMIN_ANIME): `{type: "failed", id, ...}`. The pages
 * subscribe to it only for admins; the cookie of the other users does not grant it anyway.
 */
export const DOWNLOAD_FAILURES_TOPIC = "https://anime.valdi.ovh/downloads/failures";
