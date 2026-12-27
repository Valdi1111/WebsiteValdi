import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { CheckCircleOutlined, CloseCircleOutlined, CloseOutlined, SyncOutlined } from "@ant-design/icons";
import { Button, Card, Progress, Space, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const BORDER_COLORS = { failed: "#ffccc7", completed: "#b7eb8f" };
const PROGRESS_STATUSES = { failed: "exception", completed: "success" };

function StatusIcon({ status }) {
    if (status === "completed") {
        return <CheckCircleOutlined style={{ color: "#52c41a" }} />;
    }
    if (status === "failed") {
        return <CloseCircleOutlined style={{ color: "#ff4d4f" }} />;
    }
    return <SyncOutlined spin style={{ color: "#1677ff" }} />;
}

/**
 * Banner of an operation that runs in the background, above the list it changes: what it is, how far it is and how it
 * ended. The pull operations and the check for new volumes of the books show their own tags and details in it.
 *
 * @param {'queued'|'running'|'completed'|'failed'} status
 * @param {React.ReactNode} label
 * @param {React.ReactNode} phase what it is doing now
 * @param {number} percent
 * @param {React.ReactNode} [tags] the counts, on the right
 * @param {React.ReactNode} [children] details below the bar
 * @param {?string} [error]
 * @param {() => void} [onDismiss] offered once it is over
 */
export default function OperationProgressBanner({ status, label, phase, percent, tags, children, error, onDismiss }) {
    const gap = usePageGap(16);
    const isFinished = status === "completed" || status === "failed";

    return (
        <Card size="small" style={{ marginBottom: gap, borderColor: BORDER_COLORS[status] ?? "#91caff" }}>
            <div
                style={{
                    display: "flex",
                    justifyContent: "space-between",
                    alignItems: "center",
                    flexWrap: "wrap",
                    gap: 8,
                    marginBottom: 6,
                }}
            >
                <Space size={8} wrap>
                    <StatusIcon status={status} />
                    <Text strong>{label}</Text>
                    <Text type="secondary" style={{ fontSize: 12 }}>
                        {phase}
                    </Text>
                </Space>

                <Space size={6} wrap>
                    {tags}
                    {isFinished && onDismiss && (
                        <Button
                            type="text"
                            size="small"
                            icon={<CloseOutlined />}
                            onClick={onDismiss}
                            aria-label="Dismiss status"
                        />
                    )}
                </Space>
            </div>

            <Progress
                percent={percent}
                status={PROGRESS_STATUSES[status] ?? "active"}
                size="small"
                style={{ marginBottom: children || error ? 8 : 0 }}
            />

            {children}

            {error && (
                <Text type="danger" style={{ display: "block", marginTop: 4, fontSize: 12 }}>
                    {error}
                </Text>
            )}
        </Card>
    );
}
