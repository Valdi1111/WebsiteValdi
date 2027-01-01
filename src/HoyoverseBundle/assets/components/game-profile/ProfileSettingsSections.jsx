import CheckInSettings from "@GamesBundle/components/game-profile/CheckInSettings";
import CodeSettings from "@GamesBundle/components/game-profile/CodeSettings";
import PullsSyncSettings from "@GamesBundle/components/game-profile/PullsSyncSettings";
import { DailyWeeklySettings, StaminaSettings } from "@GamesBundle/components/game-profile/ReminderSettings";
import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import SettingRow from "@GamesBundle/components/SettingRow";
import ThresholdInput from "@GamesBundle/components/ThresholdInput";
import { Divider, Form, Select } from "antd";
import React from "react";

// Values of EndgameReminder (GamesBundle\Model\Endgame)
const ENDGAME_REMINDER_OPTIONS = [
    { label: "Off", value: "off" },
    { label: "Not Played", value: "not_played" },
    { label: "Full Clear", value: "full_clear" },
];

/**
 * Options of an endgame variant: a variant with levels (EndgameLevel, e.g. the Imaginarium Theater difficulties)
 * takes its levels in place of Full Clear, each one meaning "until this difficulty or a harder one is completed".
 */
function endgameReminderOptions(variant) {
    if (!variant.levels?.length) {
        return ENDGAME_REMINDER_OPTIONS;
    }

    return [
        ...ENDGAME_REMINDER_OPTIONS.filter((option) => option.value !== "full_clear"),
        ...variant.levels.map((level) => ({ label: level.name, value: level.key })),
    ];
}

/**
 * HoYoverse setting sections rendered inside the shared GameProfileSettingsDrawer form.
 */
export default function ProfileSettingsSections({ supports, hasAny, isProfileActive, profile, account }) {
    const sectionProps = { supports, hasAny, isProfileActive, profile };

    return <>
        <CheckInSettings {...sectionProps} service="HoYoLAB" prefix="hoyolab" />
        <CodeSettings
            {...sectionProps}
            isAutomatic={profile.has_web_redemption}
            unavailable={profile.has_web_redemption && !account?.can_redeem_codes
                ? "Automatic redemption unavailable: the account cookie lacks cookie_token_v2, account_mid_v2 or account_id_v2. New codes are notified for manual redemption; log in again with email and password to enable it."
                : null}
        />

        {/* Resource Diary Sync */}
        {supports("sync_diary") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Resource Diary</strong>
                </Divider>
                <SwitchSetting
                    name="sync_diary"
                    label="Sync Diary Logs"
                    description="Download and synchronize resource acquisition logs for charts and historical tracking"
                    disabled={!isProfileActive}
                />
            </>
        )}

        <PullsSyncSettings {...sectionProps} />

        <StaminaSettings
            {...sectionProps}
            title={supports("expeditions_check") ? "Stamina & Expeditions" : undefined}
            max={300}
        >
            {supports("expeditions_check") && (
                <SwitchSetting
                    name="expeditions_check"
                    label="Expeditions Reminder"
                    description="Check the expeditions periodically and send a notification when they are over"
                    disabled={!isProfileActive}
                />
            )}
        </StaminaSettings>

        {/* Realm Currency */}
        {hasAny("realm_currency_check", "realm_currency_threshold") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Realm Currency (Serenitea Pot)</strong>
                </Divider>
                {supports("realm_currency_check") && (
                    <SwitchSetting
                        name="realm_currency_check"
                        label="Realm Currency Reminder"
                        description="Check it periodically and send a notification when it reaches the threshold"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("realm_currency_threshold") && (
                    <SettingRow
                        label="Realm Currency Threshold"
                        description="Amount that sends the notification (Off = only when it is full)"
                    >
                        <Form.Item name="realm_currency_threshold" noStyle>
                            <ThresholdInput min={-1} step={100} width={120} disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
            </>
        )}

        <DailyWeeklySettings {...sectionProps}>
            {supports("shop_status_check") && (
                <SwitchSetting
                    name="shop_status_check"
                    label="Shop Reminder"
                    description="Check the Video Store periodically and send a notification when it has sold all the videos"
                    disabled={!isProfileActive}
                />
            )}
        </DailyWeeklySettings>

        {/* Endgames */}
        {hasAny("endgames_check", "endgames_settings") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Endgames</strong>
                </Divider>
                {supports("endgames_check") && (
                    <SwitchSetting
                        name="endgames_check"
                        label="Endgames Reminder"
                        description="Daily notification in the last days of an endgame period. For each mode: Not Played reminds it until you play it, Full Clear until the maximum (S rank, all stars), a difficulty until you complete it or a harder one"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("endgames_settings") && (profile?.endgames ?? []).flatMap((endgame) =>
                    endgame.variants.map((variant) => (
                        <SettingRow
                            key={`${endgame.key}.${variant.key}`}
                            label={variant.name}
                        >
                            <Form.Item name={["endgames_settings", endgame.key, variant.key]} noStyle>
                                <Select
                                    style={{ width: 130 }}
                                    disabled={!isProfileActive}
                                    options={endgameReminderOptions(variant)}
                                />
                            </Form.Item>
                        </SettingRow>
                    ))
                )}
            </>
        )}

        {/* Mimo Web Events */}
        {hasAny("mimo_check", "mimo_redeem", "mimo_redeem_draw", "mimo_lottery", "mimo_reserve_points") && (
            <>
                <Divider titlePlacement="start">
                    <strong>HoYoLAB Mimo Events</strong>
                </Divider>
                {supports("mimo_check") && (
                    <SwitchSetting
                        name="mimo_check"
                        label="Mimo Check"
                        description="Perform daily check-in and missions on HoYoLAB Mimo events"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("mimo_redeem") && (
                    <SwitchSetting
                        name="mimo_redeem"
                        label="Mimo Redeem"
                        description="Automatically redeem shop rewards using available Mimo points"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("mimo_redeem_draw") && (
                    <SwitchSetting
                        name="mimo_redeem_draw"
                        label="Mimo Redeem Draw"
                        description="Automatically participate in point prize draws"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("mimo_lottery") && (
                    <SwitchSetting
                        name="mimo_lottery"
                        label="Mimo Lottery"
                        description="Enter periodic Mimo lottery events"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("mimo_reserve_points") && (
                    <SettingRow
                        label="Mimo Reserve Points"
                        description="Minimum points to keep in reserve (Off = spend all available points)"
                    >
                        <Form.Item name="mimo_reserve_points" noStyle>
                            <ThresholdInput min={-1} step={50} width={120} disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
            </>
        )}

        {/* Hilichurl Web Events */}
        {hasAny("hilichurl_check", "hilichurl_redeem") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Hilichurl Treasure Events</strong>
                </Divider>
                {supports("hilichurl_check") && (
                    <SwitchSetting
                        name="hilichurl_check"
                        label="Hilichurl Check"
                        description="Complete daily tasks on Hilichurl's Treasure Corner event"
                        disabled={!isProfileActive}
                    />
                )}
                {supports("hilichurl_redeem") && (
                    <SwitchSetting
                        name="hilichurl_redeem"
                        label="Hilichurl Redeem"
                        description="Automatically redeem rewards in Hilichurl's Treasure Corner"
                        disabled={!isProfileActive}
                    />
                )}
            </>
        )}
    </>;
}
