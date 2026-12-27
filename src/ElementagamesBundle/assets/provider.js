import AccountStatusTags, { getReloginState } from "@ElementagamesBundle/components/account/AccountStatusTags";
import AddAccountDrawer from "@ElementagamesBundle/components/account/AddAccountDrawer";
import CodesPage from "@ElementagamesBundle/components/codes/CodesPage";
import PowershellPullImportDrawer from "@ElementagamesBundle/components/game-profile/PowershellPullImportDrawer";
import { CrownOutlined, GiftOutlined, WindowsOutlined } from "@ant-design/icons";
import React from "react";

/**
 * Elementa Games (Silver Palace) descriptor for the games SPA (see @GamesBundle/providers).
 * Profiles have no settings of their own yet (only the shared ones: "active" and the pulls import reminder).
 * Pulls use the shared pulls page (`supports_pulls`): its Import menu lists the silver-palace-exporter file importer
 * from the overview (`available_backup_importers`, single "file" upload), and "Import via PowerShell", which runs the
 * site's export script on the player's PC and then uploads its file through the same importer.
 * Items have no icon (no catalog): the page shows their initials.
 * Silver Palace profiles (`supports_code_redeem`) get a code redemption page, linked from the profile card.
 */
export default {
    key: "elementagames",
    label: "Elementa Games",
    icon: <CrownOutlined/>,
    AddAccountDrawer,
    AccountStatusTags,
    getReloginState,
    profileSettings: {
        defaults: {},
        Sections: null,
    },
    pullsExtraImporters: [
        {
            key: "powershell",
            label: "Import via PowerShell",
            icon: <WindowsOutlined/>,
            isAvailable: (profile) => Boolean(profile?.supports_pulls),
            Drawer: PowershellPullImportDrawer,
        },
    ],
    extraRoutes: [
        { path: "accounts/:accountId/profiles/:gameProfileId/codes", element: <CodesPage/> },
    ],
    profileActions: [
        {
            key: "codes",
            title: "Redeem Codes",
            icon: <GiftOutlined/>,
            isAvailable: (profile) => Boolean(profile?.supports_code_redeem),
            path: "codes",
        },
    ],
};
