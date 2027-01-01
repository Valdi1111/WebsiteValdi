import NotFoundComponent from "@CoreBundle/components/NotFoundComponent";
import ProviderContexts from "@GamesBundle/components/ProviderContexts";
import AccountsPage from "@GamesBundle/components/account/AccountsPage";
import CodesPage from "@GamesBundle/components/codes/CodesPage";
import PullsPage from "@GamesBundle/components/pulls/PullsPage";
import { Route, Routes } from "react-router";
import React from "react";

/**
 * Everything under /{provider.key}/*: provides the provider's backend API and descriptor
 * and renders its pages. Must be rendered with key={provider.key} so that switching tab
 * remounts the whole subtree instead of reusing the previous provider's state.
 */
export default function ProviderScope({ provider }) {
    const { extraRoutes = [], codesPage } = provider;

    return <ProviderContexts provider={provider}>
        <Routes>
            <Route index element={<AccountsPage/>}/>
            <Route path="accounts/:accountId/profiles/:gameProfileId/pulls" element={<PullsPage/>}/>
            <Route path="accounts/:accountId/profiles/:gameProfileId/codes" element={<CodesPage {...codesPage}/>}/>
            {extraRoutes.map((route) => (
                <Route key={route.path} path={route.path} element={route.element}/>
            ))}
            <Route path="*" element={
                <NotFoundComponent redirectPath={`/${provider.key}`} redirectText={`Back to ${provider.label}`}/>
            }/>
        </Routes>
    </ProviderContexts>;
}
