import GameProfileAvatar from "@GamesBundle/components/game-profile/GameProfileAvatar";
import settingsCardProps from "@GamesBundle/components/game-profile/settingsCardProps";
import useGameProfileActions from "@GamesBundle/components/game-profile/useGameProfileActions";
import LastPullsImport from "@GamesBundle/components/pulls/LastPullsImport";
import { WarningOutlined } from "@ant-design/icons";
import { Card, Tag, Tooltip, Typography, Space } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Game profile summary card. Tags and actions are driven by the fields the backend exposes
 * for the profile (`"field" in profile`), so the same card serves every provider. A click opens the settings.
 */
export default function GameProfileCard({ profile, account, onOpenSettings, onOpenStatus }) {
    const actions = useGameProfileActions({ profile, account, onOpenStatus });
    const isEnabled = (field) => field in profile && Boolean(profile[field]);

    return (
        <Card
            size="small"
            {...settingsCardProps(profile, () => onOpenSettings(profile.id))}
            style={{ opacity: profile.active ? 1 : 0.65 }}
            actions={actions}
        >
            <Card.Meta
                avatar={<GameProfileAvatar profile={profile} size={48} />}
                title={
                    <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 4 }}>
                        <span style={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>
                            {profile.nickname || `UID ${profile.game_uid}`}
                        </span>
                        <Space size={4}>
                            {profile.level ? <Tag color="blue">Lv.{profile.level}</Tag> : null}
                            <Tag color={profile.active ? "success" : "error"}>
                                {profile.active ? "Active" : "Suspended"}
                            </Tag>
                        </Space>
                    </div>
                }
                description={
                    <div>
                        <div><strong>{profile.game_name}</strong></div>
                        <Text type="secondary" style={{ fontSize: 12 }}>
                            UID: {profile.game_uid} | {profile.region_name || profile.region || profile.server_id}
                        </Text>
                        {profile.supports_pulls && (
                            <div>
                                <Text type="secondary" style={{ fontSize: 12 }}>
                                    <LastPullsImport profile={profile} />
                                </Text>
                            </div>
                        )}
                        <div style={{ marginTop: 8, display: "flex", flexWrap: "wrap", gap: 4 }}>
                            {!profile.active ? (
                                <Tag color="default">All Automations Suspended</Tag>
                            ) : (
                                <>
                                    {(isEnabled("hoyolab_check_in") || isEnabled("skport_check_in")) && (
                                        <Tag color="green">Check-In</Tag>
                                    )}
                                    {isEnabled("code_redeem") && (
                                        // Only the providers that redeem the codes with the account say whether it can
                                        account.can_redeem_codes === false ? (
                                            <Tooltip title="Code redemption is enabled in settings, but the account cookie lacks required redemption tokens.">
                                                <Tag color="warning" icon={<WarningOutlined />}>Codes (No Token)</Tag>
                                            </Tooltip>
                                        ) : (
                                            <Tag color="cyan">Codes</Tag>
                                        )
                                    )}
                                    {isEnabled("stamina_check") && (
                                        <Tag color="orange">Stamina</Tag>
                                    )}
                                    {isEnabled("realm_currency_check") && (
                                        <Tag color="purple">Teapot</Tag>
                                    )}
                                    {isEnabled("dailies_check") && (
                                        <Tag color="magenta">Dailies</Tag>
                                    )}
                                    {isEnabled("weeklies_check") && (
                                        <Tag color="volcano">Weeklies</Tag>
                                    )}
                                    {isEnabled("endgames_check") && (
                                        <Tag color="red">Endgames</Tag>
                                    )}
                                    {isEnabled("sync_diary") && (
                                        <Tag color="geekblue">Diary Sync</Tag>
                                    )}
                                    {isEnabled("sync_pulls") && (
                                        account.can_auto_renew === false ? (
                                            <Tooltip title="Auto Pulls Synchronization is enabled in settings, but the account cookie has no 'stoken_v2'. Re-login with email and password.">
                                                <Tag color="warning" icon={<WarningOutlined />}>Pulls Sync (No Token)</Tag>
                                            </Tooltip>
                                        ) : (
                                            <Tag color="gold">Pulls Sync</Tag>
                                        )
                                    )}
                                </>
                            )}
                        </div>
                    </div>
                }
            />
        </Card>
    );
}
