import OperationProgressBanner from "@CoreBundle/components/OperationProgressBanner";
import { isActive } from "@MangaBundle/components/library/useOperation";
import { libraryPaths } from "@MangaBundle/utils/paths";
import { Tag, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const PHASES = {
    queued: "Queued in background...",
    running: "Reading the released volumes...",
    completed: "Completed",
    failed: "Failed",
};

/**
 * @param {string} label
 * @param {{id: number, library_id: number, title: string}[]} series nothing is shown without any
 */
export function SeriesLinks({ label, series }) {
    return series.length > 0 && <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12 }}>
        {label}: {series.map(({ id, title, library_id: libraryId }, index) => <React.Fragment key={id}>
            {index > 0 && ', '}
            <Link to={libraryPaths(libraryId).series(id)}>{title}</Link>
        </React.Fragment>)}
    </Typography.Text>;
}

/**
 * The check for new volumes of every library, in the banner the other background operations use.
 *
 * @param {Object} check ReleaseCheck
 * @param {() => void} onDismiss
 */
export default function ReleaseCheckBanner({ check, onDismiss }) {
    const { status, total, processed, unlinked, errors } = check;

    return <OperationProgressBanner
        status={status}
        label="New volumes"
        phase={PHASES[status]}
        percent={total > 0 ? Math.floor(processed / total * 100) : (status === 'completed' ? 100 : 0)}
        tags={status !== 'queued' && <Tag color="blue" style={{ margin: 0 }}>Series: {processed} / {total}</Tag>}
        error={check.error}
        onDismiss={onDismiss}
    >
        {!isActive(check) && unlinked.length + errors.length > 0 && <>
            <SeriesLinks label="Not matched with a series of MangaBaka" series={unlinked}/>
            <SeriesLinks label="MangaBaka answered with an error, try again later" series={errors}/>
        </>}
    </OperationProgressBanner>;
}
