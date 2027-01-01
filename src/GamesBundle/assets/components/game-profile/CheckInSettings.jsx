import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import { Divider } from "antd";
import React from "react";

/**
 * Settings of the daily check-in on the site of the provider.
 *
 * @param {Object} props
 * @param {string} props.service name of the site (e.g. "HoYoLAB")
 */
export default function CheckInSettings({ supports, hasAny, isProfileActive, service }) {
    return hasAny("web_check_in", "web_missed_check_in") && <>
        <Divider titlePlacement="start">
            <strong>{service} Check-In</strong>
        </Divider>
        {supports("web_check_in") && (
            <SwitchSetting
                name="web_check_in"
                label="Daily Check-In"
                description={`Claim the daily check-in reward on ${service} automatically`}
                disabled={!isProfileActive}
            />
        )}
        {supports("web_missed_check_in") && (
            <SwitchSetting
                name="web_missed_check_in"
                label="Missed Check-In"
                description="Check in again before the daily reset if the reward is still unclaimed"
                disabled={!isProfileActive}
            />
        )}
    </>;
}
