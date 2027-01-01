import { endingSoon, formatTimeLeft, KINDS, titleOf } from "@GamesBundle/components/timeline/timeline";
import useTimeline from "@GamesBundle/components/timeline/useTimeline";
import { Button, Card, Flex, Typography } from "antd";
import { useNavigate } from "react-router";
import React from "react";

/** More names than these in one button are a number: the last day of a version ends many events together */
const MAX_NAMES = 2;

/**
 * The events and the banners in their last three days, over all the games: a button for each game and end, which opens
 * the timeline on the game. Nothing when there is none, or when the timeline cannot be read.
 */
export default function DashboardEndingSoon() {
    const navigate = useNavigate();
    const { timelines, now } = useTimeline();
    const groups = endingSoon(timelines ?? [], now);
    if (groups.length === 0) {
        return null;
    }

    return <Card size="small" title="Ending soon">
        <Flex vertical gap={8}>
            {Object.entries(KINDS).map(([kind, label]) => {
                const ofKind = groups.filter((group) => group.kind === kind);

                return ofKind.length > 0 && <Flex key={kind} wrap gap={8} align="center">
                    <Typography.Text strong>{label}</Typography.Text>
                    {ofKind.map(({ key, timeline, names, end }) => (
                        <Button
                            key={key}
                            size="small"
                            style={{ maxWidth: "100%", height: "auto", whiteSpace: "normal", textAlign: "start" }}
                            onClick={() => navigate(`/timeline#${encodeURIComponent(timeline.key)}`)}
                        >
                            {titleOf(timeline, timelines)}: {names.length > MAX_NAMES ? `${names.length} ${label.toLowerCase()}` : names.join(", ")} · {formatTimeLeft(end - now)}
                        </Button>
                    ))}
                </Flex>;
            })}
        </Flex>
    </Card>;
}
