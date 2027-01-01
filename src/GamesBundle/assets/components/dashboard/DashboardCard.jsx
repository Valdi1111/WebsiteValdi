import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import { attentionLevel, isUrgent } from "@GamesBundle/components/dashboard/dashboardAttention";
import GameProfileAvatar from "@GamesBundle/components/game-profile/GameProfileAvatar";
import settingsCardProps from "@GamesBundle/components/game-profile/settingsCardProps";
import useGameProfileActions from "@GamesBundle/components/game-profile/useGameProfileActions";
import { ReloadOutlined } from "@ant-design/icons";
import { Alert, Button, Card, Flex, Skeleton, Tag, theme, Tooltip, Typography } from "antd";
import { DateTime } from "luxon";
import { Link } from "react-router";
import React from "react";

const { Text } = Typography;

/** "Sat 18:42": always with the day, because the page can stay open past midnight */
function formatClock(iso) {
    return DateTime.fromISO(iso).setLocale("en").toFormat("ccc HH:mm");
}

function Row({ label, urgent = false, children }) {
    const { token } = theme.useToken();

    return <Flex
        justify="space-between"
        gap={12}
        style={{
            padding: "4px 8px",
            borderRadius: token.borderRadius,
            background: urgent ? token.colorWarningBg : undefined,
            fontWeight: urgent ? 600 : undefined,
        }}
    >
        <span style={{ whiteSpace: "nowrap" }}>{label}</span>
        <span style={{ textAlign: "end" }}>{children}</span>
    </Flex>;
}

function SectionRow({ section }) {
    return <Row label={`${section.icon} ${section.label}`} urgent={isUrgent(section)}>
        {section.available
            ? <>
                {section.attention ? "🔔 " : ""}
                {section.items.length > 1
                    ? section.items.map((item, index) => <React.Fragment key={item}>{index > 0 && <br/>}{item}</React.Fragment>)
                    : section.value}
                {section.until && <>
                    {" "}<Text type="secondary" style={{ whiteSpace: "nowrap" }}>({formatClock(section.until)})</Text>
                </>}
            </>
            : <Text type="warning">⚠️ {section.value}</Text>}
    </Row>;
}

/**
 * One game profile on the dashboard: the sections of its live status, its account problems and the links to its pages. A
 * click on the card opens the settings.
 * The sections, their texts and what asks for attention come from the server, so the card has nothing about a game.
 *
 * @param {import("./useDashboard").DashboardEntry} entry
 * @param {import("./useDashboard").DashboardStatus} [status]
 * @param {() => void} onRefresh reads the live data again, skipping the caches
 * @param {() => void} onOpenStatus
 * @param {() => void} onOpenSettings
 */
export default function DashboardCard({ entry: { account, profile }, status, onRefresh, onOpenStatus, onOpenSettings }) {
    const { token } = theme.useToken();
    const { basePath } = useGameProvider();
    const actions = useGameProfileActions({ profile, account, onOpenStatus });
    const { loading = true, error = null, data = null } = status ?? {};
    const hasLiveData = profile.status_sections.length > 0;
    const level = attentionLevel(status);
    const accent = { error: token.colorError, warning: token.colorWarning }[level] ?? token.colorBorderSecondary;
    const accountProblem = data?.account.problem ?? data?.account.warning;

    return <Card
        size="small"
        {...settingsCardProps(profile, onOpenSettings)}
        actions={actions}
        style={{ height: "100%", display: "flex", flexDirection: "column", borderColor: accent, borderTopWidth: 4 }}
        styles={{ body: { flex: 1 } }}
    >
        <Flex gap={12} align="center" style={{ marginBottom: 12 }}>
            <GameProfileAvatar profile={profile} size={48}/>
            <div style={{ flex: 1, minWidth: 0 }}>
                <Flex gap={8} align="center">
                    <Text strong ellipsis>{profile.nickname || `UID ${profile.game_uid}`}</Text>
                    {profile.level ? <Tag color="blue">Lv.{profile.level}</Tag> : null}
                </Flex>
                <Text ellipsis style={{ display: "block" }}>{profile.game_name}</Text>
                <Text type="secondary" ellipsis style={{ display: "block", fontSize: 12 }}>
                    {profile.region_name || profile.region || profile.server_id}
                </Text>
            </div>
            {hasLiveData && <Tooltip title="Refresh">
                <Button type="text" aria-label="Refresh" icon={<ReloadOutlined/>} loading={loading} onClick={onRefresh}/>
            </Tooltip>}
        </Flex>

        <Flex vertical gap={4}>
            {accountProblem && <Alert
                type={data.account.problem ? "error" : "warning"}
                showIcon
                title={accountProblem}
                action={<Link to={basePath}>Accounts</Link>}
            />}
            {data?.error && <Alert type="error" showIcon title={data.error}/>}
            {error && <Alert type={data ? "warning" : "error"} showIcon title={error}/>}

            {data
                ? data.sections.map((section) => <SectionRow key={section.key} section={section}/>)
                : loading && hasLiveData && <Skeleton
                    active
                    title={false}
                    paragraph={{ rows: profile.status_sections.length, width: "100%" }}
                    style={{ padding: "4px 8px" }}
                />}
            {/* With live data, the sections already tell that the login works */}
            {data && !hasLiveData && !accountProblem && !data.error && <Row label="🔑 Account">OK</Row>}
            {"last_pulls_import_at" in profile && profile.supports_pulls && <Row label="📥 Last pulls import">
                {profile.last_pulls_import_at ? <RelativeTime iso={profile.last_pulls_import_at}/> : "Unknown"}
            </Row>}
            {data?.fetched_at && <Text type="secondary" style={{ padding: "4px 8px", fontSize: 12 }}>
                Data from {formatClock(data.fetched_at)}
            </Text>}
        </Flex>
    </Card>;
}
