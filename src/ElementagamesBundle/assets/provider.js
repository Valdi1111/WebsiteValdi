import AccountStatusTags, { getReloginState } from "@ElementagamesBundle/components/account/AccountStatusTags";
import AddAccountModal from "@ElementagamesBundle/components/account/AddAccountModal";
import { CrownOutlined } from "@ant-design/icons";
import React from "react";

/**
 * Elementa Games (Silver Palace) descriptor for the games SPA (see @GamesBundle/providers).
 * Profiles have no automation settings yet (only "active") and pulls are imported manually.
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
};
