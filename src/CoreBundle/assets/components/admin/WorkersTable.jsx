import { SyncOutlined } from "@ant-design/icons";
import { useAdminApi } from "@CoreBundle/components/admin/AdminApiContext";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import TitleWithHelp from "@CoreBundle/components/admin/TitleWithHelp";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { formatBytes } from "@CoreBundle/format-utils";
import { Button, Flex, Grid, Popconfirm, Tag, Tooltip, Typography } from "antd";
import React from "react";

// A worker that is not in programs.list has no name, but at least one process
const workerKey = (worker) => worker.name ?? worker.processes[0].pid;

/**
 * Stops a worker after its current message: Supervisor starts it again. That needs a running worker, so the button is
 * disabled for a stopped one.
 *
 * @param {Object} props
 * @param {boolean} props.running
 * @param {boolean} props.isMobile
 * @param {() => void} props.onRestart
 */
function RestartButton({ running, isMobile, onRestart }) {
    const button = <Button
        size={isMobile ? 'middle' : 'small'}
        icon={<SyncOutlined/>}
        aria-label="Restart"
        disabled={!running}
        // A disabled button fires no hover events: the span gets them for the tooltip
        style={running ? undefined : { pointerEvents: 'none' }}
    >
        {!isMobile && 'Restart'}
    </Button>;

    if (!running) {
        return <Tooltip title="Not running: start it on the server with supervisorctl, or run scripts/setup-supervisor.sh when a release added or changed it.">
            <span style={{ display: 'inline-block', cursor: 'not-allowed' }}>{button}</span>
        </Tooltip>;
    }

    return <Popconfirm
        title="Restart this worker?"
        description={<div style={{ maxWidth: 300 }}>
            It ends its current message first, then Supervisor starts it again. A download or an EPUBCheck run can take
            minutes.
        </div>}
        okText="Restart"
        onConfirm={onRestart}
    >
        {button}
    </Popconfirm>;
}

/**
 * The workers of the background jobs page: the ones that Supervisor must run, compared with the processes that run.
 *
 * @param {Object} props
 * @param {import("./AdminApi").QueueWorker[]} props.workers
 * @param {boolean} props.loading
 * @param {() => void} props.onReload
 */
export default function WorkersTable({ workers, loading, onReload }) {
    const api = useAdminApi();
    const isMobile = Grid.useBreakpoint().sm === false;

    // One field per column: LocalTable shows and hides the columns by their field
    const rows = React.useMemo(() => workers.map(worker => ({
        ...worker,
        started_at: worker.processes.map(process => process.started_at).toSorted((a, b) => new Date(a) - new Date(b))[0],
        memory: worker.processes.reduce((sum, process) => sum + process.memory, 0),
    })), [workers]);

    const restart = (name) => api.withLoadingMessage({
        key: `worker-${name}`,
        loadingContent: 'Asking the worker to restart...',
        successContent: 'The worker restarts after its current message',
    }).restartWorker(name)
        .then(onReload)
        .catch(() => {});

    const columns = React.useMemo(() => [
        {
            title: 'Worker',
            dataIndex: 'name',
            // On a phone the name wraps, so that the processes are in view too. Every column has a width: the free space
            // goes to all of them in proportion
            width: isMobile ? 160 : 270,
            render: (name) => name
                ? <Typography.Text strong>{name}</Typography.Text>
                : <Typography.Text type="secondary">Not in programs.list</Typography.Text>,
        },
        {
            title: 'Processes',
            dataIndex: 'processes',
            width: 90,
            render: (processes, { name, expected }) => <Flex gap="small">
                <Tag color={processes.length < expected ? 'error' : 'success'} style={{ marginInlineEnd: 0 }}>
                    {name ? `${processes.length}/${expected}` : processes.length}
                </Tag>
                {processes.some(process => process.outdated) && <Tooltip title="Started before the last deploy: restart it to run the new code">
                    <Tag color="warning" style={{ marginInlineEnd: 0 }}>Old code</Tag>
                </Tooltip>}
            </Flex>,
        },
        {
            title: 'Queues',
            dataIndex: 'queues',
            valueType: 'tags',
            // A fixed width wraps the tags: the table is as wide as its content (scroll x "max-content")
            width: 200,
        },
        {
            title: 'Started',
            dataIndex: 'started_at',
            width: 110,
            render: (startedAt) => startedAt ? <RelativeTime iso={startedAt}/> : '-',
        },
        {
            title: 'Memory',
            dataIndex: 'memory',
            width: 85,
            render: (memory) => memory ? formatBytes(memory) : '-',
        },
        {
            title: '',
            key: 'actions',
            // In reach without scrolling the table sideways, on a phone too
            fixed: 'right',
            width: isMobile ? 60 : 110,
            render: (_, { name, processes }) => name && <RestartButton
                running={processes.length > 0}
                isMobile={isMobile}
                onRestart={() => restart(name)}
            />,
        },
    ], [api, isMobile, onReload]);

    return <LocalTable
        rowKey={workerKey}
        title={<TitleWithHelp
            title="Workers"
            help="The workers handle the messages of their queues: emails, notifications, game tasks, downloads. Supervisor starts them again when they stop."
        />}
        size="small"
        columns={columns}
        dataSource={rows}
        loading={loading}
        pagination={false}
        onReload={onReload}
    />;
}
