import { DeleteOutlined, RedoOutlined } from "@ant-design/icons";
import { useAdminApi } from "@CoreBundle/components/admin/AdminApiContext";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { Button, Flex, Grid, Popconfirm, Tooltip, Typography } from "antd";
import React from "react";

// Ids are unique only within a failure transport
const rowKey = (message) => `${message.failure_transport}-${message.id}`;

/**
 * A PHP class by its short name, with the whole one in the tooltip.
 */
function ClassName({ name }) {
    return <Tooltip title={name}>
        <Typography.Text strong>{name.split('\\').pop()}</Typography.Text>
    </Tooltip>;
}

/**
 * Admin page of the messages that failed for good (/api/admin/failed-messages), for the super admins: the background
 * jobs that failed also after their automatic retries. Each one can go back to its queue or be deleted. Their content
 * is never shown: the backend does not send it.
 */
export default function FailedMessagesPage() {
    const api = useAdminApi();
    const isMobile = Grid.useBreakpoint().sm === false;
    const buttonSize = isMobile ? 'middle' : 'small';
    const [messages, setMessages] = React.useState([]);
    const [loading, setLoading] = React.useState(true);

    const load = React.useCallback(() => {
        setLoading(true);
        api.withErrorHandling().getFailedMessages()
            .then(res => setMessages(res.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [api]);

    React.useEffect(load, [load]);

    const removeRow = (message) => setMessages(list => list.filter(m => rowKey(m) !== rowKey(message)));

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
    ], [api, isMobile]);

    return <Flex vertical gap="middle" style={{ width: '100%', maxWidth: 1400, margin: '0 auto', padding: isMobile ? 8 : 24, overflowY: 'auto' }}>
        <Typography.Paragraph type="secondary" style={{ marginBottom: 0 }}>
            Background jobs (emails, notifications, imports, downloads) that failed also after their automatic retries.
            Nothing else happens to them until you retry or delete them. Their content is not shown, because it can hold
            passwords and tokens.
        </Typography.Paragraph>
        <LocalTable
            rowKey={rowKey}
            title="Failed messages"
            columns={columns}
            dataSource={messages}
            loading={loading}
            pagination={{ pageSize: 20 }}
            onReload={load}
        />
    </Flex>;
}
