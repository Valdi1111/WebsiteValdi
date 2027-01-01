import FeaturedItems from "@GamesBundle/components/timeline/FeaturedItems";
import { Divider, Flex, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

/**
 * What a click on an entry opens: its image or the items of the banner, its dates and what it is about.
 *
 * @param {import("./timeline").TimelineEntry} entry
 * @param {string} text the time left
 */
export default function EntryDetail({ entry, text }) {
    const format = (iso) => DateTime.fromISO(iso).setLocale("en").toFormat("ccc d LLL, HH:mm");

    return <Flex vertical gap={4} style={{ maxWidth: 320 }}>
        {entry.image_url && <img src={entry.image_url} alt="" referrerPolicy="no-referrer" style={{ maxWidth: "100%", maxHeight: 160, objectFit: "contain" }}/>}
        <FeaturedItems entry={entry} size={48} preview/>
        <Typography.Text strong>{entry.name}</Typography.Text>
        {entry.label && <Typography.Text>{entry.label}</Typography.Text>}
        <Typography.Text type="secondary">{format(entry.start_at)} – {format(entry.end_at)}</Typography.Text>
        <Typography.Text>{text}</Typography.Text>
        {entry.description && <>
            <Divider style={{ margin: "4px 0" }}/>
            <Typography.Text style={{ fontSize: 13 }}>{entry.description}</Typography.Text>
        </>}
    </Flex>;
}
