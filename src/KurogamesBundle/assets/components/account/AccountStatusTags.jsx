import SessionStatusTag from "@GamesBundle/components/account/SessionStatusTag";
import React from "react";

/**
 * Kuro Games credential status badges shown in the shared AccountCard header.
 *
 * The access token is renewed on demand from the auto token, so its expiry is not shown: the badge turns red
 * only when a renewal was refused (token_refresh_failed).
 */
export default function AccountStatusTags({ account }) {
    return (
        <SessionStatusTag
            refreshFailed={Boolean(account.token_refresh_failed)}
            lastRefreshedAt={account.last_token_refreshed_at}
        />
    );
}

/**
 * Re-login button emphasis: only when the automatic token renewal was refused.
 */
export function getReloginState(account) {
    const tokenRefreshFailed = Boolean(account.token_refresh_failed);

    return {
        highlight: tokenRefreshFailed,
        danger: tokenRefreshFailed,
    };
}
