import OperationProgressBanner from "@CoreBundle/components/OperationProgressBanner";
import { formatCount } from "@CoreBundle/format-utils";
import { Tag, Typography } from "antd";
import React from "react";

const PHASES = {
    queued: "Queued in background...",
    running: "Reading the folders...",
    completed: "Completed",
    failed: "Failed",
};

/** The files that cannot be read; the page of each series says it too */
const ERRORS_SHOWN = 20;

/**
 * The scan of the manga folder, in the banner the other background operations use.
 *
 * @param {Object} scan Scan
 * @param {() => void} onDismiss
 */
export default function ScanBanner({ scan, onDismiss }) {
    const { status, total, processed, added, updated, missing, errors } = scan;
    const counts = { added, updated, missing };

    return <OperationProgressBanner
        status={status}
        label="Scan"
        phase={PHASES[status]}
        percent={total > 0 ? Math.floor(processed / total * 100) : (status === 'completed' ? 100 : 0)}
        tags={status !== 'queued' && <>
            <Tag color="blue" style={{ margin: 0 }}>Series: {processed} / {total}</Tag>
            {Object.entries(counts).map(([name, count]) => count > 0 && <Tag key={name} style={{ margin: 0 }}>{formatCount(count, 'part')} {name}</Tag>)}
        </>}
        error={scan.error}
        onDismiss={onDismiss}
    >
        {errors.length > 0 && <div style={{ fontSize: 12 }}>
            <Typography.Text type="danger" style={{ fontSize: 'inherit' }}>{formatCount(errors.length, 'error')}</Typography.Text>
            <ul style={{ margin: 0, paddingInlineStart: 20 }}>
                {errors.slice(0, ERRORS_SHOWN).map(({ series, part, error }) => <li key={`${series}/${part}`}>
                    {[series, part].filter(Boolean).join('/')}: {error}
                </li>)}
                {errors.length > ERRORS_SHOWN && <li>and {errors.length - ERRORS_SHOWN} more</li>}
            </ul>
        </div>}
    </OperationProgressBanner>;
}
