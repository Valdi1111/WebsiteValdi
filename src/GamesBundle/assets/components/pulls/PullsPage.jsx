import BackupPullImportModal from "@GamesBundle/components/pulls/BackupPullImportModal";
import PullOperationProgressBanner from "@GamesBundle/components/pulls/PullOperationProgressBanner";
import usePullOperationProgress from "@GamesBundle/components/pulls/usePullOperationProgress";
import LastPullsImport from "@GamesBundle/components/pulls/LastPullsImport";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import PullsBannerCard from "@GamesBundle/components/pulls/PullsBannerCard";
import PullsMonthlyChart from "@GamesBundle/components/pulls/PullsMonthlyChart";
import PullsBannerDetail from "@GamesBundle/components/pulls/PullsBannerDetail";
import PullsShareModal from "@GamesBundle/components/pulls/PullsShareModal";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import {
    ArrowLeftOutlined,
    SyncOutlined,
    ReloadOutlined,
    ImportOutlined,
    DownOutlined,
    FileTextOutlined,
    PictureOutlined,
    ShareAltOutlined,
} from "@ant-design/icons";
import {
    Typography,
    Space,
    Button,
    Breadcrumb,
    Row,
    Col,
    Select,
    Dropdown,
    Grid,
    Tooltip,
} from "antd";
import React, { useState, useEffect, useCallback, useRef } from "react";
import { useParams, useNavigate } from "react-router";

const { Title, Text } = Typography;
const { useBreakpoint } = Grid;

