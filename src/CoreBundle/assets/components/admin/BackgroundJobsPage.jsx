import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useAdminApi } from "@CoreBundle/components/admin/AdminApiContext";
import FailedMessagesTable from "@CoreBundle/components/admin/FailedMessagesTable";
import QueuesTable from "@CoreBundle/components/admin/QueuesTable";
import RefreshFailedAlert from "@CoreBundle/components/admin/RefreshFailedAlert";
import ScheduleTable from "@CoreBundle/components/admin/ScheduleTable";
import usePeriodicData from "@CoreBundle/components/admin/usePeriodicData";
import WorkersTable from "@CoreBundle/components/admin/WorkersTable";
import PageBody from "@CoreBundle/components/layout/PageBody";
import { Flex } from "antd";
import React from "react";

// Two columns when each one has room for its tables, else one
const COLUMNS = 'repeat(auto-fit, minmax(min(100%, 900px), 1fr))';

const NO_ROWS = [];

/**
 * Admin page of the background jobs (/api/admin/background-jobs), for the super admins: the failed messages, the
 * workers, the queues and the scheduled tasks.
 */
export default function BackgroundJobsPage() {
    const api = useAdminApi();
    const gap = usePageGap(16);
    const jobs = usePeriodicData(api.getBackgroundJobs);
    const schedule = usePeriodicData(api.getSchedule);
    const workers = jobs.data?.workers ?? NO_ROWS;

    // `number` changes at each request, also for the same queue after the user removed the filter
    const [failedFilter, setFailedFilter] = React.useState({ queue: null, number: 0 });
    const failedMessages = React.useRef(null);
    const showFailed = React.useCallback((queue) => {
        setFailedFilter(({ number }) => ({ queue, number: number + 1 }));
        failedMessages.current.scrollIntoView({ behavior: 'smooth' });
    }, []);

    return <PageBody padding={16}><Flex vertical gap={gap}>
        <RefreshFailedAlert error={jobs.error ?? schedule.error} loadedAt={jobs.error ? jobs.loadedAt : schedule.loadedAt}/>
        <div ref={failedMessages}>
            <FailedMessagesTable
                filter={failedFilter}
                total={jobs.data?.failed_total}
                loadedAt={jobs.loadedAt}
                onChange={jobs.reload}
            />
        </div>
        <div style={{ display: 'grid', gridTemplateColumns: COLUMNS, gap, alignItems: 'start' }}>
            <Flex vertical gap={gap} style={{ minWidth: 0 }}>
                <WorkersTable workers={workers} loading={jobs.loading} onReload={jobs.reload}/>
                <QueuesTable
                    queues={jobs.data?.queues ?? NO_ROWS}
                    workers={workers}
                    loading={jobs.loading}
                    onReload={jobs.reload}
                    onShowFailed={showFailed}
                />
            </Flex>
            <div style={{ minWidth: 0 }}>
                <ScheduleTable
                    schedule={schedule.data ?? NO_ROWS}
                    loading={schedule.loading}
                    onReload={schedule.reload}
                    onShowFailed={showFailed}
                />
            </div>
        </div>
    </Flex></PageBody>;
}
