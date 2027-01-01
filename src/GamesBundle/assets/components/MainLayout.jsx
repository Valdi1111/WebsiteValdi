import PageLayout from "@CoreBundle/components/layout/PageLayout";
import NotificationSettingsDrawer from "@GamesBundle/components/settings/NotificationSettingsDrawer";
import { AppstoreOutlined, BellOutlined, CalendarOutlined, DashboardOutlined, DownOutlined } from "@ant-design/icons";
import { Grid } from "antd";
import { Link, Outlet } from "react-router";
import React from "react";

/**
 * Layout route of the games SPA: the dashboard, the timeline and one navbar tab per granted provider, page content via
 * <Outlet/>. Where the tabs of all the providers do not fit side by side (phones and tablets), they are the submenu of
 * one "Games" tab. The avatar menu has the settings of the notifications, the same for every provider.
 */
export default function MainLayout({ providers }) {
    const isNarrow = Grid.useBreakpoint().xl === false;
    const providerItems = React.useMemo(() => providers.map((provider) => ({
        key: provider.key,
        label: <Link to={`/${provider.key}`}>{provider.label}</Link>,
        pathname_regex: new RegExp(`^/${provider.key}(/|$)`),
        icon: provider.icon,
    })), [providers]);

    const navbarItems = React.useMemo(() => [
        {
            key: "dashboard",
            label: <Link to="/">Dashboard</Link>,
            pathname_regex: /^\/$/,
            icon: <DashboardOutlined/>,
        },
        {
            key: "timeline",
            label: <Link to="/timeline">Timeline</Link>,
            pathname_regex: /^\/timeline$/,
            icon: <CalendarOutlined/>,
        },
        ...(isNarrow && providerItems.length > 1
            ? [{
                key: "games",
                label: <>Games <DownOutlined style={{ fontSize: 10 }}/></>,
                icon: <AppstoreOutlined/>,
                children: providerItems,
            }]
            : providerItems),
    ], [providerItems, isNarrow]);

    const [notificationsOpen, setNotificationsOpen] = React.useState(false);
    const dropdownItems = [
        {
            key: "notifications",
            label: "Notifications",
            icon: <BellOutlined/>,
            onClick: () => setNotificationsOpen(true),
        },
    ];

    return <PageLayout
        navbarItems={navbarItems}
        dropdownItems={dropdownItems}
        childrenPost={<NotificationSettingsDrawer open={notificationsOpen} onClose={() => setNotificationsOpen(false)}/>}
    >
        <Outlet/>
    </PageLayout>;
}
