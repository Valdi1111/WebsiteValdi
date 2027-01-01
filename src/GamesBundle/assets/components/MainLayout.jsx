import PageLayout from "@CoreBundle/components/layout/PageLayout";
import NotificationSettingsDrawer from "@GamesBundle/components/settings/NotificationSettingsDrawer";
import { BellOutlined, CalendarOutlined, DashboardOutlined } from "@ant-design/icons";
import { Link, Outlet } from "react-router";
import React from "react";

/**
 * Layout route of the games SPA: the dashboard, the timeline and one navbar tab per granted provider, page content via
 * <Outlet/>. The avatar menu has the settings of the notifications, the same for every provider.
 */
export default function MainLayout({ providers }) {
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
        ...providers.map((provider) => ({
            key: provider.key,
            label: <Link to={`/${provider.key}`}>{provider.label}</Link>,
            pathname_regex: new RegExp(`^/${provider.key}(/|$)`),
            icon: provider.icon,
        })),
    ], [providers]);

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
