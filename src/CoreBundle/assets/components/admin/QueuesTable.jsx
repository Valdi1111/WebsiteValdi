import ClassName from "@CoreBundle/components/admin/ClassName";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import TitleWithHelp from "@CoreBundle/components/admin/TitleWithHelp";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { Button, Flex, Tag, Typography } from "antd";
import React from "react";

/**
 * The queues of the background jobs page, with the messages that wait, run, are delayed or failed in each one.
 *
 * @param {Object} props
 * @param {import("./AdminApi").Queue[]} props.queues
 * @param {import("./AdminApi").QueueWorker[]} props.workers
 * @param {boolean} props.loading
 * @param {() => void} props.onReload
 * @param {(queue: string) => void} props.onShowFailed shows the failed messages of a queue
 */
export default function QueuesTable({ queues, workers, loading, onReload, onShowFailed }) {
    const rows = React.useMemo(() => {
        const readQueues = new Set(workers.filter(worker => worker.processes.length > 0).flatMap(worker => worker.queues));

        return queues.map(queue => ({ ...queue, stuck: queue.waiting > 0 && !readQueues.has(queue.name) }));
    }, [queues, workers]);

    const columns = React.useMemo(() => [
        {
            title: 'Queue',
            dataIndex: 'name',
            render: (name) => <Typography.Text strong>{name}</Typography.Text>,
        },
        {
            title: 'Waiting',
            dataIndex: 'waiting',
            render: (waiting, { oldest_waiting_at: oldest, stuck }) => <Flex gap="small" wrap>
                <Typography.Text type={stuck ? 'danger' : undefined}>{waiting}</Typography.Text>
                {oldest && <Typography.Text type={stuck ? 'danger' : 'secondary'}>oldest <RelativeTime iso={oldest}/></Typography.Text>}
                {stuck && <Tag color="error" style={{ marginInlineEnd: 0 }}>No running worker</Tag>}
            </Flex>,
        },
        {
            title: 'Running',
            dataIndex: 'running',
            render: (running) => running.length === 0
                ? '-'
                : <Flex vertical>
                    {running.map((message, index) => <span key={index}>
                        <ClassName name={message.message_class}/>{' '}
                        <Typography.Text type="secondary">started <RelativeTime iso={message.started_at}/></Typography.Text>
                    </span>)}
                </Flex>,
        },
        {
            title: 'Delayed',
            dataIndex: 'delayed',
        },
        {
            title: 'Failed',
            dataIndex: 'failed',
            render: (failed, { name }) => failed > 0
                ? <Button color="danger" variant="link" size="small" style={{ padding: 0 }} onClick={() => onShowFailed(name)}>{failed}</Button>
                : failed,
        },
    ], [onShowFailed]);

    return <LocalTable
        rowKey="name"
        title={<TitleWithHelp
            title="Queues"
            help="A delayed message is not due yet: it was sent for later, or it waits for an automatic retry."
        />}
        size="small"
        columns={columns}
        dataSource={rows}
        loading={loading}
        pagination={false}
        onReload={onReload}
    />;
}
