import Hint from "@CoreBundle/components/Hint";
import PageBody from "@CoreBundle/components/layout/PageBody";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import GameProfileAvatar from "@GamesBundle/components/game-profile/GameProfileAvatar";
import { chartRange, findTimeline, KINDS, titleOf } from "@GamesBundle/components/timeline/timeline";
import TimelineChart from "@GamesBundle/components/timeline/TimelineChart";
import TimelineList from "@GamesBundle/components/timeline/TimelineList";
import useTimeline from "@GamesBundle/components/timeline/useTimeline";
import { Alert, Empty, Flex, Grid, Segmented, Spin, Typography } from "antd";
import { useLocation, useNavigate } from "react-router";
import React from "react";

const ALL = "all";

/**
 * Events and banners of one game at a time: a chart with the days, or a list on a phone. The game is in the address
 * (#key, or #provider:id of a profile).
 */
export default function TimelinePage() {
    const isMobile = useIsMobile();
    const gap = usePageGap(16);
    const { hash } = useLocation();
    const navigate = useNavigate();
    const { timelines, error, now } = useTimeline();
    const [kind, setKind] = React.useState(ALL);
    const withNames = Grid.useBreakpoint().xxl;

    const timeline = findTimeline(timelines ?? [], hash);
    // The list has what is not over yet, the chart also what ended in its days, which change once a day
    const { start: from, end: to } = isMobile ? { start: now, end: Infinity } : chartRange(now);
    const entries = React.useMemo(
        () => (timeline?.entries ?? []).filter((entry) => (kind === ALL || entry.kind === kind) && Date.parse(entry.end_at) > from && Date.parse(entry.start_at) < to),
        [timeline, kind, from, to],
    );

    const View = isMobile ? TimelineList : TimelineChart;

    return <PageBody><Flex vertical gap={gap}>
        <Flex justify="space-between" align="center" gap="middle" wrap>
            <Typography.Title level={isMobile ? 4 : 3} style={{ margin: 0 }}>Timeline</Typography.Title>
            <Segmented
                value={kind}
                onChange={setKind}
                options={[{ value: ALL, label: "All" }, ...Object.entries(KINDS).map(([value, label]) => ({ value, label }))]}
            />
        </Flex>

        {error && <Alert type={timelines ? "warning" : "error"} showIcon title="The timeline could not be loaded." description={error}/>}

        {timelines === null
            ? !error && <Flex justify="center" style={{ padding: 60 }}><Spin size="large"/></Flex>
            : !timeline
                ? <Empty description="No active game profiles: add an account in the page of its provider"/>
                : <>
                    <GameSelector
                        timelines={timelines}
                        value={timeline.key}
                        withNames={withNames}
                        onChange={(key) => navigate(`#${encodeURIComponent(key)}`, { replace: true })}
                    />
                    {!withNames && <Typography.Title level={isMobile ? 5 : 4} style={{ margin: 0 }}>{titleOf(timeline, timelines)}</Typography.Title>}
                    {entries.length > 0 ? <View entries={entries} now={now}/> : <Empty description="Nothing to show"/>}
                </>}
    </Flex></PageBody>;
}

/**
 * The games of the user: with their names on a wide screen, else only their icons.
 */
function GameSelector({ timelines, value, withNames, onChange }) {
    return <div style={{ maxWidth: "100%", overflowX: "auto" }}>
        <Segmented
            value={value}
            onChange={onChange}
            options={timelines.map((timeline) => {
                const title = titleOf(timeline, timelines);
                const icon = <GameProfileAvatar profile={{ icon_url: timeline.icon_url, game_name: timeline.name }} size={24} active/>;

                return {
                    value: timeline.key,
                    label: withNames
                        ? <Flex align="center" gap={8} style={{ paddingBlock: 4 }}>{icon}{title}</Flex>
                        : <Hint title={title}><Flex align="center" role="img" aria-label={title} style={{ paddingBlock: 6 }}>{icon}</Flex></Hint>,
                };
            })}
        />
    </div>;
}
