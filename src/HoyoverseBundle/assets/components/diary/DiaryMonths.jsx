import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import TitleWithHelp from "@CoreBundle/components/admin/TitleWithHelp";
import { SyncOutlined } from "@ant-design/icons";
import { Button, Card, Flex, Tag, Tooltip, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const { Text } = Typography;

/** Status of a sync (DiaryMonthStatus in the backend) => its tag */
const STATUSES = {
    running: { color: "processing", label: "Syncing", icon: <SyncOutlined spin/> },
    failed: { color: "error", label: "Failed" },
    complete: { color: "success", label: "Complete" },
    in_progress: { color: "default", label: "Partial" },
    mismatch: { color: "warning", label: "Does not add up" },
};

/** "December 2026" */
export const formatPeriod = (period) => DateTime.fromISO(`${period}-01`).setLocale("en").toFormat("LLLL yyyy");

/** How sure it is that a complete month has every entry */
function describeComplete(month) {
    return month.official_total !== null
        ? `Every page arrived, and the entries add up to the total of HoYoLAB: ${month.official_total.toLocaleString()}.`
        : "Stored before its state was recorded.";
}

function CurrencyState({ label, month }) {
    const status = STATUSES[month?.status] ?? { color: "default", label: "Not synced" };
    const detail = month?.status === "running"
        ? <>page {month.page}</>
        : month?.updated_at && <RelativeTime iso={month.updated_at}/>;

    return <div>
        <Flex justify="space-between" align="center" gap={8} wrap>
            <Text>{label}</Text>
            <Flex align="center" gap={8}>
                {detail && <Text type="secondary" style={{ fontSize: 12 }}>{detail}</Text>}
                <Tooltip title={month?.status === "complete" ? describeComplete(month) : null}>
                    <Tag color={status.color} icon={status.icon} style={{ margin: 0 }}>{status.label}</Tag>
                </Tooltip>
            </Flex>
        </Flex>
        {month?.status === "failed" && <Text type="danger" style={{ fontSize: 12, wordBreak: "break-word" }}>
            {month.error || "No answer for an hour: the sync stopped."}
        </Text>}
        {month?.status === "mismatch" && <Text type="warning" style={{ fontSize: 12 }}>{month.error}</Text>}
        {(month?.status === "failed" || month?.status === "mismatch") && month.complete && <div>
            <Text type="secondary" style={{ fontSize: 12 }}>The month stored before is still shown, and it is complete.</Text>
        </div>}
    </div>;
}

/**
 * The months that HoYoLAB still has, with the state of their last sync and the button that syncs them.
 *
 * @param {{
 *     meta: Object,
 *     startingPeriod: string|null,
 *     onSync: (period: string) => void,
 * }} props `meta`: answer of `diary/meta`. `startingPeriod`: the month whose sync was just asked for
 */
export default function DiaryMonths({ meta, startingPeriod, onSync }) {
    const isMobile = useIsMobile();
    const automatic = meta.profile.sync_diary
        ? "The months that are over are also synced every night, until they are complete."
        : "Sync Diary Logs is off in the profile settings: the months are synced only from here.";

    return <Card
        styles={isMobile ? {} : { header: { height: "auto", padding: "12px 16px" }, body: { padding: 16 } }}
        title={<TitleWithHelp title="Months on HoYoLAB" help={`HoYoLAB keeps the diary for 3 months. ${automatic}`}/>}
    >
        <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(100%, 300px), 1fr))", gap: isMobile ? 12 : "16px 32px" }}>
            {meta.available_periods.map(({ period, over }) => {
                const months = meta.currencies.map((currency) => ({
                    currency,
                    month: meta.months.find((month) => month.period === period && month.currency === currency.value),
                }));
                const running = months.every(({ month }) => month?.status === "running");

                return <Flex key={period} vertical gap={8}>
                    <Flex justify="space-between" align="center" gap={8}>
                        <div>
                            <Text strong>{formatPeriod(period)}</Text>
                            {!over && <Text type="secondary" style={{ fontSize: 12 }}> still in progress</Text>}
                        </div>
                        <Tooltip title={over ? null : "The entries until now. The month is synced again when it is over."}>
                            <Button
                                size="small"
                                icon={<SyncOutlined/>}
                                loading={running || startingPeriod === period}
                                onClick={() => onSync(period)}
                            >
                                Sync
                            </Button>
                        </Tooltip>
                    </Flex>
                    {months.map(({ currency, month }) => <CurrencyState key={currency.value} label={currency.label} month={month}/>)}
                </Flex>;
            })}
        </div>
    </Card>;
}
