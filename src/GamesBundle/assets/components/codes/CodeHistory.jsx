import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { codeResult } from "@GamesBundle/components/codes/codeResult";
import CodeText from "@GamesBundle/components/codes/CodeText";
import { UndoOutlined } from "@ant-design/icons";
import { Button, Card, Empty, Flex, Grid, Table, Tag, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The codes of a profile that the site or the player dealt with, and the ones that nobody redeemed in time.
 *
 * @param {ReturnType<typeof import("./useProfileCodes").default>} props
 */
export default function CodeHistory({ codes, isPending, undoConfirmation }) {
    const screens = Grid.useBreakpoint();
    const isMobile = !screens.sm;
    // On a phone, or next to the other cards, the rewards and the date go under the code
    const isCompact = !screens.md || (screens.xl && !screens.xxl);

    const renderResult = (code) => {
        const { label, color, hint } = codeResult(code);

        return (
            <Flex gap={4} align="center">
                {/* Not a Hint, which shows nothing with touch: a tap opens this one */}
                <Tooltip title={hint}>
                    <Tag color={color}>{label}</Tag>
                </Tooltip>
                {code.can_undo && (
                    <Tooltip title="Undo">
                        <Button
                            size="small"
                            aria-label="Undo"
                            icon={<UndoOutlined />}
                            loading={isPending(code.code)}
                            onClick={() => undoConfirmation(code.code)}
                        />
                    </Tooltip>
                )}
            </Flex>
        );
    };

    const columns = [
        {
            title: "Code",
            dataIndex: "code",
            key: "code",
            // Else the rewards take the room, and a code breaks in two lines
            width: isCompact ? undefined : "30%",
            render: (code, { rewards, date }) => (
                <CodeText code={code} details={isCompact ? [rewards.join(", "), formatDateTimeFromIso(date)] : []} />
            ),
        },
        {
            title: "Result",
            key: "result",
            render: (_, code) => renderResult(code),
        },
        ...(isCompact ? [] : [
            {
                title: "Rewards",
                dataIndex: "rewards",
                key: "rewards",
                render: (rewards) => rewards.join(", ") || <Text type="secondary">—</Text>,
            },
            {
                title: "Date",
                dataIndex: "date",
                key: "date",
                render: (date) => <span style={{ whiteSpace: "nowrap" }}>{formatDateTimeFromIso(date)}</span>,
            },
        ]),
    ];

    return (
        <Card size={isMobile ? "small" : undefined} title="History" loading={codes === null}>
            <Table
                size="small"
                rowKey="code"
                columns={columns}
                dataSource={codes?.history}
                locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No codes yet" /> }}
                pagination={{
                    pageSize: 10,
                    showSizeChanger: false,
                    hideOnSinglePage: true,
                    simple: isMobile,
                    showTotal: isMobile ? undefined : (total) => `${total} codes`,
                }}
            />
        </Card>
    );
}
