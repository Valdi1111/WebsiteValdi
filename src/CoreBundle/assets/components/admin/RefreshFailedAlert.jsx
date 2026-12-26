import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import { Alert } from "antd";
import React from "react";

/**
 * Says that the data of usePeriodicData are not up to date. Nothing while the reads succeed.
 *
 * @param {{ error: string|null, loadedAt: string|null }} props as usePeriodicData returns them
 */
export default function RefreshFailedAlert({ error, loadedAt }) {
    if (!error) {
        return null;
    }

    return <Alert
        type="warning"
        showIcon
        title={<>
            {loadedAt ? <>Not up to date: last refreshed <RelativeTime iso={loadedAt}/>.</> : 'The data could not be loaded.'}
            {' '}The page tries again every 10 seconds.
        </>}
        description={error}
    />;
}
