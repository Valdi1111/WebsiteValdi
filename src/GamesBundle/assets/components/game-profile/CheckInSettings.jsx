import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import { Divider } from "antd";
import React from "react";

/**
 * Settings of the daily check-in on the site of the provider.
 *
 * @param {Object} props
 * @param {string} props.service name of the site (e.g. "HoYoLAB")
 * @param {string} props.prefix of the fields of the profile (e.g. "hoyolab" for hoyolab_check_in)
 */
export default function CheckInSettings({ supports, hasAny, isProfileActive, service, prefix }) {
    return hasAny(`${prefix}_check_in`, `${prefix}_missed_check_in`) && <>
        <Divider titlePlacement="start">
            <strong>{service} Check-In</strong>
        </Divider>
        {supports(`${prefix}_check_in`) && (
            <SwitchSetting
                name={`${prefix}_check_in`}
                label="Daily Check-In"
                description={`Claim the daily check-in reward on ${service} automatically`}
                disabled={!isProfileActive}
            />
        )}
        {supports(`${prefix}_missed_check_in`) && (
            <SwitchSetting
                name={`${prefix}_missed_check_in`}
                label="Missed Check-In"
                description="Check in again at 14:00 if the reward of the day is still unclaimed"
                disabled={!isProfileActive}
            />
        )}
    </>;
}
