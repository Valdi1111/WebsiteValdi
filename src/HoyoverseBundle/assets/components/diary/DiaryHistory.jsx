import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useThemes } from "@CoreBundle/components/theme/ThemeContext";
import { formatPeriod } from "@HoyoverseBundle/components/diary/DiaryMonths";
import { BarChartOutlined } from "@ant-design/icons";
import { Card, Col, Grid, Row, Space, Table, Tag, theme as antdTheme, Typography } from "antd";
import Chart from "chart.js/auto";
import React, { useEffect, useRef, useState } from "react";

const { Text } = Typography;
const { useBreakpoint } = Grid;

/** Colors of the sources, in the order of the parts of a bar: neighbours stay apart also for color-blind readers */
const SOURCE_COLORS = {
    light: ["#257de0", "#f47230", "#00b894", "#f2a600", "#ee7fac"],
    dark: ["#338ced", "#e76624", "#00a888", "#d28e05", "#e24d8b"],
};
const OTHER_COLOR = { light: "#a3a3a3", dark: "#7a7a7a" };

const compactNumber = new Intl.NumberFormat("en", { notation: "compact" });

/**
 * The last 12 months stored for a currency: a bar per month divided by source, and what the currency is worth in pulls
 * next to the pulls made in the same month.
 *
 * @param {{
 *     accountId: string,
 *     gameProfileId: string,
 *     currency: Object,
 *     version: number,
 * }} props `currency`: one of the `currencies` of `diary/meta`. `version`: changes when the months must be read again
 */
export default function DiaryHistory({ accountId, gameProfileId, currency, version }) {
    const api = useBackendApi();
    const isMobile = !useBreakpoint().sm;
    const [mode] = useThemes();
    const { token } = antdTheme.useToken();
    const canvasRef = useRef(null);
    const [history, setHistory] = useState(null);

    useEffect(() => {
        let current = true;
        api
            .withErrorHandling()
            .gameProfiles()
            .getDiaryHistory(accountId, gameProfileId, { currency: currency.value })
            .then((res) => current && setHistory(res.data))
            .catch(() => {});
        return () => {
            current = false;
        };
    }, [api, accountId, gameProfileId, currency.value, version]);

    const textColor = token.colorTextSecondary;
    const gridColor = token.colorSplit;
    const surfaceColor = token.colorBgContainer;

    useEffect(() => {
        if (!canvasRef.current || !history?.months.length) {
            return;
        }

        const { sources, months } = history;
        const chart = new Chart(canvasRef.current.getContext("2d"), {
            type: "bar",
            data: {
                labels: months.map((month) => month.complete ? month.period : `${month.period} *`),
                datasets: sources.map((source, i) => ({
                    label: source,
                    data: months.map((month) => month.amounts[i]),
                    backgroundColor: source === "Other" && i === sources.length - 1 ? OTHER_COLOR[mode] : SOURCE_COLORS[mode][i],
                    // Keeps the parts of a bar apart
                    borderColor: surfaceColor,
                    borderWidth: { top: 1.5 },
                    maxBarThickness: 32,
                })),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: "index",
                    intersect: false,
                },
                plugins: {
                    legend: {
                        position: "top",
                        labels: {
                            usePointStyle: true,
                            boxWidth: 8,
                            boxHeight: 6,
                            color: textColor,
                        },
                    },
                    tooltip: {
                        backgroundColor: "rgba(20, 20, 30, 0.92)",
                        titleColor: "#fff",
                        bodyColor: "#fff",
                        footerColor: "#fff",
                        padding: 10,
                        cornerRadius: 8,
                        filter: (item) => item.raw > 0,
                        callbacks: {
                            title: ([item]) => item && formatPeriod(months[item.dataIndex].period),
                            footer: ([item]) => item && [
                                `Total: ${months[item.dataIndex].total.toLocaleString()}`,
                                ...(months[item.dataIndex].complete ? [] : ["Not complete"]),
                            ],
                        },
                    },
                },
                scales: {
                    x: {
                        stacked: true,
                        ticks: { color: textColor },
                        grid: { display: false },
                    },
                    y: {
                        stacked: true,
                        beginAtZero: true,
                        ticks: { color: textColor, precision: 0, callback: (value) => compactNumber.format(value) },
                        grid: { color: gridColor },
                    },
                },
            },
        });

        return () => chart.destroy();
    }, [history, mode, textColor, gridColor, surfaceColor]);

    if (!history?.months.length) {
        return null;
    }

    const buysPulls = history.months.some((month) => month.pull_equivalent !== null);
    const columns = [
        {
            title: "Month",
            dataIndex: "period",
            render: (period, month) => <Space size={4} wrap>
                <span style={{ whiteSpace: "nowrap" }}>{period}</span>
                {!month.complete && <Tag color="warning" style={{ margin: 0 }}>Not complete</Tag>}
            </Space>,
        },
        { title: "Earned", dataIndex: "total", align: "right", render: (total) => total.toLocaleString() },
        ...(buysPulls ? [{ title: "Pull Equivalent", dataIndex: "pull_equivalent", align: "right", render: (pulls) => pulls.toLocaleString() }] : []),
        { title: "Pulls Made", dataIndex: "pulls", align: "right", render: (pulls) => pulls.toLocaleString() },
    ];

    return <Card
        styles={{
            header: { height: "auto", padding: isMobile ? "12px 12px" : "16px 20px" },
            body: { padding: isMobile ? "12px 8px" : "20px 24px" },
        }}
        title={
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8 }}>
                <Space><BarChartOutlined/><span>{currency.label} by Month</span></Space>
                {!isMobile && <Text type="secondary" style={{ fontSize: 11, fontWeight: "normal" }}>Last 12 months stored</Text>}
            </div>
        }
    >
        <Row gutter={[24, 16]}>
            <Col xs={24} lg={14} xxl={16}>
                {/* As tall as the table on its side. The canvas is out of the flow, or it would hold the height it once had */}
                <div style={{ height: "100%", minHeight: 380, position: "relative" }}>
                    <canvas
                        ref={canvasRef}
                        role="img"
                        aria-label={`${currency.label} earned in each month, by source`}
                        style={{ position: "absolute", inset: 0 }}
                    />
                </div>
            </Col>
            <Col xs={24} lg={10} xxl={8}>
                <Table
                    rowKey="period"
                    size="small"
                    columns={columns}
                    dataSource={history.months.toReversed()}
                    pagination={false}
                />
            </Col>
        </Row>
    </Card>;
}
