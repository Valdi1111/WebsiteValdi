import AddAccountDrawer from "@GryphlineBundle/components/account/AddAccountDrawer";
import ProfileSettingsSections from "@GryphlineBundle/components/game-profile/ProfileSettingsSections";
import TokenSessionTags, { getTokenReloginState } from "@GamesBundle/components/account/TokenSessionTags";
import favicon from "@GryphlineBundle/images/gryphline-favicon.ico";
import React from "react";

/**
 * Gryphline descriptor for the games SPA (see @GamesBundle/providers).
 */
export default {
    key: "gryphline",
    label: "Gryphline",
    icon: <img src={favicon} alt="" width={16} height={16}/>,
    AddAccountDrawer,
    AccountStatusTags: TokenSessionTags,
    getReloginState: getTokenReloginState,
    profileSettings: {
        // Fallback values for settings present on the profile but still null
        defaults: {
            skport_check_in: true,
            skport_missed_check_in: true,
            code_redeem: true,
            stamina_check: false,
            stamina_threshold: -1,
            dailies_check: false,
            weeklies_check: false,
            sync_pulls: false,
        },
        Sections: ProfileSettingsSections,
    },
};
