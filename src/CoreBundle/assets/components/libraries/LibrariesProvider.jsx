import { LibrariesContext } from "@CoreBundle/components/libraries/LibrariesContext";
import ManageLibrariesDrawer from "@CoreBundle/components/libraries/ManageLibrariesDrawer";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import { errorDetail } from "@CoreBundle/api-utils";
import React from "react";
import { useLocation } from "react-router";

/**
 * Loads the libraries once for the whole site, and holds the "Manage libraries" drawer. It is above every page, also
 * the ones without a library: the drawer is how the first one is added.
 *
 * While the list was never loaded, because its request failed, it is asked again when the page changes, when the
 * browser is back online and when the tab is shown again. There is no timer: an expired session would keep it going.
 *
 * @param {import("@CoreBundle/components/libraries/LibrariesContext").LibrariesSite} site
 * @param {import("@CoreBundle/components/libraries/librariesApi").LibrariesAPI} api with a stable reference: a new one
 *        loads the libraries again
 * @param {React.ReactNode} children
 */
export default function LibrariesProvider({ site, api, children }) {
    const { user } = useCurrentUser();
    const isAdmin = Boolean(user?.roles?.includes(site.adminRole));
    const [state, setState] = React.useState({ libraries: null, error: null });
    const [managing, setManaging] = React.useState(false);

    const reload = React.useCallback(() => api
        .getAll()
        .then(
            res => setState({ libraries: res.data, error: null }),
            err => setState(previous => ({ ...previous, error: errorDetail(err) })),
        ), [api]);

    React.useEffect(() => {
        reload();
    }, [reload]);

    const failed = state.libraries === null && state.error !== null;
    const failedRef = React.useRef(failed);
    failedRef.current = failed;

    const { pathname } = useLocation();
    React.useEffect(() => {
        // The drawer belongs to the page it was opened from, like the others (the browser's back and forward buttons)
        setManaging(false);
        if (failedRef.current) {
            reload();
        }
    }, [pathname, reload]);

    React.useEffect(() => {
        if (!failed) {
            return;
        }
        const retry = () => document.visibilityState === 'visible' && reload();
        window.addEventListener('online', retry);
        document.addEventListener('visibilitychange', retry);
        return () => {
            window.removeEventListener('online', retry);
            document.removeEventListener('visibilitychange', retry);
        };
    }, [failed, reload]);

    const openManage = React.useCallback(() => setManaging(true), []);
    const closeManage = React.useCallback(() => setManaging(false), []);
    const value = React.useMemo(() => ({ site, api, isAdmin, ...state, reload, openManage }), [site, api, isAdmin, state, reload, openManage]);

    return <LibrariesContext value={value}>
        {children}
        <ManageLibrariesDrawer open={managing} onClose={closeManage}/>
    </LibrariesContext>;
}
