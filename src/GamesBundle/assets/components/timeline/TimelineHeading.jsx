import GameProfileAvatar from "@GamesBundle/components/game-profile/GameProfileAvatar";
import { titleOf } from "@GamesBundle/components/timeline/timeline";
import { Flex, Typography } from "antd";
import React from "react";

/**
 * Icon and name of the game of a timeline.
 *
 * @param {import("./timeline").GameTimeline} timeline
 * @param {import("./timeline").GameTimeline[]} timelines
 */
export default function TimelineHeading({ timeline, timelines }) {
    return <Flex gap={8} align="center">
        <GameProfileAvatar profile={{ icon_url: timeline.icon_url, game_name: timeline.name }} size={24} active/>
        <Typography.Text strong>{titleOf(timeline, timelines)}</Typography.Text>
    </Flex>;
}
