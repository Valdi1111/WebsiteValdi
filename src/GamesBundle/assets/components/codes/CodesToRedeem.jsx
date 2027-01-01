import CodesCard from "@GamesBundle/components/codes/CodesCard";
import CodeText from "@GamesBundle/components/codes/CodeText";
import { Button, Collapse, Empty, Flex, Table, Typography } from "antd";
import React from "react";

const { Text } = Typography;

function CodesTable({ codes, isPending, onConfirm }) {
    return (
        <Table
            size="small"
            rowKey="code"
            showHeader={false}
            pagination={false}
            dataSource={codes}
            locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No codes to redeem" /> }}
            columns={[
                {
                    dataIndex: "code",
                    key: "code",
                    render: (code, { rewards }) => <CodeText code={code} details={[rewards.join(", ")]} />,
                },
                {
                    dataIndex: "code",
                    key: "confirm",
                    align: "end",
                    render: (code) => (
                        <Button loading={isPending(code)} onClick={() => onConfirm(code)}>
                            Mark as redeemed
                        </Button>
                    ),
                },
            ]}
        />
    );
}

/**
 * The active codes that the player has to redeem by hand.
 *
 * @param {ReturnType<typeof import("./useProfileCodes").default>} props
 */
export default function CodesToRedeem({ codes, failed, reloading, isPending, reload, confirm }) {
    const { instructions = null, to_redeem: toRedeem = [], older = [] } = codes ?? {};

    return (
        <CodesCard
            title="To redeem"
            reloadLabel="Reload codes"
            reloading={reloading}
            onReload={reload}
            loading={codes === null && !failed}
            error={failed ? "The codes could not be loaded." : null}
        >
            <Flex vertical gap="middle">
                {toRedeem.length + older.length > 0 && (
                    <Text type="secondary">
                        {instructions !== null
                            ? `${instructions} Then mark the codes here.`
                            : "Redeem by hand the codes that the site could not redeem, then mark them here."}
                    </Text>
                )}

                <CodesTable codes={toRedeem} isPending={isPending} onConfirm={confirm} />

                {older.length > 0 && (
                    <Collapse
                        size="small"
                        items={[{
                            key: "older",
                            label: `Older codes (${older.length})`,
                            children: (
                                <Flex vertical gap="small">
                                    <Text type="secondary">Most of these codes have expired.</Text>
                                    <CodesTable codes={older} isPending={isPending} onConfirm={confirm} />
                                </Flex>
                            ),
                        }]}
                    />
                )}
            </Flex>
        </CodesCard>
    );
}
