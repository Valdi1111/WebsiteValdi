import AccountStatusTags, { getReloginState } from "@PerfectworldBundle/components/account/AccountStatusTags";
import AddAccountDrawer from "@PerfectworldBundle/components/account/AddAccountDrawer";
import { CompassOutlined } from "@ant-design/icons";
import React from "react";

/**
 * Perfect World descriptor for the games SPA (see @GamesBundle/providers).
 * Profiles have no settings of their own (only the shared ones: "active" and the pulls import reminder) and pulls are
 * imported manually.
 */
export default {
    key: "perfectworld",
    label: "Perfect World",
    icon: <CompassOutlined/>,
    AddAccountDrawer,
    AccountStatusTags,
    getReloginState,
    profileSettings: {
        defaults: {},
        Sections: null,
    },
    pullsExtraImporters: [],
};
