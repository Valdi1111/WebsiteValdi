import { CloudServerOutlined, HomeOutlined, TeamOutlined } from "@ant-design/icons";
import createAdminApi from "@CoreBundle/components/admin/AdminApi";
import AdminApiContext from "@CoreBundle/components/admin/AdminApiContext";
import BackgroundJobsPage from "@CoreBundle/components/admin/BackgroundJobsPage";
import { SUPER_ADMIN_ROLE } from "@CoreBundle/components/admin/roles";
import UsersPage from "@CoreBundle/components/admin/UsersPage";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import { App as AntdApp } from "antd";
import { BrowserRouter, Link, Navigate, Outlet, Route, Routes } from "react-router";
import React from "react";

const NAVBAR_ITEMS = [
    {
        key: 'home',
        // The app of the current subdomain, outside of this router
        label: <a href="/">Home</a>,
        pathname_regex: /^\/$/,
        icon: <HomeOutlined/>,
    },
    {
        key: 'users',
        label: <Link to="/admin/users">Users</Link>,
        pathname_regex: /^\/admin\/users$/,
        icon: <TeamOutlined/>,
    },
];

// Only for the super admins: the backend refuses its API to the others anyway
const SUPER_ADMIN_NAVBAR_ITEMS = [
    ...NAVBAR_ITEMS,
    {
        key: 'backgroundJobs',
        label: <Link to="/admin/background-jobs">Background jobs</Link>,
        pathname_regex: /^\/admin\/background-jobs$/,
        icon: <CloudServerOutlined/>,
    },
];

/**
 * Admin app of the "admin" entry (AdminController serves every /admin/* path to the admins).
 *
 * @param {{ switchUserToken: string }} props the CSRF token of the forms that impersonate a user
 */
export default function AdminApp({ switchUserToken }) {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createAdminApi(app), []);
    const { user } = useCurrentUser();
    const navbarItems = user?.roles?.includes(SUPER_ADMIN_ROLE) ? SUPER_ADMIN_NAVBAR_ITEMS : NAVBAR_ITEMS;

    return <AdminApiContext value={api}>
        <BrowserRouter>
            <Routes>
                <Route element={<PageLayout navbarItems={navbarItems}><Outlet/></PageLayout>}>
                    <Route path="/admin" element={<Navigate to="/admin/users" replace/>}/>
                    <Route path="/admin/users" element={<UsersPage switchUserToken={switchUserToken}/>}/>
                    <Route path="/admin/background-jobs" element={<BackgroundJobsPage/>}/>
                    {/* The address of the failed messages when they had their own page */}
                    <Route path="/admin/failed-messages" element={<Navigate to="/admin/background-jobs" replace/>}/>
                    <Route path="*" element={<NotFoundComponent redirectPath="/admin/users" redirectText="Back to users"/>}/>
                </Route>
            </Routes>
        </BrowserRouter>
    </AdminApiContext>;
}