export default function PullsPage() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { accountId, gameProfileId } = useParams();
    const navigate = useNavigate();
    const api = useBackendApi();
    const provider = useGameProvider();
    const scrollContainerRef = useRef(null);

    const [loadingOverview, setLoadingOverview] = useState(true);
    const [overview, setOverview] = useState(null);

    // null = Overview landing page, string = selected banner key for detail view
    const [selectedBannerKey, setSelectedBannerKey] = useState(null);

    // Detail view state
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [detailBanner, setDetailBanner] = useState(null);
    const [items, setItems] = useState([]);
    const [total, setTotal] = useState(0);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(15);
    const [selectedRarities, setSelectedRarities] = useState([]);
    const [search, setSearch] = useState("");
    // Row of the "Banners" table the list is filtered by ({ key, name }), null for every pull of the group
    const [selectedPool, setSelectedPool] = useState(null);

    // Key of the open provider-specific importer modal (see provider.pullsExtraImporters)
    const [openExtraImporterKey, setOpenExtraImporterKey] = useState(null);
    const [selectedBackupImporter, setSelectedBackupImporter] = useState(null);
    const [syncingPulls, setSyncingPulls] = useState(false);
    const [shareOpen, setShareOpen] = useState(false);

    const fetchBannerDetail = useCallback(
        (targetBannerKey, targetPage, targetPageSize, targetRarities, targetSearch, targetPool) => {
            if (!targetBannerKey) return;

            const currentScroll = scrollContainerRef.current?.scrollTop;
            setLoadingDetail(true);

            api
                .withErrorHandling()
                .gameProfiles()
                .getPulls(accountId, gameProfileId, {
                    banner: targetBannerKey,
                    page: targetPage,
                    limit: targetPageSize,
                    rarities:
                        targetRarities && targetRarities.length > 0
                            ? targetRarities.join(",")
                            : undefined,
                    search: targetSearch || undefined,
                    // An empty key is a row too: the pulls outside every known banner
                    pool: targetPool?.key,
                })
                .then((res) => {
                    setDetailBanner(res.data.banner || null);
                    setItems(res.data.items || []);
                    setTotal(res.data.total || 0);
                    setPage(res.data.page || targetPage);
                    setPageSize(res.data.limit || targetPageSize);
                })
                .finally(() => {
                    setLoadingDetail(false);
                    if (currentScroll !== undefined && scrollContainerRef.current) {
                        scrollContainerRef.current.scrollTop = currentScroll;
                    }
                });
        },
        [api, accountId, gameProfileId]
    );

    const fetchOperationStatus = useCallback(
        (operationId) =>
            api.gameProfiles().getPullsOperationStatus(accountId, gameProfileId, operationId),
        [api, accountId, gameProfileId]
    );

    const handleRefreshRef = useRef(null);
    const onOperationCompleted = useCallback(() => {
        handleRefreshRef.current?.();
    }, []);

    const {
        activeOperation,
        applyOperationUpdate,
        mergeInitialOperation,
        dismissOperation,
    } = usePullOperationProgress({
        mercureTopic: overview?.mercure_topic,
        profileId: gameProfileId,
        fetchOperationStatus,
        onOperationCompleted,
    });

    const loadOverview = useCallback(() => {
        setLoadingOverview(true);
        api
            .withErrorHandling()
            .gameProfiles()
            .getPullsOverview(accountId, gameProfileId)
            .then((res) => {
                const data = res.data;
                setOverview(data);
                // An import can empty a banner (Silver Palace moves the "unknown" pulls to their real one)
                setSelectedBannerKey((prev) => (data.banners.some((banner) => banner.key === prev) ? prev : null));
                if (data.active_operation) {
                    mergeInitialOperation(data.active_operation);
                }
                if (data.rarity_config) {
                    setSelectedRarities((prev) =>
                        prev.length === 0
                            ? [data.rarity_config.s.rarity, data.rarity_config.a.rarity]
                            : prev
                    );
                }
            })
            .finally(() => setLoadingOverview(false));
    }, [api, accountId, gameProfileId, mergeInitialOperation]);

    useEffect(() => {
        loadOverview();
    }, [loadOverview]);

    const handleRefresh = useCallback(() => {
        loadOverview();
        if (selectedBannerKey) {
            fetchBannerDetail(selectedBannerKey, page, pageSize, selectedRarities, search, selectedPool);
        }
    }, [
        loadOverview,
        selectedBannerKey,
        fetchBannerDetail,
        page,
        pageSize,
        selectedRarities,
        search,
        selectedPool,
    ]);

    handleRefreshRef.current = handleRefresh;

    // Manual pull mutations are not tracked operations (onOperationCompleted never fires for them):
    // refresh through the ref so the latest page and filters are reloaded
    const handlePullsChanged = useCallback(() => {
        handleRefreshRef.current?.();
    }, []);

    const handleSelectBanner = (bannerKey) => {
        const defaultRarities = overview?.rarity_config
            ? [overview.rarity_config.s.rarity, overview.rarity_config.a.rarity]
            : [];
        setSelectedBannerKey(bannerKey);
        // The summary of the overview until the answer: the rows of the previous banner have other keys
        setDetailBanner(null);
        setSelectedRarities(defaultRarities);
        setSearch("");
        setSelectedPool(null);
        setPage(1);
        if (scrollContainerRef.current) {
            scrollContainerRef.current.scrollTop = 0;
        }
        fetchBannerDetail(bannerKey, 1, pageSize, defaultRarities, "");
    };

    const handleToggleRarity = (rarityValue) => {
        const exists = selectedRarities.includes(rarityValue);
        let nextRarities = exists
            ? selectedRarities.filter((r) => r !== rarityValue)
            : [...selectedRarities, rarityValue];

        // Keep at least one rarity selected
        if (nextRarities.length === 0) {
            nextRarities = [rarityValue];
        }

        setSelectedRarities(nextRarities);
        setPage(1);
        fetchBannerDetail(selectedBannerKey, 1, pageSize, nextRarities, search, selectedPool);
    };

    const handleSelectPool = (pool) => {
        setSelectedPool(pool);
        setPage(1);
        fetchBannerDetail(selectedBannerKey, 1, pageSize, selectedRarities, search, pool);
    };

    const handleSearchSubmit = () => {
        setPage(1);
        fetchBannerDetail(selectedBannerKey, 1, pageSize, selectedRarities, search, selectedPool);
    };

    const handleResetFilters = () => {
        const defaultRarities = overview?.rarity_config
            ? [overview.rarity_config.s.rarity, overview.rarity_config.a.rarity]
            : [];
        setSelectedRarities(defaultRarities);
        setSearch("");
        setSelectedPool(null);
        setPage(1);
        fetchBannerDetail(selectedBannerKey, 1, pageSize, defaultRarities, "");
    };

    const handleSyncPulls = () => {
        setSyncingPulls(true);
        api
            .withLoadingMessage({
                key: "sync-pulls-action",
                loadingContent: "Queueing pulls synchronization...",
                successContent: "Pulls synchronization queued in background!",
            })
            .gameProfiles()
            .syncPulls(accountId, gameProfileId)
            .then((res) => {
                if (res?.data?.operation) {
                    applyOperationUpdate(res.data.operation);
                }
            })
            .catch(() => {})
            .finally(() => setSyncingPulls(false));
    };

    if (loadingOverview && !overview) {
        return <SpinComponent loading size="large" />;
    }

    const profile = overview?.profile;
    const supportsManualPulls = Boolean(profile?.supports_manual_pulls);
    // activeOperation stays set after completion until dismissed: only queued/running block mutations
    const operationActive =
        syncingPulls ||
        activeOperation?.status === "queued" ||
        activeOperation?.status === "running";
    const rarityConfig = overview?.rarity_config;
    const banners = overview?.banners || [];
    const availableBackupImporters = overview?.available_backup_importers || [];
    const currentBannerSummary =
        detailBanner || banners.find((b) => b.key === selectedBannerKey) || null;

    // Build unified Import dropdown menu (provider-specific importers + divider + available backup importers)
    const extraImporters = (provider.pullsExtraImporters || [])
        .filter((importer) => !importer.isAvailable || importer.isAvailable(profile));
    const openExtraImporter = extraImporters.find((importer) => importer.key === openExtraImporterKey) || null;
    const importMenuItems = extraImporters.map((importer) => ({
        key: importer.key,
        icon: importer.icon,
        label: importer.label,
        onClick: () => setOpenExtraImporterKey(importer.key),
    }));
    if (extraImporters.length > 0 && availableBackupImporters.length > 0) {
        importMenuItems.push({ type: "divider" });
    }
    availableBackupImporters.forEach((importer) => {
        importMenuItems.push({
            key: `backup:${importer.key}`,
            icon: <FileTextOutlined />,
            label: importer.label,
            onClick: () => setSelectedBackupImporter(importer),
        });
    });

    const exportLink = (label, bannerKey) => (
        <a href={api.gameProfiles().getPullsExportUrl(profile?.id ?? gameProfileId, bannerKey)} download>
            {label}
        </a>
    );
    const shareMenuItems = [
        { key: "image", icon: <PictureOutlined />, label: "Share as image", onClick: () => setShareOpen(true) },
        ...(selectedBannerKey
            ? [{ key: "csv-banner", icon: <FileTextOutlined />, label: exportLink("Export this banner as CSV", selectedBannerKey) }]
            : []),
        { key: "csv", icon: <FileTextOutlined />, label: exportLink("Export all banners as CSV") },
    ];

    const breadcrumbItems = [
        { title: <a onClick={() => navigate(provider.basePath)}>{provider.label}</a> },
        { title: `Account #${accountId}` },
        { title: `${profile?.nickname || "Profile"} (${profile?.game_name || ""})` },
        selectedBannerKey
            ? { title: <a onClick={() => setSelectedBannerKey(null)}>Pulls Tracker</a> }
            : { title: "Pulls Tracker" },
        ...(selectedBannerKey && currentBannerSummary
            ? [{ title: currentBannerSummary.name }]
            : []),
    ];

    return (
        <div
            style={{
                display: "flex",
                flexDirection: "column",
                height: "100%",
                width: "100%",
                overflow: "hidden",
            }}
        >
            {/* Header section */}
            <div
                style={{
                    padding: isMobile ? "12px 14px" : "20px 24px 16px 24px",
                    borderBottom: "1px solid rgba(5, 5, 5, 0.06)",
                    flexShrink: 0,
                }}
            >
                {/* Three lines on a phone, for a path that the Back button and the selector already give */}
                {!isMobile && <Breadcrumb style={{ marginBottom: 12 }} items={breadcrumbItems} />}

                <div
                    style={{
                        display: "flex",
                        justifyContent: "space-between",
                        alignItems: "center",
                        flexWrap: "wrap",
                        gap: isMobile ? 8 : 16,
                    }}
                >
                    {/* On a phone the selector below already names the open banner */}
                    {!(isMobile && selectedBannerKey) && (
                        <div>
                            <Title level={isMobile ? 5 : 3} style={{ margin: 0 }}>
                                {selectedBannerKey && currentBannerSummary
                                    ? currentBannerSummary.name
                                    : isMobile && profile ? `${profile.game_name} pulls` : "Pulls Tracker"}
                            </Title>
                            <Text type="secondary" style={{ fontSize: isMobile ? 12 : 14 }}>
                                {profile?.nickname} · UID: {profile?.game_uid}
                                {profile && <> · <LastPullsImport profile={profile} /></>}
                            </Text>
                        </div>
                    )}

                    {/* Controls bar */}
                    <div
                        style={{
                            display: "flex",
                            alignItems: "center",
                            gap: 8,
                            width: isMobile ? "100%" : "auto",
                            flexWrap: "wrap",
                        }}
                    >
                        {selectedBannerKey && (
                            <Select
                                style={{ width: isMobile ? "100%" : 210 }}
                                value={selectedBannerKey}
                                onChange={(val) => handleSelectBanner(val)}
                                options={banners.map((b) => ({
                                    label: `${b.name} (${b.total_pulls})`,
                                    value: b.key,
                                }))}
                            />
                        )}

                        {profile?.supports_pull_sync && (
                            <Button
                                type="primary"
                                icon={<SyncOutlined spin={syncingPulls} />}
                                loading={syncingPulls}
                                onClick={handleSyncPulls}
                                style={{ backgroundColor: "#faad14", borderColor: "#faad14" }}
                            >
                                {isMobile ? "Sync" : "Sync Pulls"}
                            </Button>
                        )}

                        {importMenuItems.length > 0 && (
                            <Dropdown menu={{ items: importMenuItems }} trigger={["click"]}>
                                <Button icon={<ImportOutlined />}>
                                    <Space size={4}>
                                        Import
                                        <DownOutlined style={{ fontSize: 11 }} />
                                    </Space>
                                </Button>
                            </Dropdown>
                        )}

                        {/* One menu, so that the buttons stay on one row on a phone */}
                        {banners.some((b) => b.total_pulls > 0) && (
                            <Dropdown menu={{ items: shareMenuItems }} trigger={["click"]}>
                                <Button icon={<ShareAltOutlined />} aria-label="Share or export" title="Share or export" />
                            </Dropdown>
                        )}

                        {/* Icon-only, on desktop too. A tap opens the tooltip and runs the action at once */}
                        <Tooltip title="Refresh">
                            <Button
                                icon={<ReloadOutlined />}
                                aria-label="Refresh"
                                loading={loadingOverview || loadingDetail}
                                onClick={handleRefresh}
                            />
                        </Tooltip>

                        {/* Back to the overview from a banner, to the provider page from the overview */}
                        <Button
                            icon={<ArrowLeftOutlined />}
                            aria-label="Back"
                            onClick={() =>
                                selectedBannerKey
                                    ? setSelectedBannerKey(null)
                                    : navigate(provider.basePath)
                            }
                        >
                            {!isMobile && "Back"}
                        </Button>
                    </div>
                </div>
            </div>

            {/* Scrollable Body */}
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
                <PullOperationProgressBanner
                    operation={activeOperation}
                    onDismiss={dismissOperation}
                />

                {selectedBannerKey ? (
                    <PullsBannerDetail
                        banner={currentBannerSummary}
                        rarityConfig={rarityConfig}
                        items={items}
                        total={total}
                        page={page}
                        pageSize={pageSize}
                        loading={loadingDetail}
                        selectedRarities={selectedRarities}
                        search={search}
                        onToggleRarity={handleToggleRarity}
                        onSearchChange={setSearch}
                        onSearchSubmit={handleSearchSubmit}
                        onResetFilters={handleResetFilters}
                        selectedPool={selectedPool}
                        onSelectPool={handleSelectPool}
                        accountId={accountId}
                        gameProfileId={gameProfileId}
                        // allow_manual: false on a banner missing from the configuration of the game, absent elsewhere
                        supportsManualPulls={supportsManualPulls && currentBannerSummary?.allow_manual !== false}
                        operationActive={operationActive}
                        onPullsChanged={handlePullsChanged}
                        onTableChange={(pagination) => {
                            const nextPage =
                                pagination.pageSize !== pageSize ? 1 : pagination.current;
                            setPage(nextPage);
                            setPageSize(pagination.pageSize);
                            fetchBannerDetail(
                                selectedBannerKey,
                                nextPage,
                                pagination.pageSize,
                                selectedRarities,
                                search,
                                selectedPool
                            );
                        }}
                    />
                ) : (
                    <Space
                        orientation="vertical"
                        size={isMobile ? "middle" : "large"}
                        style={{ width: "100%" }}
                    >
                        {/* Banner Cards Grid (inspired by zzz.rng.moe) */}
                        <Row gutter={[16, 16]} align="stretch">
                            {banners.map((banner) => (
                                <Col key={banner.key} xs={24} md={12} xl={8} xxl={6}>
                                    <PullsBannerCard
                                        banner={banner}
                                        rarityConfig={rarityConfig}
                                        onViewDetails={handleSelectBanner}
                                    />
                                </Col>
                            ))}
                        </Row>

                        {/* Monthly Pulls Distribution Chart (inspired by paimon.moe) */}
                        <PullsMonthlyChart
                            monthlyTimeline={overview?.monthly_timeline || []}
                            rarityConfig={rarityConfig}
                        />
                    </Space>
                )}
            </div>

            {/* Provider-specific Import Modal (e.g. PowerShell for HoYoverse); activeOperation lets it follow the import it starts */}
            {openExtraImporter && (
                <openExtraImporter.Modal
                    open
                    onClose={() => setOpenExtraImporterKey(null)}
                    profile={profile}
                    accountId={accountId}
                    profileId={gameProfileId}
                    activeOperation={activeOperation}
                    onImportStarted={(op) => {
                        if (op) {
                            applyOperationUpdate(op);
                        }
                    }}
                />
            )}

            {/* Backup File Import Modal */}
            <BackupPullImportModal
                open={selectedBackupImporter !== null}
                importer={selectedBackupImporter}
                profile={profile}
                activeOperation={activeOperation}
                onUpload={(importerKey, file, sources) =>
                    api
                        .gameProfiles()
                        .importBackupPulls(
                            accountId,
                            profile?.id ?? gameProfileId,
                            importerKey,
                            file,
                            sources
                        )
                }
                onListSources={(importerKey, file) =>
                    api
                        .gameProfiles()
                        .getBackupPullSources(
                            accountId,
                            profile?.id ?? gameProfileId,
                            importerKey,
                            file
                        )
                }
                onClose={() => setSelectedBackupImporter(null)}
                onOperationStarted={(op) => {
                    if (op) {
                        applyOperationUpdate(op);
                    }
                }}
            />

            {/* Shareable image of the pulls (the banner on screen, or all of them) */}
            <PullsShareModal
                open={shareOpen}
                onClose={() => setShareOpen(false)}
                accountId={accountId}
                gameProfileId={profile?.id ?? gameProfileId}
                banners={banners}
                initialBannerKey={selectedBannerKey}
                rarityConfig={rarityConfig}
            />
        </div>
    );
}
