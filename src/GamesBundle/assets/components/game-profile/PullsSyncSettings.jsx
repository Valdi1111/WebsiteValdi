import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import { Divider } from "antd";
import React from "react";

/**
 * Setting of the automatic pulls sync, for the providers that give the history to the account. The title has the name of
 * the pulls in the game (e.g. "Wishes").
 */
export default function PullsSyncSettings({ supports, isProfileActive, profile }) {
    return supports("sync_pulls") && <>
        <Divider titlePlacement="start">
            <strong>{profile?.pull_label ?? "Pulls"} Sync</strong>
        </Divider>
        <SwitchSetting
            name="sync_pulls"
            label="Automatic Pulls Sync"
            description="Download the new pulls periodically"
            disabled={!isProfileActive}
        />
    </>;
}
