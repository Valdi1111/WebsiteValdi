import { LogoutOutlined, MoonOutlined, NotificationOutlined, SunOutlined, TeamOutlined, UserOutlined } from "@ant-design/icons";
import { ConfigProvider, Dropdown, Grid, Layout, Menu, theme as antdTheme } from "antd";
import ActivityButton from "@CoreBundle/components/activity/ActivityButton";
import ReleaseNotesDrawer from "@CoreBundle/components/release-notes/ReleaseNotesDrawer";
import { useThemes } from "@CoreBundle/components/theme/ThemeContext";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import UserAvatar from "@CoreBundle/components/user/UserAvatar";
import { useLocation } from "react-router";
import React from "react";

// Core page, outside of the bundle apps' routers: a plain link loads it on the current subdomain
const PROFILE_URL = '/profile';
// Core admin page, outside of the bundle apps' routers like the profile
const ADMIN_USERS_URL = '/admin/users';

/** The other sites that the user can open (other_sites.html.twig), each with the icon of its browser tab */
const SITE_ITEMS = OTHER_SITES.map(({ name, url, icon }) => ({
    key: `site-${name}`,
    label: <a href={url}>{name}</a>,
    icon: <img src={icon} alt="" width={14} height={14}/>,
}));

// On phones (below antd's `sm`) the header keeps only a thin edge instead of antd's 50px on each side, and the
// navbar items are narrower, so that the horizontal menu shows its items instead of folding them into "···"
const MOBILE_HEADER_PADDING = '0 8px';
/** As the content of the pages: the 50 px of antd leave the last entries of the menu to its "..." on a tablet */
const TABLET_HEADER_PADDING = '0 24px';
const MOBILE_MENU_THEME = { components: { Menu: { itemPaddingInline: 10, iconMarginInlineEnd: 6 } } };

/**
 * Layout of the pages of a bundle: the header with the navbar and the avatar menu, which also leads to the other sites
 * of the user, and the page below it. Inside an ActivityProvider the header also has the operations of the site, for its
 * admins.
 *
 * @param {Object[]} [navbarItems] items of the horizontal menu, each with the `pathname_regex` of its pages. An item with
 *        `children` is a submenu, where the children have the `pathname_regex`
 * @param {React.ReactNode} [navbarExtra] shown in the header between the navbar and the avatar (a selector)
 * @param {Object[]} [dropdownItems] items added to the avatar menu
 * @param {React.ReactNode} [childrenPre]
 * @param {React.ReactNode} children
 * @param {React.ReactNode} [childrenPost]
 */
export default function PageLayout({ navbarItems = [], navbarExtra = null, dropdownItems = [], childrenPre, children, childrenPost }) {
    const { token: { colorBgContainer } } = antdTheme.useToken();
    const screens = Grid.useBreakpoint();
    const isMobile = screens.sm === false;
    const location = useLocation();
    const [theme, setTheme] = useThemes();
    const { user } = useCurrentUser();
    const [releaseNotesOpen, setReleaseNotesOpen] = React.useState(false);
    // With a tap, the hover trigger would open the menu again after an item closed it, over what the item opened. The
    // pointer decides, not the width: tablets and phones on their side are wide
    const menuTrigger = window.matchMedia('(hover: none)').matches ? 'click' : 'hover';

    const navbarSelectedKeys = React.useMemo(
        () => navbarItems
            .flatMap(item => item.children ?? [item])
            .filter(item => item.pathname_regex.test(location.pathname))
            .map(item => item.key.toString()),
        [location, navbarItems]
    );

    const profileItem = {
        key: 'profile',
        label: <a href={PROFILE_URL}>Profile</a>,
        icon: <UserOutlined/>,
    };

    // Only for the admins: the backend refuses the admin pages to the other users anyway
    const adminItems = user?.roles?.includes('ROLE_ADMIN')
        ? [{ key: 'adminUsers', label: <a href={ADMIN_USERS_URL}>Users</a>, icon: <TeamOutlined/> }]
        : [];

    return <Layout className="viewport-height">
        {childrenPre}
        <Layout.Header style={{
            display: 'flex',
            alignItems: 'center',
            background: colorBgContainer,
            ...(screens.lg === false ? { padding: isMobile ? MOBILE_HEADER_PADDING : TABLET_HEADER_PADDING } : {}),
        }}>
            {/* A nested ConfigProvider adds the tokens to the app's theme, it does not replace it */}
            <ConfigProvider theme={isMobile ? MOBILE_MENU_THEME : undefined}>
                <Menu
                    mode="horizontal"
                    triggerSubMenuAction={menuTrigger}
                    selectedKeys={navbarSelectedKeys}
                    style={{ flex: 1, minWidth: 0 }}
                    items={navbarItems}
                />
            </ConfigProvider>
            {navbarExtra}
            <ActivityButton/>
            <Dropdown
                arrow
                trigger={[menuTrigger]}
                menu={{
                    items: [
                        // Who is logged in, once /api/me answered
                        user
                            ? { key: 'account', type: 'group', label: user.email, children: [profileItem, ...adminItems] }
                            : profileItem,
                        ...(SITE_ITEMS.length > 0 ? [{ type: 'divider' }, ...SITE_ITEMS] : []),
                        {
                            type: 'divider',
                        },
                        ...dropdownItems,
                        {
                            key: 'changeTheme',
                            label: theme === 'light' ? 'Dark theme' : 'Light theme',
                            icon: theme === 'light' ? <MoonOutlined/> : <SunOutlined/>,
                            onClick: () => setTheme(theme => theme === 'light' ? 'dark' : 'light'),
                        },
                        {
                            key: 'releaseNotes',
                            label: "What's new",
                            // Null when the version is unknown (base.html.twig)
                            extra: APP_VERSION,
                            icon: <NotificationOutlined/>,
                            onClick: () => setReleaseNotesOpen(true),
                        },
                        {
                            type: 'divider',
                        },
                        {
                            key: 'signOut',
                            label: <a href="/logout">Sign out</a>,
                            icon: <LogoutOutlined/>,
                            danger: true,
                        },
                    ]
                }}
            >
                <UserAvatar user={user} style={{ cursor: 'pointer' }}/>
            </Dropdown>
        </Layout.Header>
        <Layout.Content style={{ display: 'flex', maxHeight: '100%' }}>
            {children}
        </Layout.Content>
        {childrenPost}
        <ReleaseNotesDrawer open={releaseNotesOpen} onClose={() => setReleaseNotesOpen(false)}/>
    </Layout>;

}
