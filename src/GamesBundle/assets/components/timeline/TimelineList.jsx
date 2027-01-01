import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { KINDS, stateOf } from "@GamesBundle/components/timeline/timeline";
import TimelineHeading from "@GamesBundle/components/timeline/TimelineHeading";
import { Card, Flex, Tag, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const COLORS = { soon: "orange", running: "blue" };

/**
 * The timelines on a phone: the running and the next entries of each game, the nearest end first.
 *
 * @param {import("./timeline").GameTimeline[]} timelines
 * @param {number} now
 */
export default function TimelineList({ timelines, now }) {
    const gap = usePageGap(16);

    return <Flex vertical gap={gap}>
        {timelines.map((timeline) => {
            const entries = timeline.entries.map((entry) => ({ entry, ...stateOf(entry, now) }));

            return <Card key={timeline.key} id={timeline.key} size="small" title={<TimelineHeading timeline={timeline} timelines={timelines}/>}>
                <Flex vertical gap={12}>
                    {Object.entries(KINDS).map(([kind, label]) => {
                        const ofKind = entries.filter(({ entry }) => entry.kind === kind);

                        return ofKind.length > 0 && <Flex key={kind} vertical gap={8}>
                            <Typography.Text type="secondary" style={{ fontSize: 12 }}>{label}</Typography.Text>
                            {ofKind.map(({ entry, state, text }) => <Flex key={entry.id} justify="space-between" align="start" gap={8}>
                                <div style={{ minWidth: 0 }}>
                                    <Typography.Text>{entry.name}</Typography.Text>
                                    <Typography.Text type="secondary" style={{ display: "block", fontSize: 12 }}>
                                        {formatDay(entry.start_at)} – {formatDay(entry.end_at)}{entry.label && ` · ${entry.label}`}
                                    </Typography.Text>
                                </div>
                                <Tag color={COLORS[state]} style={{ marginInlineEnd: 0 }}>{text}</Tag>
                            </Flex>)}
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
