import { CheckCircleOutlined, CloseCircleOutlined } from "@ant-design/icons";
import { Tag, Tooltip } from "antd";
import React from "react";

function formatDate(value) {
    if (!value) {
        return null;
    }
    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? null : date.toLocaleString();
}

/**
 * Session badge for providers whose credentials are renewed automatically (HoYoverse cookie, Gryphline SKPort session).
 *
 * Driven by the flag that the account gets when only a new login helps (cookie_refresh_failed, token_refresh_failed),
 * not by an expiry date: a short-lived session that has expired is renewed on its next use.
 */
export default function SessionStatusTag({ refreshFailed, lastRefreshedAt }) {
    const lastRenewal = formatDate(lastRefreshedAt);

    if (refreshFailed) {
        return (
            <Tooltip title={`The session is no longer valid: click Re-login to sign in again.${lastRenewal ? ` Last successful renewal: ${lastRenewal}.` : ""}`}>
                <Tag color="error" icon={<CloseCircleOutlined />} style={{ margin: 0 }}>
                    Session Refresh Failed
                </Tag>
            </Tooltip>
        );
    }

    return (
        <Tooltip title={lastRenewal ? `Last renewal: ${lastRenewal}` : "Not renewed yet"}>
            <Tag color="green" icon={<CheckCircleOutlined />} style={{ margin: 0 }}>
                Session Active
            </Tag>
        </Tooltip>
    );
}
