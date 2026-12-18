import AccountStatusTags, { getReloginState } from "@ElementagamesBundle/components/account/AccountStatusTags";
import AddAccountModal from "@ElementagamesBundle/components/account/AddAccountModal";
import CodesPage from "@ElementagamesBundle/components/codes/CodesPage";
import { CrownOutlined, GiftOutlined } from "@ant-design/icons";
import React from "react";

/**
 * Elementa Games (Silver Palace) descriptor for the games SPA (see @GamesBundle/providers).
 * Profiles have no automation settings yet (only "active").
 * Pulls use the shared pulls page (`supports_pulls`): its Import menu lists the silver-palace-exporter file importer
 * from the overview (`available_backup_importers`, single "file" upload), so no provider-specific importer is needed.
 * Items have no icon (no catalog): the page shows their initials.
 * Silver Palace profiles (`supports_code_redeem`) get a code redemption page, linked from the profile card.
 */
export default {
    key: "elementagames",
    label: "Elementa Games",
    icon: <CrownOutlined/>,
    AddAccountModal,
    AccountStatusTags,
    getReloginState,
    profileSettings: {
        defaults: {},
        Sections: null,
    },
    pullsExtraImporters: [],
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
