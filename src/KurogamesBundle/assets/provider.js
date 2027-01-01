import AddAccountDrawer from "@KurogamesBundle/components/account/AddAccountDrawer";
import ConveneUrlImportDrawer from "@KurogamesBundle/components/game-profile/ConveneUrlImportDrawer";
import ProfileSettingsSections from "@KurogamesBundle/components/game-profile/ProfileSettingsSections";
import TokenSessionTags, { getTokenReloginState } from "@GamesBundle/components/account/TokenSessionTags";
import { WindowsOutlined } from "@ant-design/icons";
import favicon from "@KurogamesBundle/images/kurogames-favicon.ico";
import React from "react";

/**
 * Kuro Games descriptor for the games SPA (see @GamesBundle/providers).
 * Pulls are imported from a pasted convene history URL or from backup files: there is no server-side sync.
 */
export default {
    key: "kurogames",
    label: "Kuro Games",
    icon: <img src={favicon} alt="" width={16} height={16}/>,
    AddAccountDrawer,
    AccountStatusTags: TokenSessionTags,
    getReloginState: getTokenReloginState,
    profileSettings: {
        // Fallback values for settings present on the profile but still null
        defaults: {
            code_redeem: true,
            stamina_check: false,
            stamina_threshold: -1,
            dailies_check: false,
            weeklies_check: false,
        },
        Sections: ProfileSettingsSections,
    },
    pullsExtraImporters: [
        {
            key: "powershell",
            label: "Import via PowerShell",
            icon: <WindowsOutlined/>,
            isAvailable: (profile) => Boolean(profile?.supports_pulls),
            Drawer: ConveneUrlImportDrawer,
        },
    ],
};
