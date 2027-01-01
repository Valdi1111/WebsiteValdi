import { PHONE_COMPONENTS } from "@CoreBundle/components/layout/phoneTheme";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { THEMES, THEME } from "@CoreBundle/components/theme/ThemeConstants";
import ThemeContext from "@CoreBundle/components/theme/ThemeContext";
import CurrentUserContext from "@CoreBundle/components/user/CurrentUserContext";
import useCurrentUserLoader from "@CoreBundle/components/user/useCurrentUserLoader";
import { App, ConfigProvider } from "antd";
import React from "react";

// The cross of every drawer is on the right, as the one of a dialog and of a detail. By default antd has it before the title
const DRAWER = { closable: { placement: 'end' } };

export default function AppRoot({ children }) {
    const [theme, setTheme] = React.useState(localStorage.getItem(THEME) || Object.keys(THEMES)[0]);
    const currentUser = useCurrentUserLoader();
    const isMobile = useIsMobile();
    const antdTheme = React.useMemo(
        () => ({ algorithm: THEMES[theme].antd, components: { ...THEMES[theme].components, ...(isMobile && PHONE_COMPONENTS) } }),
        [theme, isMobile]
    );

    // Load theme or set default
    React.useEffect(() => {
        if (!theme) {
            return;
        }
        localStorage.setItem(THEME, theme);
    }, [theme]);

    return <ThemeContext value={[theme, setTheme]}>
        <CurrentUserContext value={currentUser}>
            <ConfigProvider theme={antdTheme} drawer={DRAWER}>
                <App>
                    {children}
                </App>
            </ConfigProvider>
        </CurrentUserContext>
    </ThemeContext>;
}
