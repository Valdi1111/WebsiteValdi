import { DeleteOutlined, RedoOutlined } from "@ant-design/icons";
import { useAdminApi } from "@CoreBundle/components/admin/AdminApiContext";
import ClassName from "@CoreBundle/components/admin/ClassName";
import TitleWithHelp from "@CoreBundle/components/admin/TitleWithHelp";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { Alert, Button, Flex, Grid, Popconfirm, Typography } from "antd";
import React from "react";

// Ids are unique only within a failure transport
const rowKey = (message) => `${message.failure_transport}-${message.id}`;

/**
 * The messages that failed for good (/api/admin/failed-messages), in the background jobs page: the jobs that failed also
 * after their automatic retries. Each one can go back to its queue or be deleted. Their content is never shown: the
 * backend does not send it.
 *
 * @param {Object} props
 * @param {{ queue: string|null, number: number }} props.filter a new `number` shows only the messages of `queue`
 * @param {number} [props.total] number of failed messages, undefined until the page knows it: they are read when the
 *        table holds another number of them
 * @param {string|null} props.loadedAt when `total` arrived
 * @param {() => void} props.onChange called after a retry or a delete
 */
export default function FailedMessagesTable({ filter, total, loadedAt, onChange }) {
    const api = useAdminApi();
    const isMobile = Grid.useBreakpoint().sm === false;
    const buttonSize = isMobile ? 'middle' : 'small';
    const [messages, setMessages] = React.useState([]);
    const [loading, setLoading] = React.useState(false);

    const load = React.useCallback(() => {
        setLoading(true);
        api.withErrorHandling().getFailedMessages()
            .then(res => setMessages(res.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [api]);

    // Also when `total` is the same as before: a message can fail while the user removes another one
    React.useEffect(() => {
        if (total !== undefined && total !== messages.length) {
            load();
        }
    }, [load, total, loadedAt]);

    const removeRow = (message) => {
        setMessages(list => list.filter(m => rowKey(m) !== rowKey(message)));
        onChange();
    };

    const retry = (message) => api.withLoadingMessage({
        key: `failed-message-${rowKey(message)}`,
        loadingContent: 'Sending the message back...',
        successContent: 'Message sent back to its queue',
    }).retryFailedMessage(message.failure_transport, message.id)
        .then(() => removeRow(message))
        .catch(() => {});

    const remove = (message) => api.withLoadingMessage({
        key: `failed-message-${rowKey(message)}`,
        loadingContent: 'Deleting the message...',
        successContent: 'Message deleted',
    }).deleteFailedMessage(message.failure_transport, message.id)
        .then(() => removeRow(message))
        .catch(() => {});

    const columns = React.useMemo(() => [
        {
            title: 'Message',
            dataIndex: 'message_class',
            filterType: 'text',
            render: (name) => <ClassName name={name}/>,
        },
        {
            title: 'Error',
            dataIndex: 'exception_message',
            filterType: 'text',
            // A fixed width wraps the text: the table is as wide as its content (scroll x "max-content")
            width: 420,
            render: (text, message) => message.exception_class
                ? <Flex vertical style={{ overflowWrap: 'anywhere' }}>
                    <span>
                        <ClassName name={message.exception_class}/>{' '}
                        <Typography.Text copyable={{ text: message.exception_details, tooltips: ['Copy the error and its stack trace', 'Copied'] }}/>
                    </span>
                    {text}
                </Flex>
                : '-',
        },
        {
            title: 'Queue',
            dataIndex: 'original_transport',
            filterType: 'text',
            render: (name) => name ?? '-',
        },
        {
            title: 'Failed at',
            dataIndex: 'failed_at',
            valueType: 'datetime',
            sorter: true,
            defaultSortOrder: 'descend',
            width: 170,
        },
        {
            title: 'Retries',
            dataIndex: 'retry_count',
            width: 90,
        },
        {
            title: 'Failed queue',
            dataIndex: 'failure_transport',
            hidden: true,
        },
        {
            title: '',
            key: 'actions',
            // In reach without scrolling the table sideways, on a phone too
            fixed: 'right',
            width: isMobile ? 100 : 190,
            render: (_, message) => <Flex gap="small" justify="end">
                <Popconfirm
                    title="Send this message back to its queue?"
                    description="A worker handles it again: an old email or notification is sent now."
                    okText="Retry"
                    onConfirm={() => retry(message)}
                >
                    <Button size={buttonSize} icon={<RedoOutlined/>} aria-label="Retry">{!isMobile && 'Retry'}</Button>
                </Popconfirm>
                <Popconfirm
                    title="Delete this message?"
                    description="It will not be handled, and cannot be restored."
                    okText="Delete"
                    okButtonProps={{ danger: true }}
                    onConfirm={() => remove(message)}
                >
                    <Button size={buttonSize} danger icon={<DeleteOutlined/>} aria-label="Delete">{!isMobile && 'Delete'}</Button>
                </Popconfirm>
            </Flex>,
        },
    ], [api, isMobile, onChange]);

    // One line instead of an empty table: the page shows them first, and there are none most of the time
    if (messages.length === 0 && !total) {
        return total === 0 ? <Alert type="success" showIcon title="No failed messages"/> : null;
    }

    return <LocalTable
        // The filter applies only when the table is mounted
        key={filter.number}
        rowKey={rowKey}
        title={<TitleWithHelp
            title="Failed messages"
            help="Background jobs that failed also after their automatic retries. Nothing else happens to them until you retry or delete them. Their content is not shown, because it can hold passwords and tokens."
        />}
        size="small"
        columns={columns}
        dataSource={messages}
        loading={loading}
        pagination={{ pageSize: 20 }}
        defaultFilters={filter.queue ? { original_transport: [{ operator: 'exact', value: filter.queue }] } : undefined}
        onReload={load}
    />;
}
