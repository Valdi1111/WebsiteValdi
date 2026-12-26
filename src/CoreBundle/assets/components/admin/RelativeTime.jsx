import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { Tooltip } from "antd";
import { DateTime } from "luxon";
import React from "react";

/**
 * "3 minutes ago", "in 2 hours", with the date and time in the tooltip.
 *
 * @param {{ iso: string }} props
 */
export default function RelativeTime({ iso }) {
    return <Tooltip title={formatDateTimeFromIso(iso)}>
        {/* In English as the texts around it, not in the language of the browser */}
        <span>{DateTime.fromISO(iso).toRelative({ locale: 'en' })}</span>
    </Tooltip>;
}
