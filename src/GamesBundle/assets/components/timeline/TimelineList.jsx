import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { KINDS, stateOf } from "@GamesBundle/components/timeline/timeline";
import { Card, Flex, Tag, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const COLORS = { soon: "orange", running: "blue" };

/**
 * The entries of a game on a phone: a card for the events and one for the banners, the nearest end first.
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

                        return <Flex key={entry.id} justify="space-between" align="start" gap={8}>
                            <div style={{ minWidth: 0 }}>
                                <Typography.Text>{entry.name}</Typography.Text>
                                <Typography.Text type="secondary" style={{ display: "block", fontSize: 12 }}>
                                    {formatDay(entry.start_at)} – {formatDay(entry.end_at)}{entry.label && ` · ${entry.label}`}
                                </Typography.Text>
                            </div>
                            <Tag color={COLORS[state]} style={{ marginInlineEnd: 0 }}>{text}</Tag>
                        </Flex>;
                    })}
                </Flex>
            </Card>;
        })}
    </Flex>;
}

function formatDay(iso) {
    return DateTime.fromISO(iso).setLocale("en").toFormat("d LLL HH:mm");
}
