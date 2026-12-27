import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import React from "react";

/**
 * "Last import: 3 days ago (automatic sync)", with the exact date in the tooltip. Unknown until the first import after
 * the date started to be stored.
 *
 * @param {{ profile: Object }} props
 */
export default function LastPullsImport({ profile }) {
    if (!profile.last_pulls_import_at) {
        return "Last import: unknown";
    }

    return (
        <>
            Last import: <RelativeTime iso={profile.last_pulls_import_at} />{" "}
            ({profile.last_pulls_import_automatic ? "automatic sync" : "manual"})
        </>
    );
}
