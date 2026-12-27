import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    ExclamationCircleOutlined,
    SyncOutlined
} from "@ant-design/icons";
import React from "react";

/**
 * Catalogs of the cached manga list (tags & filters), shared by the list and its details. The nsfw catalog and the media
 * type tag color are the anime ones (listAnimeCatalogs).
 */

/**
 * Unified catalog for manga reading progress statuses (tags & filters)
 */
export const MANGA_STATUS_CATALOG = {
    reading: { text: "Reading", color: "processing", icon: <SyncOutlined spin /> },
    completed: { text: "Completed", color: "success", icon: <CheckCircleOutlined /> },
    on_hold: { text: "On Hold", color: "warning", icon: <ExclamationCircleOutlined /> },
    dropped: { text: "Dropped", color: "error", icon: <CloseCircleOutlined /> },
    plan_to_read: { text: "Plan To Read", color: "default", icon: <ClockCircleOutlined /> },
};

/**
 * Values of the filter on what the user owns
 */
export const OWNED_FILTER_CATALOG = {
    owned: { text: "Owned", color: "success" },
    not_owned: { text: "Not owned" },
};

/**
 * Whether the books hold an entry of this type, not the manga library
 *
 * @param {string} mediaType
 */
export const isNovel = mediaType => mediaType === "light_novel" || mediaType === "novel";

/**
 * Catalog for manga media types
 */
export const MANGA_MEDIA_TYPE_CATALOG = {
    manga: { text: "Manga" },
    one_shot: { text: "One-shot" },
    doujinshi: { text: "Doujinshi" },
    light_novel: { text: "Light Novel" },
    novel: { text: "Novel" },
    manhwa: { text: "Manhwa" },
    manhua: { text: "Manhua" },
    oel: { text: "OEL" },
    unknown: { text: "Unknown" },
};
