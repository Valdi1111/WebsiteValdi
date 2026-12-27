import DiaryHistory from "@HoyoverseBundle/components/diary/DiaryHistory";
import DiaryKpiCards from "@HoyoverseBundle/components/diary/DiaryKpiCards";
import DiaryVisualBreakdown from "@HoyoverseBundle/components/diary/DiaryVisualBreakdown";
import DiaryLedgerTable from "@HoyoverseBundle/components/diary/DiaryLedgerTable";
import DiaryMonths from "@HoyoverseBundle/components/diary/DiaryMonths";

import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { Alert, Typography, Space, Button, Breadcrumb, Select, Spin, Empty, Grid } from "antd";
import { ArrowLeftOutlined, CalendarOutlined } from "@ant-design/icons";
import React, { useState, useEffect, useCallback, useRef } from "react";
import { useParams, useNavigate } from "react-router";

const { Title, Text } = Typography;
const { useBreakpoint } = Grid;

/** Time between two reads of the state of the months while one is being synced (ms) */
const SYNC_POLL_INTERVAL = 3000;

/** Why the entries shown are not a whole month, by status of the last sync. A mismatch has its own text */
const INCOMPLETE_REASONS = {
    in_progress: "It was synced before its end: the entries after that sync are missing.",
    running: "Its entries are those of an older sync, until this one ends.",
    failed: "Its entries are those of an older sync: the last one failed.",
};

