import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import OperationProgressBanner from "@CoreBundle/components/OperationProgressBanner";
import { Tag, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text } = Typography;

const PHASES = {
    queued: "Queued in background...",
    running: "Reading the released volumes...",
    completed: "Completed",
    failed: "Failed",
};

/**
 * "Without a series: World End, Gamers": each shelf leads to its page, where "Edit" sets the series
 */
function ShelfLinks({ label, shelves }) {
    const { paths } = useLibrary();
    if (shelves.length === 0) {
        return null;
    }
    return <Text type="secondary" style={{ display: 'block', fontSize: 12 }}>
        {label}: {shelves.map((shelf, index) => <React.Fragment key={shelf.id}>
            {index > 0 && ', '}
            <Link to={paths.shelf(shelf.id)}>{shelf.name}</Link>
        </React.Fragment>)}
    </Text>;
}

/**
 * The check for new volumes of the library, in the banner the pull operations use
 *
 * @param {import("./useReleaseCheck").ReleaseCheck} check
 * @param {() => void} onDismiss
 */
export default function ReleaseCheckBanner({ check, onDismiss }) {
    const over = check.status === 'completed' || check.status === 'failed';

    return <OperationProgressBanner
        status={check.status}
        label="New volumes"
        phase={PHASES[check.status]}
        percent={check.total > 0 ? Math.floor(check.processed / check.total * 100) : (check.status === 'completed' ? 100 : 0)}
        tags={check.status !== 'queued' && <Tag color="blue" style={{ margin: 0 }}>Shelves: {check.processed} / {check.total}</Tag>}
        error={check.error}
        onDismiss={onDismiss}
    >
        {over && check.unlinked.length + check.errors.length > 0 && <>
            <ShelfLinks label='No series found on RanobeDB, set it in "Edit"' shelves={check.unlinked}/>
            <ShelfLinks label="RanobeDB answered with an error, try again later" shelves={check.errors}/>
        </>}
    </OperationProgressBanner>;
}
