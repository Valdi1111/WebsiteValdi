import { CaretRightOutlined } from "@ant-design/icons";
import { useAdminApi } from "@CoreBundle/components/admin/AdminApiContext";
import ClassName from "@CoreBundle/components/admin/ClassName";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import TitleWithHelp from "@CoreBundle/components/admin/TitleWithHelp";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { formatDateTimeFromIso, formatDuration } from "@CoreBundle/format-utils";
import { Button, Flex, Grid, Popconfirm, Tag, Typography } from "antd";
import React from "react";

const RUN_STATUS_CATALOG = {
    running: { text: 'Running', color: 'processing' },
    succeeded: { text: 'Succeeded', color: 'success' },
    retrying: { text: 'Retrying', color: 'warning' },
    failed: { text: 'Failed', color: 'error' },
};

// Ids are unique only within a schedule
const rowKey = (task) => `${task.schedule}-${task.id}`;

/**
 * "App\HoyoverseBundle\Message\Batch\HoyolabCheckInBatchMessage" => "Hoyolab Check In"
 */
const taskName = (messageClass) => messageClass
    .split('\\').pop()
    .replace(/(Batch)?Message$/, '')
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2');

/**
 * @param {Object} props
 * @param {import("./AdminApi").ScheduledRun|null} props.run
 * @param {() => void} props.onShowFailed
 */
function LastRun({ run, onShowFailed }) {
    if (!run) {
        return '-';
    }
    const { text, color } = RUN_STATUS_CATALOG[run.status];
    const tag = <Tag color={color} style={{ marginInlineEnd: 0 }}>{text}</Tag>;

    return <Flex vertical align="start">
        {run.status === 'failed'
            ? <Button type="link" size="small" style={{ padding: 0 }} onClick={onShowFailed}>{tag}</Button>
            : tag}
        <Typography.Text type="secondary">
            <RelativeTime iso={run.started_at}/>{run.duration !== null && `, ${formatDuration(Math.round(run.duration * 1000))}`}
        </Typography.Text>
    </Flex>;
}

/**
 * The scheduled tasks of the background jobs page: the next and the last run of each one, and a button that runs it now.
 *
 * @param {Object} props
 * @param {import("./AdminApi").ScheduledTask[]} props.schedule
 * @param {boolean} props.loading
 * @param {() => void} props.onReload
 * @param {(queue: string|null) => void} props.onShowFailed shows the failed messages of a queue, null for every queue
 */
export default function ScheduleTable({ schedule, loading, onReload, onShowFailed }) {
    const api = useAdminApi();
    const isMobile = Grid.useBreakpoint().sm === false;

    // Filtered on the name that the page shows, not on the class
    const tasks = React.useMemo(() => schedule.map(task => ({ ...task, name: taskName(task.message_class) })), [schedule]);

    const runNow = (task) => api.withLoadingMessage({
        key: `scheduled-task-${rowKey(task)}`,
        loadingContent: 'Sending the task to its queue...',
        successContent: 'Task sent to its queue',
    }).runScheduledTask(task.schedule, task.id)
        .then(onReload)
        .catch(() => {});

    const columns = React.useMemo(() => [
        {
            title: 'Task',
            dataIndex: 'name',
            filterType: 'text',
            render: (name, task) => <Flex vertical align="start">
                <ClassName name={task.message_class} label={name}/>
                {/* On a phone the column of the schedule is out of view, and several games have the same tasks */}
                <Typography.Text type="secondary" style={{ maxWidth: 260 }}>
                    {[isMobile && task.schedule, task.detail].filter(Boolean).join(' - ')}
                </Typography.Text>
            </Flex>,
        },
        {
            title: 'Schedule',
            dataIndex: 'schedule',
            filterType: 'text',
        },
        {
            title: 'Trigger',
            dataIndex: 'trigger',
            render: (trigger, { timezone }) => <Flex vertical>
                {trigger}
                {timezone && <Typography.Text type="secondary">{timezone}</Typography.Text>}
            </Flex>,
        },
        {
            title: 'Next run',
            dataIndex: 'next_run_at',
            render: (nextRunAt, { overdue }) => nextRunAt
                ? <Flex vertical align="start">
                    {formatDateTimeFromIso(nextRunAt)}
                    <Typography.Text type="secondary"><RelativeTime iso={nextRunAt}/></Typography.Text>
                    {overdue && <Tag color="error" style={{ marginInlineEnd: 0 }}>Overdue</Tag>}
                </Flex>
                : 'Never',
        },
        {
            title: 'Last run',
            dataIndex: 'last_run',
            render: (run, { queue }) => <LastRun run={run} onShowFailed={() => onShowFailed(queue)}/>,
        },
        {
            title: '',
            key: 'actions',
            // In reach without scrolling the table sideways, on a phone too
            fixed: 'right',
            width: isMobile ? 60 : 110,
            render: (_, task) => <Popconfirm
                title={<div style={{ maxWidth: 300 }}>
                    Run &quot;{task.name}&quot; ({[task.schedule, task.detail].filter(Boolean).join(', ')}) now?
                </div>}
                description={<div style={{ maxWidth: 300 }}>
                    It runs for real, for everyone who has it enabled (check-ins, notifications, downloads). The next
                    scheduled run does not change.
                </div>}
                okText="Run now"
                onConfirm={() => runNow(task)}
            >
                <Button size={isMobile ? 'middle' : 'small'} icon={<CaretRightOutlined/>} aria-label="Run now">{!isMobile && 'Run now'}</Button>
            </Popconfirm>,
        },
    ], [api, isMobile, onReload, onShowFailed]);

    return <LocalTable
        rowKey={rowKey}
        title={<TitleWithHelp
            title="Schedule"
            help="When a task is due, the scheduler sends it to its queue and a worker handles it: an overdue task means that the scheduler is not running. Most game tasks only queue one message per profile: for them, &quot;Succeeded&quot; means that the messages were queued, not that each of them succeeded."
        />}
        size="small"
        columns={columns}
        dataSource={tasks}
        loading={loading}
        pagination={{ pageSize: 20 }}
        onReload={onReload}
    />;
}