export default function DiaryPage() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { accountId, gameProfileId } = useParams();
    const navigate = useNavigate();
    const api = useBackendApi();
    const scrollContainerRef = useRef(null);

    const [loadingMeta, setLoadingMeta] = useState(true);
    const [meta, setMeta] = useState(null);

    const [selectedPeriod, setSelectedPeriod] = useState(null);
    const [selectedCurrency, setSelectedCurrency] = useState(null);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [summary, setSummary] = useState(null);

    const [loadingEntries, setLoadingEntries] = useState(false);
    const [items, setItems] = useState([]);
    const [total, setTotal] = useState(0);
    const [filteredAmount, setFilteredAmount] = useState(0);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(15);

    const [selectedAction, setSelectedAction] = useState(null);
    const [selectedDate, setSelectedDate] = useState(null);

    const [startingPeriod, setStartingPeriod] = useState(null);
    // Changes when a sync has replaced the entries of a month
    const [entriesVersion, setEntriesVersion] = useState(0);
    const runningMonthsRef = useRef([]);

    const loadMeta = useCallback((client) => client
        .gameProfiles()
        .getDiaryMeta(accountId, gameProfileId)
        .then((res) => {
            const data = res.data;
            const wasRunning = runningMonthsRef.current;
            runningMonthsRef.current = data.months.filter((month) => month.status === "running").map((month) => `${month.period} ${month.currency}`);
            if (data.months.some((month) => month.status !== "running" && month.status !== "failed" && wasRunning.includes(`${month.period} ${month.currency}`))) {
                setEntriesVersion((version) => version + 1);
            }
            setMeta(data);
            setSelectedPeriod((period) => period ?? data.periods[0] ?? null);
            setSelectedCurrency((currency) => currency ?? data.currencies[0]?.value ?? null);
        }), [accountId, gameProfileId]);

    // Initial metadata fetch
    useEffect(() => {
        setLoadingMeta(true);
        setSelectedPeriod(null);
        setSelectedCurrency(null);
        loadMeta(api.withErrorHandling()).catch(() => {}).finally(() => setLoadingMeta(false));
    }, [api, loadMeta]);

    const syncing = Boolean(meta?.months.some((month) => month.status === "running"));
    useEffect(() => {
        if (!syncing) return;
        // A read that fails is tried again at the next one
        const timer = setInterval(() => loadMeta(api).catch(() => {}), SYNC_POLL_INTERVAL);
        return () => clearInterval(timer);
    }, [api, syncing, loadMeta]);

    const handleSync = (period) => {
        setStartingPeriod(period);
        api
            .withErrorHandling()
            .gameProfiles()
            .syncDiary(accountId, gameProfileId, { period })
            // Also after a refusal: the month is already running, or HoYoLAB has dropped it
            .catch(() => {})
            .then(() => loadMeta(api))
            .catch(() => {})
            .finally(() => setStartingPeriod(null));
    };

    // Fetch summary
    const loadSummary = useCallback(() => {
        if (!selectedPeriod || !selectedCurrency) return;
        setLoadingSummary(true);
        api
            .withErrorHandling()
            .gameProfiles()
            .getDiarySummary(accountId, gameProfileId, {
                period: selectedPeriod,
                currency: selectedCurrency,
            })
            .then((res) => setSummary(res.data))
            .finally(() => setLoadingSummary(false));
    }, [api, accountId, gameProfileId, selectedPeriod, selectedCurrency]);

    // Fetch ledger entries preserving scroll container position
    const fetchEntries = useCallback((targetPage, targetPageSize, targetAction, targetDate) => {
        if (!selectedPeriod || !selectedCurrency) return;

        const currentScroll = scrollContainerRef.current?.scrollTop;
        setLoadingEntries(true);

        api
            .withErrorHandling()
            .gameProfiles()
            .getDiaryEntries(accountId, gameProfileId, {
                period: selectedPeriod,
                currency: selectedCurrency,
                page: targetPage,
                limit: targetPageSize,
                filter: targetAction || undefined,
                date: targetDate || undefined,
            })
            .then((res) => {
                setItems(res.data.items || []);
                setTotal(res.data.total || 0);
                setFilteredAmount(res.data.filtered_amount || 0);
                setPage(res.data.page || targetPage);
                setPageSize(res.data.limit || targetPageSize);
            })
            .finally(() => {
                setLoadingEntries(false);
                if (currentScroll !== undefined && scrollContainerRef.current) {
                    scrollContainerRef.current.scrollTop = currentScroll;
                }
            });
    }, [api, accountId, gameProfileId, selectedPeriod, selectedCurrency]);

    // Reload data ONLY when switching period or currency
    useEffect(() => {
        if (selectedPeriod && selectedCurrency) {
            setSelectedAction(null);
            setSelectedDate(null);
            setPage(1);
            loadSummary();
            fetchEntries(1, pageSize, null, null);
        }
    }, [selectedPeriod, selectedCurrency, entriesVersion]);

    const handleFilterActionChange = (action) => {
        setSelectedAction(action);
        setPage(1);
        fetchEntries(1, pageSize, action, selectedDate);
    };

    const handleFilterDateChange = (date) => {
        setSelectedDate(date);
        setPage(1);
        fetchEntries(1, pageSize, selectedAction, date);
    };

    const handleResetFilters = () => {
        setSelectedAction(null);
        setSelectedDate(null);
        setPage(1);
        fetchEntries(1, pageSize, null, null);
    };

    const currency = meta?.currencies?.find((c) => c.value === selectedCurrency);
    const isPrimaryGacha = currency?.api_type === 1;

    if (loadingMeta) {
        return <SpinComponent loading size="large" />;
    }

    // The state of the month shown: only a month synced to its end, after its end, is complete
    const selectedMonth = meta?.months.find((month) => month.period === selectedPeriod && month.currency === selectedCurrency);

    if (!meta || meta.available_periods.length === 0) {
        return (
            <div style={{ display: "flex", flexDirection: "column", height: "100%", width: "100%", padding: isMobile ? 14 : 24, boxSizing: "border-box" }}>
                <div>
                    <Button icon={<ArrowLeftOutlined />} onClick={() => navigate("/hoyoverse")}>
                        Back to Accounts
                    </Button>
                </div>
                <div style={{ flex: 1, display: "flex", alignItems: "center", justifyContent: "center" }}>
                    <Empty description="This game has no diary."/>
                </div>
            </div>
        );
    }

    return (
        <div style={{ display: "flex", flexDirection: "column", height: "100%", width: "100%", overflow: "hidden" }}>
            {/* Header section with responsive layout and padding */}
            <div
                style={{
                    padding: isMobile ? "12px 14px" : "20px 24px 16px 24px",
                    borderBottom: "1px solid rgba(5, 5, 5, 0.06)",
                    flexShrink: 0,
                }}
            >
                <Breadcrumb
                    style={{ marginBottom: isMobile ? 8 : 12 }}
                    items={[
                        { title: <a onClick={() => navigate("/hoyoverse")}>HoYoverse</a> },
                        { title: `Account #${accountId}` },
                        { title: `${meta.profile.nickname} (${meta.profile.game_name})` },
                        { title: "Diary" },
                    ]}
                />

                <div
                    style={{
                        display: "flex",
                        justifyContent: "space-between",
                        alignItems: "center",
                        flexWrap: "wrap",
                        gap: isMobile ? 12 : 16,
                    }}
                >
                    <div>
                        <Title level={isMobile ? 4 : 3} style={{ margin: 0 }}>Resource Diary</Title>
                        <Text type="secondary" style={{ fontSize: isMobile ? 12 : 14 }}>
                            {meta.profile.nickname} - UID: {meta.profile.game_uid}
                        </Text>
                    </div>

                    {/* Controls container: spans full width on mobile on a single line */}
                    <div
                        style={{
                            display: "flex",
                            alignItems: "center",
                            gap: 8,
                            width: isMobile ? "100%" : "auto",
                            flexWrap: "nowrap",
                        }}
                    >
                        {meta.periods.length > 0 && <>
                            <Select
                                style={{ flex: isMobile ? 1 : undefined, width: isMobile ? "auto" : 140, minWidth: 0 }}
                                value={selectedPeriod}
                                onChange={setSelectedPeriod}
                                prefix={<CalendarOutlined />}
                                options={meta.periods.map((p) => ({ label: p, value: p }))}
                            />
                            <Select
                                style={{ flex: isMobile ? 1 : undefined, width: isMobile ? "auto" : 170, minWidth: 0 }}
                                value={selectedCurrency}
                                onChange={setSelectedCurrency}
                                options={meta.currencies.map((c) => ({ label: c.label, value: c.value }))}
                            />
                        </>}
                        <Button
                            icon={<ArrowLeftOutlined />}
                            onClick={() => navigate("/hoyoverse")}
                            style={{ flexShrink: 0 }}
                        >
                            {!isMobile && "Back"}
                        </Button>
                    </div>
                </div>
            </div>

            {/* Scrollable body content with reduced margins on mobile */}
            <div
                ref={scrollContainerRef}
                style={{
                    flex: 1,
                    overflowY: "auto",
                    padding: isMobile ? "12px 10px" : 24,
                    width: "100%",
                    boxSizing: "border-box",
                }}
            >
                <div style={{ marginBottom: isMobile ? 16 : 24 }}>
                    <DiaryMonths meta={meta} startingPeriod={startingPeriod} onSync={handleSync}/>
                </div>
                {meta.periods.length === 0 ? (
                    <Empty style={{ padding: 40 }} description="No diary data recorded yet for this profile. Sync a month here above, or enable 'Sync Diary Logs' in the profile settings."/>
                ) : loadingSummary && !summary ? (
                    <div style={{ textAlign: "center", padding: 40 }}>
                        <Spin size="large" />
                    </div>
                ) : summary ? (
                    <Spin spinning={loadingSummary}>
                        <Space orientation="vertical" size={isMobile ? "middle" : "large"} style={{ width: "100%" }}>
                            {selectedMonth && !selectedMonth.complete && <Alert
                                type={selectedMonth.status === "in_progress" ? "info" : "warning"}
                                showIcon
                                title="This month is not complete"
                                description={INCOMPLETE_REASONS[selectedMonth.status] ?? selectedMonth.error}
                            />}
                            <DiaryKpiCards summary={summary} isPrimaryGacha={isPrimaryGacha} />

                            <DiaryHistory accountId={accountId} gameProfileId={gameProfileId} currency={currency} version={entriesVersion}/>

                            <DiaryVisualBreakdown
                                summary={summary}
                                selectedAction={selectedAction}
                                selectedDate={selectedDate}
                                onToggleActionFilter={(act) => handleFilterActionChange(selectedAction === act ? null : act)}
                                onToggleDateFilter={(d) => handleFilterDateChange(selectedDate === d ? null : d)}
                            />

                            <DiaryLedgerTable
                                items={items}
                                total={total}
                                filteredAmount={filteredAmount}
                                currentTotal={summary.current_total}
                                page={page}
                                pageSize={pageSize}
                                loading={loadingEntries}
                                selectedAction={selectedAction}
                                selectedDate={selectedDate}
                                breakdown={summary.breakdown}
                                onFilterActionChange={handleFilterActionChange}
                                onFilterDateChange={handleFilterDateChange}
                                onResetFilters={handleResetFilters}
                                onTableChange={(pagination) => {
                                    const nextPage = pagination.pageSize !== pageSize ? 1 : pagination.current;
                                    setPage(nextPage);
                                    setPageSize(pagination.pageSize);
                                    fetchEntries(nextPage, pagination.pageSize, selectedAction, selectedDate);
                                }}
                            />
                        </Space>
                    </Spin>
                ) : null}
            </div>
        </div>
    );
}
