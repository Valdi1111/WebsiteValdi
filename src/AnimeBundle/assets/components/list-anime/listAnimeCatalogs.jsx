import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    ExclamationCircleOutlined,
    SyncOutlined
} from "@ant-design/icons";
import React from "react";

/**
 * Catalogs of the cached anime list (tags & filters), shared by the List Anime table and the anime details
 */

/**
 * Unified catalog for anime consumption progress statuses (tags & filters)
 */
export const ANIME_STATUS_CATALOG = {
    watching: { text: "Watching", color: "processing", icon: <SyncOutlined spin /> },
    completed: { text: "Completed", color: "success", icon: <CheckCircleOutlined /> },
    on_hold: { text: "On Hold", color: "warning", icon: <ExclamationCircleOutlined /> },
    dropped: { text: "Dropped", color: "error", icon: <CloseCircleOutlined /> },
    plan_to_watch: { text: "Plan To Watch", color: "default", icon: <ClockCircleOutlined /> },
};

/**
 * Catalog for whether the episodes of an anime are out
 */
export const AIRING_STATUS_CATALOG = {
    finished_airing: { text: "Finished", color: "success" },
    currently_airing: { text: "Ongoing", color: "processing" },
    not_yet_aired: { text: "Not yet aired", color: "default" },
    on_hiatus: { text: "On hiatus", color: "warning" },
    cancelled: { text: "Cancelled", color: "error" },
};

/**
 * Catalog for nsfw (anime and manga lists alike)
 */
export const NSFW_CATALOG = {
    white: { text: "White (SFW)", color: "green" },
    gray: { text: "Gray (Questionable)", color: "orange" },
    black: { text: "Black (NSFW)", color: "red" },
};

/**
 * Catalog for anime media types; their tags are cyan (the table column "tagColor")
 */
export const ANIME_MEDIA_TYPE_CATALOG = {
    tv: { text: "TV" },
    ova: { text: "OVA" },
    movie: { text: "Movie" },
    special: { text: "Special" },
    ona: { text: "ONA" },
    music: { text: "Music" },
    cm: { text: "CM" },
    pv: { text: "PV" },
    tv_special: { text: "TV Special" },
    unknown: { text: "Unknown" },
};

/**
 * Color of the media type tags, which have no color of their own in the catalogs
 */
export const MEDIA_TYPE_TAG_COLOR = "cyan";

/**
 * How far the user is, e.g. "12 / 24" (anime and manga lists alike)
 *
 * @param {number} done
 * @param {number} total 0 when the tracker does not know it
 */
export function progressText(done, total) {
    return `${done} / ${total || "?"}`;
}
