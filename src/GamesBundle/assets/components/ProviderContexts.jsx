import createBackendApi from "@GamesBundle/components/BackendApi";
import BackendApiContext from "@GamesBundle/components/BackendApiContext";
import GameProviderContext from "@GamesBundle/components/GameProviderContext";
import { App as AntdApp } from "antd";
import React from "react";

/**
 * Backend API and descriptor of a provider for the components below: its pages (ProviderScope) and its profiles on the
 * dashboard.
 */
export default function ProviderContexts({ provider, children }) {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi(`/api/${provider.key}`, app), [provider.key, app]);
    const providerValue = React.useMemo(() => ({ ...provider, basePath: `/${provider.key}` }), [provider]);

    return <GameProviderContext value={providerValue}>
        <BackendApiContext value={api}>
            {children}
        </BackendApiContext>
    </GameProviderContext>;
}
