import PageBody from "@CoreBundle/components/layout/PageBody";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { chartRange, KINDS } from "@GamesBundle/components/timeline/timeline";
import TimelineChart from "@GamesBundle/components/timeline/TimelineChart";
import TimelineList from "@GamesBundle/components/timeline/TimelineList";
import useTimeline from "@GamesBundle/components/timeline/useTimeline";
import { Alert, Empty, Flex, Segmented, Spin, Typography } from "antd";
import { useLocation } from "react-router";
import React from "react";

const ALL = "all";

/**
 * Events and banners of every game of the user: a chart with the days, or a list on a phone. The address can end with
 * the key of a game (#key), which is then scrolled into view.
 */
export default function TimelinePage() {
    const isMobile = useIsMobile();
    const gap = usePageGap(16);
    const { hash } = useLocation();
    const { timelines, error, now } = useTimeline();
    const [kind, setKind] = React.useState(ALL);

    // The list has what is not over yet, the chart also what ended in its days, which change once a day
    const { start: from, end: to } = isMobile ? { start: now, end: Infinity } : chartRange(now);
    const shown = React.useMemo(() => timelines?.map((timeline) => ({
        ...timeline,
        entries: timeline.entries.filter((entry) => (kind === ALL || entry.kind === kind) && Date.parse(entry.end_at) > from && Date.parse(entry.start_at) < to),
    })).filter(({ entries }) => entries.length > 0), [timelines, kind, from, to]);

    const loaded = timelines !== null;
    React.useEffect(() => {
        if (loaded && hash) {
            document.getElementById(decodeURIComponent(hash.slice(1)))?.scrollIntoView({ block: "start" });
        }
    }, [loaded, hash]);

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

        {error && <Alert type={loaded ? "warning" : "error"} showIcon title="The timeline could not be loaded." description={error}/>}

        {!loaded
            ? !error && <Flex justify="center" style={{ padding: 60 }}><Spin size="large"/></Flex>
            : shown.length === 0
                ? <Empty description={timelines.length === 0 ? "No active game profiles: add an account in the page of its provider" : "Nothing to show"}/>
                : <View timelines={shown} now={now}/>}
    </Flex></PageBody>;
}
