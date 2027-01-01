import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import { Divider } from "antd";
import React from "react";

/**
 * "Redeem Codes" section of the settings drawer. Nothing when the profile has no such setting.
 *
 * @param {Object} props
 * @param {boolean} [props.isAutomatic] the site redeems the codes; otherwise it only notifies them
 * @param {React.ReactNode} [props.unavailable] why the site cannot redeem the codes of this account, if it cannot
 */
export default function CodeSettings({ supports, isProfileActive, isAutomatic = false, unavailable = null }) {
    return supports("code_redeem") && <>
        <Divider titlePlacement="start">
            <strong>Redeem Codes</strong>
        </Divider>
        <SwitchSetting
            name="code_redeem"
            label={isAutomatic ? "Automatic Code Redemption" : "New Code Notification"}
            description={unavailable
                ? <span style={{ color: "#faad14" }}>{unavailable}</span>
                : isAutomatic
                    ? "Redeem the new codes automatically and send a notification with the result"
                    : "Send a notification when new codes are published (codes are redeemed in game)"}
            disabled={!isProfileActive}
        />
    </>;
}
