import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { ReloadOutlined } from "@ant-design/icons";
import { Button, Card, Empty, Space, Table, Tooltip, Typography } from "antd";
import { DateTime } from "luxon";
import React, { useCallback, useEffect, useRef, useState } from "react";

const { Text } = Typography;

/**
 * Redemption time in the viewer's local time, with Elementa's own UTC+8 time (the one the
 * in-game mail shows) on hover. `redeemedAt` is ISO 8601 with the +08:00 offset, or null.
 */
function RedeemedAt({ redeemedAt }) {
    if (!redeemedAt) {
        return <Text type="secondary">Unknown</Text>;
    }
    const elementaTime = DateTime.fromISO(redeemedAt, { setZone: true }).toFormat("yyyy-MM-dd HH:mm:ss");

    return (
        <Tooltip title={`${elementaTime} UTC+8, as in the in-game mail`}>
            <span style={{ whiteSpace: "nowrap" }}>{formatDateTimeFromIso(redeemedAt)}</span>
        </Tooltip>
    );
}

/**
 * The codes that the role has redeemed, below the shared code page of the games (CodesPage of GamesBundle).
 *
 * They come from Elementa Games, and include the ones redeemed from the official page or in game. Their times are shown in
 * the viewer's local time (see RedeemedAt).
 */
export default function RedemptionHistory({ accountId, gameProfileId, redeemedCount, isMobile, onSessionRefused }) {
    const api = useBackendApi();
    const [history, setHistory] = useState({ items: [], total: 0, page: 1, limit: 10 });
    const [loadingHistory, setLoadingHistory] = useState(false);
    const [historyFailed, setHistoryFailed] = useState(false);
    // Only the latest history request updates the table (fast page changes)
    const historyRequestRef = useRef(0);

    const loadHistory = useCallback((targetPage) => {
        const requestId = ++historyRequestRef.current;
        setLoadingHistory(true);
        setHistoryFailed(false);
        api
            .withErrorHandling()
            .codes()
            .history(accountId, gameProfileId, targetPage)
            .then((res) => {
                if (requestId !== historyRequestRef.current) return;
                const data = res.data || {};
                setHistory((prev) => ({
                    items: data.items || [],
                    total: data.total || 0,
                    page: data.page || targetPage,
                    limit: data.limit || prev.limit,
                }));
            })
            .catch((err) => {
                if (requestId !== historyRequestRef.current) return;
                setHistoryFailed(true);
                setHistory((prev) => ({ ...prev, items: [] }));
                if (err?.response?.status === 409) {
                    onSessionRefused();
                }
            })
            .finally(() => {
                if (requestId === historyRequestRef.current) {
                    setLoadingHistory(false);
                }
            });
    }, [api, accountId, gameProfileId, onSessionRefused]);

    // Also after each code redeemed in the page
    useEffect(() => {
        loadHistory(1);
    }, [loadHistory, redeemedCount]);

    const columns = [
        {
            title: "Code",
            dataIndex: "code",
            key: "code",
            render: (code) => (
                <Text copyable={{ text: code }} style={{ fontFamily: "monospace", wordBreak: "break-all" }}>
                    {code}
                </Text>
            ),
        },
        {
            title: "Redeemed at",
            dataIndex: "redeemed_at",
            key: "redeemed_at",
            render: (redeemedAt) => <RedeemedAt redeemedAt={redeemedAt} />,
        },
    ];

    const historyEmptyText = historyFailed ? (
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="The redemption history could not be loaded.">
            <Button icon={<ReloadOutlined />} onClick={() => loadHistory(history.page)}>
                Retry
            </Button>
        </Empty>
    ) : (
        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No codes redeemed yet" />
    );

    return (
        <Card
            size={isMobile ? "small" : undefined}
            title="Redemption history"
            extra={
                <Button
                    type="text"
                    icon={<ReloadOutlined />}
                    loading={loadingHistory}
                    onClick={() => loadHistory(history.page)}
                    aria-label="Reload history"
                />
            }
        >
            <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                <Text type="secondary">
                    Every code redeemed by this role, also from the official page or in game.
                    Times are in your local time.
                </Text>
                <Table
                    size="small"
                    rowKey={(row) => row.id ?? `${row.code}-${row.redeemed_at}`}
                    columns={columns}
                    dataSource={history.items}
                    loading={loadingHistory}
                    locale={{ emptyText: historyEmptyText }}
                    pagination={{
                        current: history.page,
                        pageSize: history.limit,
                        total: history.total,
                        // The API pages with its own limit: only the page can be chosen
                        showSizeChanger: false,
                        hideOnSinglePage: true,
                        simple: isMobile,
                        showTotal: isMobile ? undefined : (total) => `${total} codes`,
                    }}
                    onChange={(pagination) => loadHistory(pagination.current)}
                />
            </Space>
        </Card>
    );
}
