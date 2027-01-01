import usePageGap from "@CoreBundle/components/layout/usePageGap";
import EntryDetail from "@GamesBundle/components/timeline/EntryDetail";
import FeaturedItems from "@GamesBundle/components/timeline/FeaturedItems";
import { KINDS, stateOf } from "@GamesBundle/components/timeline/timeline";
import { Card, Flex, Popover, Tag, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const COLORS = { soon: "orange", running: "blue" };

/** A button that looks like a row of text */
const ROW_STYLE = {
    display: "flex",
    alignItems: "start",
    gap: 8,
    width: "100%",
    padding: 0,
    border: "none",
    background: "none",
    font: "inherit",
    textAlign: "start",
    cursor: "pointer",
};

/**
 * The entries of a game on a phone: a card for the events and one for the banners, the nearest end first. A tap opens the
 * detail, as on the chart.
 *
 * @param {import("./timeline").TimelineEntry[]} entries
 * @param {number} now
 */
export default function TimelineList({ entries, now }) {
    const gap = usePageGap(16);

    return <Flex vertical gap={gap}>
        {Object.entries(KINDS).map(([kind, label]) => {
            const ofKind = entries.filter((entry) => entry.kind === kind);

            return ofKind.length > 0 && <Card key={kind} size="small" title={label}>
                <Flex vertical gap={8}>
                    {ofKind.map((entry) => {
                        const { state, text } = stateOf(entry, now);

                        return <Popover key={entry.id} trigger="click" content={<EntryDetail entry={entry} text={text}/>}>
                            <button type="button" style={ROW_STYLE}>
                                <FeaturedItems entry={entry} size={28}/>
                                <span style={{ flex: 1, minWidth: 0 }}>
                                    <Typography.Text>{entry.name}</Typography.Text>
                                    <Typography.Text type="secondary" style={{ display: "block", fontSize: 12 }}>
                                        {formatDay(entry.start_at)} – {formatDay(entry.end_at)}{entry.label && ` · ${entry.label}`}
                                    </Typography.Text>
                                </span>
                                <Tag color={COLORS[state]} style={{ marginInlineEnd: 0 }}>{text}</Tag>
                            </button>
                        </Popover>;
                    })}
                </Flex>
            </Card>;
        })}
    </Flex>;
}

function formatDay(iso) {
    return DateTime.fromISO(iso).setLocale("en").toFormat("d LLL HH:mm");
}
