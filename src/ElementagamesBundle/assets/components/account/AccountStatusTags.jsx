import SessionStatusTag from "@GamesBundle/components/account/SessionStatusTag";
import React from "react";

/**
 * True when Elementa refused the session (token_refresh_failed) or when it is past its expiry.
 *
 * The session lasts 30 days from the last login or keep-alive (weekly task): unlike the HoYoverse and Gryphline
 * sessions, it cannot renew itself once expired, the user must log in again.
 */
function isSessionLost(account) {
    if (account.token_refresh_failed) {
        return true;
    }
    const expiresAt = account.token_expires_at ? new Date(account.token_expires_at) : null;

    return expiresAt !== null && !Number.isNaN(expiresAt.getTime()) && expiresAt < new Date();
}

/**
 * Elementa Games credential status badge shown in the shared AccountCard header.
 */
export default function AccountStatusTags({ account }) {
    return (
        <SessionStatusTag
            refreshFailed={isSessionLost(account)}
            lastRefreshedAt={account.last_token_refreshed_at}
        />
    );
}

/**
 * Re-login button emphasis: when the session was refused or expired.
 */
export function getReloginState(account) {
    const lost = isSessionLost(account);

    return {
        highlight: lost,
        danger: lost,
    };
}
