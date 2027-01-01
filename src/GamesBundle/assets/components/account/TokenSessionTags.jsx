import SessionStatusTag from "@GamesBundle/components/account/SessionStatusTag";
import React from "react";

/**
 * Status badge of the accounts whose short-lived session is renewed on demand from a token (Gryphline, Kuro Games): its
 * expiry is not shown, and the badge turns red only when a renewal was refused (token_refresh_failed).
 */
export default function TokenSessionTags({ account }) {
    return (
        <SessionStatusTag
            refreshFailed={Boolean(account.token_refresh_failed)}
            lastRefreshedAt={account.last_token_refreshed_at}
        />
    );
}

/**
 * Re-login button emphasis: only when the renewal was refused.
 */
export function getTokenReloginState(account) {
    const isLost = Boolean(account.token_refresh_failed);

    return { highlight: isLost, danger: isLost };
}
