import AccountStatusTags, { getReloginState } from "@PerfectworldBundle/components/account/AccountStatusTags";
import AddAccountDrawer from "@PerfectworldBundle/components/account/AddAccountDrawer";
import CodeSettings from "@GamesBundle/components/game-profile/CodeSettings";
import favicon from "@PerfectworldBundle/images/perfectworld-favicon.ico";
import React from "react";

/**
 * Perfect World descriptor for the games SPA (see @GamesBundle/providers).
 * The only setting of the profiles, besides the shared ones ("active" and the pulls import reminder), is the
 * notification of the new redeem codes. Pulls are imported manually.
 */
export default {
    key: "perfectworld",
    label: "Perfect World",
    icon: <img src={favicon} alt="" width={16} height={16}/>,
    AddAccountDrawer,
    AccountStatusTags,
    getReloginState,
    profileSettings: {
        defaults: {
            code_redeem: true,
        },
        Sections: CodeSettings,
    },
    pullsExtraImporters: [],
};
