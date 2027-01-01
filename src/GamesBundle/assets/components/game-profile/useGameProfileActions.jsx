import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import {
    CalendarOutlined,
    LinkOutlined,
    AreaChartOutlined,
    HistoryOutlined,
    DashboardOutlined,
} from "@ant-design/icons";
import { Tooltip } from "antd";
import { useNavigate } from "react-router";
import React from "react";

/**
 * Icons of the `actions` of a card about a game profile: its status and its pages. The card itself opens the settings
 * (settingsCardProps). Driven by the fields the backend exposes for the profile, so the same list serves every provider.
 * Providers can add their own page links through `profileActions` in their descriptor.
 *
 * @returns {React.ReactElement[]}
 */
export default function useGameProfileActions({ profile, account, onOpenStatus }) {
    const navigate = useNavigate();
    const { key: providerKey, basePath, profileActions = [] } = useGameProvider();

    const profilePath = `${basePath}/accounts/${account.id}/profiles/${profile.id}`;
    // The diary feature is supported only if the profile defines sync_diary
    const supportsDiary = "sync_diary" in profile;
    // Empty for games/providers without live data: the status view would have nothing to show
    const supportsStatus = profile.status_sections?.length > 0 && Boolean(onOpenStatus);
    // Provider-only pages of the profile (e.g. the code redemption), under the profile path
    const providerActions = profileActions
        .filter((action) => !action.isAvailable || action.isAvailable(profile))
        .map((action) => (
            <Tooltip title={action.title} key={`provider-${action.key}`}>
                {React.cloneElement(action.icon, { onClick: () => navigate(`${profilePath}/${action.path}`) })}
            </Tooltip>
        ));

    return [
        supportsStatus ? (
            <Tooltip title="View Status" key="status">
                <DashboardOutlined onClick={() => onOpenStatus(profile.id)} />
            </Tooltip>
        ) : null,
        supportsDiary ? (
            <Tooltip title="View Resource Diary" key="diary">
                <AreaChartOutlined onClick={() => navigate(`${profilePath}/diary`)} />
            </Tooltip>
        ) : null,
        profile.supports_pulls ? (
            <Tooltip title="View Pulls History" key="pulls">
                <HistoryOutlined onClick={() => navigate(`${profilePath}/pulls`)} />
            </Tooltip>
        ) : null,
        ...providerActions,
        // The timeline has the games of the active profiles
        profile.active ? (
            <Tooltip title="View Timeline" key="timeline">
                <CalendarOutlined onClick={() => navigate(`/timeline#${providerKey}:${profile.id}`)} />
            </Tooltip>
        ) : null,
        profile.hoyolab_url ? (
            <Tooltip title="Open on HoYoLAB" key="link">
                <a href={profile.hoyolab_url} target="_blank" rel="noreferrer">
                    <LinkOutlined />
                </a>
            </Tooltip>
        ) : null,
    ].filter(Boolean);
}
