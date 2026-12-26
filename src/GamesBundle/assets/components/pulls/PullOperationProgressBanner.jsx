import OperationProgressBanner from "@CoreBundle/components/OperationProgressBanner";
import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    SyncOutlined,
    WarningOutlined,
} from "@ant-design/icons";
import { Space, Tag, Tooltip } from "antd";
import React from "react";

const PHASE_LABELS = {
    queued: "Queued in background...",
    fetching: "Reading the official history...",
    parsing: "Parsing backup & resolving item catalog...",
    importing: "Importing pulls...",
    syncing: "Syncing banners...",
    completed: "Completed",
    failed: "Failed",
};

export default function PullOperationProgressBanner({ operation, onDismiss }) {
    if (!operation) {
        return null;
    }

    const isBackup = operation.kind === "backup_import";
    const status = operation.status || "queued";

    // Syncs always track banners; backup imports do when the importer reports them (multi-file imports)
    const bannersList =
        operation.banners && typeof operation.banners === "object"
            ? Object.values(operation.banners)
            : [];

    const warnings = Array.isArray(operation.warnings) ? operation.warnings : [];

    const renderBannerTag = (banner) => {
        let color = "default";
        let icon = <ClockCircleOutlined />;
        if (banner.status === "running") {
            color = "processing";
            icon = <SyncOutlined spin />;
        } else if (banner.status === "completed") {
            color = "success";
            icon = <CheckCircleOutlined />;
        } else if (banner.status === "failed") {
            color = "error";
            icon = <CloseCircleOutlined />;
        } else if (banner.status === "skipped") {
            // Left unchanged on purpose (e.g. a conflict with the official history): the reason is in the tooltip
            color = "warning";
            icon = <WarningOutlined />;
        }

        const extraParts = [];
        if (banner.pages > 0 && banner.status === "running") {
            extraParts.push(`p.${banner.pages}`);
        }
        if (isBackup && banner.total > 0 && banner.status === "running") {
            extraParts.push(`${banner.processed ?? 0}/${banner.total}`);
        }
        if (banner.imported > 0) {
            extraParts.push(`+${banner.imported}`);
        }
        if (banner.updated > 0) {
            extraParts.push(`${banner.updated} updated`);
        }
        if (banner.promoted > 0) {
            extraParts.push(`${banner.promoted} linked`);
        }

        const label =
            extraParts.length > 0
                ? `${banner.name} (${extraParts.join(", ")})`
                : banner.name;

        const tag = (
            <Tag key={banner.gacha_type} color={color} icon={icon} style={{ margin: 0 }}>
                {label}
            </Tag>
        );

        return banner.error ? (
            <Tooltip key={banner.gacha_type} title={banner.error}>
                {tag}
            </Tooltip>
        ) : (
            tag
        );
    };

    return (
        <OperationProgressBanner
            status={status}
            label={operation.label || "Pulls Operation"}
            phase={PHASE_LABELS[operation.phase] || operation.phase}
            percent={operation.percent ?? 0}
            error={operation.error}
            onDismiss={onDismiss}
            tags={
                <>
                    {isBackup ? (
                        <>
                            <Tag color="blue" style={{ margin: 0 }}>
                                {operation.processed ?? 0} / {operation.total ?? 0}
                            </Tag>
                            <Tag color="green" style={{ margin: 0 }}>
                                Imported: {operation.imported ?? 0}
                            </Tag>
                            {(operation.updated ?? 0) > 0 && (
                                <Tag color="geekblue" style={{ margin: 0 }}>
                                    Updated: {operation.updated}
                                </Tag>
                            )}
                            <Tag style={{ margin: 0 }}>
                                Skipped: {operation.skipped ?? 0}
                            </Tag>
                        </>
                    ) : (
                        <>
                            <Tag color="blue" style={{ margin: 0 }}>
                                Banners: {operation.processed ?? 0} / {operation.total ?? 0}
                            </Tag>
                            <Tag color="green" style={{ margin: 0 }}>
                                New: {operation.imported ?? 0}
                            </Tag>
                            {(operation.promoted ?? 0) > 0 && (
                                <Tag color="purple" style={{ margin: 0 }}>
                                    Linked: {operation.promoted}
                                </Tag>
                            )}
                        </>
                    )}

                    {warnings.length > 0 && (
                        <Tooltip title={warnings.slice(0, 5).join(" • ")}>
                            <Tag color="warning" icon={<WarningOutlined />} style={{ margin: 0 }}>
                                {warnings.length} warning{warnings.length > 1 ? "s" : ""}
                            </Tag>
                        </Tooltip>
                    )}
                </>
            }
        >
            {bannersList.length > 0 && (
                <Space size={[6, 6]} wrap>
                    {bannersList.map(renderBannerTag)}
                </Space>
            )}
        </OperationProgressBanner>
    );
}
