import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import DeclarePityModal from "@GamesBundle/components/pulls/DeclarePityModal";
import ManualSPullDrawer from "@GamesBundle/components/pulls/ManualSPullDrawer";
import { PullsRecentBadge, RateUpBadge } from "@GamesBundle/components/pulls/PullsBannerCard";
import { getPityColor } from "@GamesBundle/components/pulls/pityColor";
import PullItemImage, { usePreviewTooltip } from "@GamesBundle/components/pulls/PullItemImage";
import {
    Row,
    Col,
    Card,
    Space,
    Button,
    Table,
    Tag,
    Input,
    Typography,
    Grid,
    Tooltip,
    Dropdown,
    Popconfirm,
    App,
} from "antd";
import {
    SearchOutlined,
    CloseCircleOutlined,
    EllipsisOutlined,
    EditOutlined,
    PlusOutlined,
    UndoOutlined,
    DeleteOutlined,
    WarningOutlined,
    CheckCircleOutlined,
} from "@ant-design/icons";
import React, { useEffect, useRef, useState } from "react";

const { Text } = Typography;
const { useBreakpoint } = Grid;

// Neutral grey of unknown ("filler") pulls
const UNKNOWN_COLOR = "#8c8c8c";
const OPERATION_ACTIVE_HINT = "Not available while an import or sync is running";

function isFiller(record) {
    return record?.origin === "filler";
}

// S rows built from the official S-rank history: their pity and date are not the user's to change
function isOfficial(record) {
    return record?.origin === "official";
}

function hasValue(value) {
    return value !== null && value !== undefined;
}

// Label of free pulls (Endfield Urgent Recruitment), flagged by is_free on the row
const FREE_PULL_LABEL = "Urgent Recruitment";

// Free pull (Endfield Urgent Recruitment): listed with its own pity, but no pull number
function isFreePull(record) {
    return record?.is_free === true;
}

// Bonus entry that is not a pull (Endfield gifts, e.g. "Headhunting Dossier"): its label replaces the rarity
function getBonusLabel(record) {
    const label = record?.bonus_label;
    return typeof label === "string" && label.trim() !== "" ? label : null;
}

/**
 * Banner name with its rerun number ("#N"), as the official game page shows it.
 * The suffix is not repeated when the name already ends with it.
 */
function formatPoolName(name, poolVersion) {
    if (!name || !Number.isInteger(poolVersion) || poolVersion <= 0) {
        return name;
    }
    const suffix = ` #${poolVersion}`;
    return name.endsWith(suffix) ? name : `${name}${suffix}`;
}

// Date part of a "Y-m-d H:i:s" (or ISO) timestamp, with non-breaking hyphens: a narrow cell wraps between two dates only
function formatPoolDate(value) {
    return hasValue(value) && value !== "" ? String(value).split(/[ T]/)[0].replaceAll("-", "\u2011") : null;
}

/** Optional "outcome" of an S on the banners where the S after a missed rate-up is always the rate-up */
const OUTCOMES = {
    win: { mark: "W", color: "green", text: "Win: the featured item, without a guarantee" },
    loss: { mark: "L", color: "red", text: "Loss: not a featured item, so the next one is guaranteed" },
    guarantee: { mark: "G", color: "geekblue", text: "Guarantee: the featured item after a loss" },
};

/**
 * Insertion window of an S row or of the banner open window, as expected by ManualSPullDrawer.
 */
function pickInsertWindow(source) {
    return {
        insert_after: source?.insert_after ?? null,
        insert_before: source?.insert_before ?? null,
        suggested_at: source?.suggested_at ?? null,
        has_room: source?.has_room ?? true,
    };
}

function PullItemThumbnail({ iconUrl, previewUrl, name, borderColor, placeholder, onPreviewOpenChange, isUp = false }) {
    const image = (
        <PullItemImage
            iconUrl={iconUrl}
            previewUrl={previewUrl}
            name={name}
            placeholder={placeholder}
            size={32}
            onPreviewOpenChange={onPreviewOpenChange}
            style={{
                border: `1.5px solid ${borderColor || "rgba(140, 140, 140, 0.3)"}`,
                background: "rgba(0, 0, 0, 0.04)",
                fontSize: 11,
                fontWeight: 700,
                color: borderColor || "inherit",
            }}
        />
    );
    if (!isUp) {
        return image;
    }

    // The badge sits outside the clipped circle and outside the preview trigger: a click on it opens nothing
    return (
        <span style={{ position: "relative", display: "inline-flex", flexShrink: 0 }}>
            {image}
            <Tooltip title="Rate-up">
                <RateUpBadge style={{ cursor: "default" }} />
            </Tooltip>
        </span>
    );
}

// Featured item of a banner: name on hover, artwork on click
function FeaturedItemThumbnail({ item }) {
    const { tooltipProps, onPreviewOpenChange } = usePreviewTooltip();

    return (
        <Tooltip {...tooltipProps} title={item?.name}>
            <span>
                <PullItemThumbnail
                    iconUrl={item?.icon_url}
                    previewUrl={item?.preview_url}
                    name={item?.name ?? ""}
                    borderColor="#fa8c16"
                    onPreviewOpenChange={onPreviewOpenChange}
                />
            </span>
        </Tooltip>
    );
}

/**
 * "⋯" menu of an S row. Confirmations are a controlled Popconfirm anchored on the button,
 * because a Popconfirm inside a menu item would unmount when the menu closes.
 */
function PullRowActions({ record, sLabel, disabled, allowAddEarlier = true, onCorrectPity, onAddEarlier, onRemoveCorrection, onDelete }) {
    // Kind is kept after closing so the Popconfirm text doesn't change during its close animation
    const [confirmKind, setConfirmKind] = useState("remove");
    const [confirmOpen, setConfirmOpen] = useState(false);
    const isManual = record.origin === "manual";

    // An import or sync starting while a confirmation is open cancels it
    useEffect(() => {
        if (disabled) {
            setConfirmOpen(false);
        }
    }, [disabled]);
    const hasCorrection = hasValue(record.declared_pity);

    const menuItems = [{ key: "correct", icon: <EditOutlined />, label: "Correct pity…" }];
    if (allowAddEarlier) {
        menuItems.push({ key: "add", icon: <PlusOutlined />, label: `Add earlier ${sLabel}…` });
    }
    if (hasCorrection && !isManual) {
        menuItems.push({ key: "remove", icon: <UndoOutlined />, label: "Remove correction" });
    }
    if (isManual) {
        menuItems.push({ type: "divider" });
        menuItems.push({ key: "delete", icon: <DeleteOutlined />, label: "Delete", danger: true });
    }

    const handleMenuClick = ({ key, domEvent }) => {
        // Keep the click away from the Popconfirm trigger wrapping the button
        domEvent?.stopPropagation();
        if (key === "correct") {
            onCorrectPity(record);
        } else if (key === "add") {
            onAddEarlier(record);
        } else if (key === "remove" || key === "delete") {
            setConfirmKind(key);
            setConfirmOpen(true);
        }
    };

    const isDelete = confirmKind === "delete";

    if (disabled) {
        return (
            <Tooltip title={OPERATION_ACTIVE_HINT}>
                <Button type="text" size="small" icon={<EllipsisOutlined />} disabled aria-label="Pull actions" />
            </Tooltip>
        );
    }

    return (
        <Popconfirm
            open={confirmOpen}
            onOpenChange={(nextOpen) => {
                // Opening happens only from the menu
                if (!nextOpen) {
                    setConfirmOpen(false);
                }
            }}
            placement="left"
            title={isDelete ? `Delete this manual ${sLabel}?` : "Remove the pity correction?"}
            description={isDelete
                ? "Its unknown pulls are removed too."
                : "The unknown pulls added for it are removed."}
            okText={isDelete ? "Delete" : "Remove"}
            okButtonProps={{ danger: true }}
            onConfirm={() =>
                (isDelete ? onDelete(record) : onRemoveCorrection(record)).finally(() => setConfirmOpen(false))
            }
            onCancel={() => setConfirmOpen(false)}
        >
            <span style={{ display: "inline-block" }}>
                <Dropdown menu={{ items: menuItems, onClick: handleMenuClick }} trigger={["click"]}>
                    <Button type="text" size="small" icon={<EllipsisOutlined />} aria-label="Pull actions" />
                </Dropdown>
            </span>
        </Popconfirm>
    );
}

export default function PullsBannerDetail({
    banner,
    rarityConfig,
    items,
    total,
    page,
    pageSize,
    loading,
    selectedRarities,
    search,
    onToggleRarity,
    onSearchChange,
    onSearchSubmit,
    onResetFilters,
    selectedPool = null,
    onSelectPool,
    onTableChange,
    accountId,
    gameProfileId,
    supportsManualPulls = false,
    operationActive = false,
    onPullsChanged,
}) {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;
    const gap = usePageGap(16);
    const api = useBackendApi();
    const provider = useGameProvider();
    const { message } = App.useApp();
    const officialLabel = provider.officialPullLabel || "official";

    // Targets are kept after closing so that their content doesn't change during the close animation.
    // S row whose pity is being corrected (DeclarePityModal)
    const [declareTarget, setDeclareTarget] = useState(null);
    const [declareOpen, setDeclareOpen] = useState(false);
    // { bannerKey, anchor, window } snapshot for ManualSPullDrawer
    const [manualTarget, setManualTarget] = useState(null);
    const [manualOpen, setManualOpen] = useState(false);
    const listRef = useRef(null);

    const openDeclareModal = (record) => {
        setDeclareTarget(record);
        setDeclareOpen(true);
    };
    const openManualDrawer = (target) => {
        setManualTarget(target);
        setManualOpen(true);
    };

    const sRarity = rarityConfig?.s?.rarity ?? 5;
    const aRarity = rarityConfig?.a?.rarity ?? 4;
    const bRarity = rarityConfig?.b?.rarity ?? 3;
    const sLabel = rarityConfig?.s?.label || "S";
    const aLabel = rarityConfig?.a?.label || "A";
    const sShort = rarityConfig?.s?.short || "S";
    const aShort = rarityConfig?.a?.short || "A";
    const bShort = rarityConfig?.b?.short || "B";
    // A banner may count its own unit (e.g. NTE "Rolls" vs "Arcs"); fallback to the game-wide label
    const pullLabel = banner?.pull_label || rarityConfig?.pull_label || "Pulls";
    const pullSingularLabel = banner?.pull_singular_label || rarityConfig?.pull_singular_label || "Pull";

    const sMaxPity = banner?.s_max_pity || 90;

    const rarityToggles = [
        { rarity: sRarity, label: sShort, color: "#faad14", textColor: "#000" },
        { rarity: aRarity, label: aShort, color: "#b37feb", textColor: "#fff" },
        { rarity: bRarity, label: bShort, color: "#595959", textColor: "#fff" },
    ];
    // Unknown ("filler") pulls are stored with rarity 0; the pill is useless where they can't exist
    if (supportsManualPulls || (banner?.unknown_count ?? 0) > 0 || selectedRarities.includes(0)) {
        rarityToggles.push({
            rarity: 0,
            label: "?",
            color: UNKNOWN_COLOR,
            textColor: "#fff",
            tooltip: "Unknown pulls: placeholders for the missing history",
        });
    }

    // S rows that reset the pity: only they carry has_room (S items without pity, e.g. NTE, don't)
    const isPitySRow = (record) =>
        !isFiller(record) && record.rarity >= sRarity && typeof record.has_room === "boolean";

    const handleRemoveCorrection = (record) =>
        api
            .withErrorHandling()
            .gameProfiles()
            .declarePullPity(accountId, gameProfileId, record.id, null)
            .then(() => {
                message.success("Pity correction removed");
                onPullsChanged?.();
            })
            .catch(() => {});

    const handleDeleteManual = (record) =>
        api
            .withErrorHandling()
            .gameProfiles()
            .deleteManualPull(accountId, gameProfileId, record.id)
            .then(() => {
                message.success(`Manual ${sLabel} deleted`);
                onPullsChanged?.();
            })
            .catch(() => {});

    const hasRollLabels = (items || []).some((item) => "roll_label" in item);

    const getRowColor = (rarity) => {
        if (rarity >= sRarity) return "#d48806";
        if (rarity === aRarity) return "#722ed1";
        return undefined;
    };
    // Bonus entries have no rarity colour, even when they carry a rarity (e.g. a gifted weapon)
    const getRecordColor = (record) => (getBonusLabel(record) ? undefined : getRowColor(record.rarity));

    // Banner of a row: the one of the banners table when there is one (the HoYoverse records only name the group)
    const poolNames = new Map((banner?.pools ?? []).map((pool) => [pool.key, formatPoolName(pool.pool_name, pool.pool_version)]));
    const getPoolName = (record) =>
        poolNames.get(record.pool_key) ?? formatPoolName(record.gacha_name || banner?.name, record.pool_version);

    // On a phone, and next to the banners on a small desktop, the lines under the item replace the other columns
    const compactList = isMobile || (screens.xl && !screens.xxl);
    const renderRowDetails = (record) => (
        <Text type="secondary" style={{ display: "block", fontSize: 12 }}>
            {[
                hasValue(record.pull_number) && `#${record.pull_number}`,
                record.roll_label && (/^\d+$/.test(record.roll_label) ? `Roll ${record.roll_label}` : record.roll_label),
                `${isFiller(record) ? "≈ " : ""}${record.pulled_at.slice(0, 16)}`,
            ].filter(Boolean).join(" · ")}
            {poolNames.size > 0 && !selectedPool && <div>{getPoolName(record)}</div>}
        </Text>
    );
    const renderItem = (thumbnail, record, labels) => (
        <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
            {thumbnail}
            <div style={{ minWidth: 0 }}>
                <Space size={[8, 2]} align="center" wrap>{labels}</Space>
                {compactList && renderRowDetails(record)}
            </div>
        </div>
    );

    const columns = [
        ...(compactList ? [] : [{
            title: "#",
            dataIndex: "pull_number",
            key: "pull_number",
            width: 70,
            render: (num, record) => (num === null || num === undefined ? (
                // Bonus rows (e.g. NTE Points Gift) are listed but are not pulls
                <Text type="secondary">—</Text>
            ) : isFiller(record) ? (
                <Text type="secondary">{num}</Text>
            ) : (
                <Text strong style={{ color: getRecordColor(record) }}>
                    {num}
                </Text>
            )),
        }]),
        // Optional per-row roll outcome (NTE boards: dice value, Points Gift, Slumberland)
        ...(hasRollLabels && !compactList ? [{
            title: "Roll",
            dataIndex: "roll_label",
            key: "roll_label",
            width: 110,
            render: (label) => {
                if (label === "Points Gift") {
                    return <Tag color="purple" style={{ margin: 0 }}>Points Gift</Tag>;
                }
                if (label === "Slumberland") {
                    return <Tag color="geekblue" style={{ margin: 0 }}>Slumberland</Tag>;
                }
                return <Text type="secondary">{label ?? "—"}</Text>;
            },
        }] : []),
        {
            title: "Item",
            dataIndex: "name",
            key: "name",
            render: (name, record) => {
                if (isFiller(record)) {
                    return renderItem(
                        <PullItemThumbnail placeholder="?" borderColor={UNKNOWN_COLOR} />,
                        record,
                        <>
                            <Text italic style={{ color: UNKNOWN_COLOR }}>
                                Unknown pull
                            </Text>
                            <Tag style={{ margin: 0 }}>?</Tag>
                        </>,
                    );
                }

                const bonusLabel = getBonusLabel(record);
                // Bonus entries are styled as a plain row, whatever their rarity
                const isTop = !bonusLabel && record.rarity >= sRarity;
                const isSec = !bonusLabel && record.rarity === aRarity;
                const tagColor = isTop ? "gold" : isSec ? "purple" : "default";
                const rankText = isTop ? sShort : isSec ? aShort : bShort;
                const rowColor = getRecordColor(record);

                return renderItem(
                    <PullItemThumbnail
                        iconUrl={record.icon_url}
                        previewUrl={record.preview_url}
                        name={name}
                        borderColor={rowColor}
                        // Rate-up flag on the image: same place on every row, easy to scan down the list
                        isUp={record.is_up === true}
                    />,
                    record,
                    <>
                        <Text
                            strong={isTop || isSec}
                            style={{
                                color: rowColor,
                                fontSize: isTop ? 15 : 14,
                            }}
                        >
                            {name}
                        </Text>
                        {bonusLabel ? (
                            // The label already is the name of most bonus entries (e.g. "Headhunting Dossier")
                            <Tag color="magenta" style={{ margin: 0 }}>
                                {bonusLabel === name ? "Bonus" : bonusLabel}
                            </Tag>
                        ) : (
                            <Tag color={tagColor} style={{ margin: 0 }}>
                                {rankText}
                            </Tag>
                        )}
                        {OUTCOMES[record.outcome] && (
                            <Tooltip title={OUTCOMES[record.outcome].text}>
                                <Tag color={OUTCOMES[record.outcome].color} style={{ margin: 0, fontWeight: 700 }}>
                                    {OUTCOMES[record.outcome].mark}
                                </Tag>
                            </Tooltip>
                        )}
                        {isFreePull(record) && (
                            <Tooltip title={`Free ${pullSingularLabel.toLowerCase()}`}>
                                <Tag color="green" style={{ margin: 0, fontSize: 11 }}>
                                    {FREE_PULL_LABEL}
                                </Tag>
                            </Tooltip>
                        )}
                        {record.origin === "manual" && (
                            <Tooltip title="Added manually">
                                <Tag color="blue" style={{ margin: 0, fontSize: 11 }}>
                                    manual
                                </Tag>
                            </Tooltip>
                        )}
                        {isOfficial(record) && (
                            <Tooltip title={`From the official ${officialLabel} history: pity and date are exact`}>
                                <Tag color="cyan" style={{ margin: 0, fontSize: 11 }}>
                                    {officialLabel}
                                </Tag>
                            </Tooltip>
                        )}
                        {!isMobile && record.item_type && !(bonusLabel && !record.item_id) && (
                            // A bonus entry without an item (e.g. a dossier) is no operator or weapon
                            <Text type="secondary" style={{ fontSize: 12 }}>
                                ({record.item_type_label ?? record.item_type})
                            </Text>
                        )}
                    </>,
                );
            },
        },
        {
            title: "Pity",
            dataIndex: "pity",
            key: "pity",
            width: isMobile ? 56 : supportsManualPulls ? 120 : 90,
            render: (pity, record) => {
                // No pity value: unknown pulls, bonus rows and rewards that do not reset pity (e.g. S items)
                if (isFiller(record) || pity === null || pity === undefined) {
                    return <Text type="secondary">—</Text>;
                }
                // Bonus entries have no rarity colour
                if (getBonusLabel(record)) {
                    return <Text type="secondary">{pity}</Text>;
                }
                if (record.rarity >= sRarity) {
                    const scheme = getPityColor(pity, sMaxPity, banner?.s_soft_pity);
                    const pityTag = (
                        <Tag
                            style={{
                                backgroundColor: scheme.badgeBg,
                                color: "#fff",
                                borderColor: scheme.border,
                                fontWeight: 700,
                                marginInlineEnd: 0,
                            }}
                        >
                            {pity}
                        </Tag>
                    );
                    const declared = record.declared_pity;
                    if (!hasValue(declared)) {
                        return pityTag;
                    }
                    const recorded = record.recorded_pity ?? 0;
                    const unknown = Math.max(0, declared - recorded);
                    return (
                        <Space size={4} align="center">
                            {pityTag}
                            {isOfficial(record) ? (
                                <Tooltip title={`Official pity ${declared} (${recorded} recorded + ${unknown} unknown)`}>
                                    <CheckCircleOutlined style={{ color: "#13c2c2", fontSize: 12 }} />
                                </Tooltip>
                            ) : (
                                <Tooltip title={`Declared pity ${declared} (${recorded} recorded + ${unknown} unknown)`}>
                                    <EditOutlined style={{ color: "#1677ff", fontSize: 12 }} />
                                </Tooltip>
                            )}
                            {pity !== declared && (
                                <Tooltip title="Recorded pulls exceed the declared pity">
                                    <WarningOutlined style={{ color: "#faad14" }} />
                                </Tooltip>
                            )}
                        </Space>
                    );
                }
                if (record.rarity === aRarity) {
                    return (
                        <Text strong style={{ color: "#722ed1" }}>
                            {pity}
                        </Text>
                    );
                }
                return <Text type="secondary">{pity}</Text>;
            },
        },
        ...(compactList ? [] : [{
            title: "Banner",
            dataIndex: "gacha_name",
            key: "gacha_name",
            responsive: ["md"],
            render: (_, record) => (
                <Text
                    type={isFiller(record) ? "secondary" : undefined}
                    style={{ color: getRecordColor(record) || undefined, opacity: 0.85 }}
                >
                    {getPoolName(record) || "—"}
                </Text>
            ),
        },
        {
            title: "Time",
            dataIndex: "pulled_at",
            key: "pulled_at",
            width: 180,
            render: (text, record) => (isFiller(record) ? (
                <Tooltip title="Estimated date">
                    <Text type="secondary" style={{ fontSize: 13 }}>
                        ≈ {text}
                    </Text>
                </Tooltip>
            ) : (
                <Text style={{ color: getRecordColor(record) || "inherit", fontSize: 13 }}>
                    {text}
                </Text>
            )),
        }]),
        ...(supportsManualPulls ? [{
            title: "",
            key: "actions",
            width: 44,
            align: "center",
            // Official S: no correction, no earlier S before them (the official history lists every S), no deletion
            render: (_, record) => (isPitySRow(record) && !isOfficial(record) ? (
                <PullRowActions
                    record={record}
                    sLabel={sLabel}
                    disabled={operationActive}
                    // No earlier S where the pity resets with each banner (allow_add_s, Endfield only)
                    allowAddEarlier={banner?.allow_add_s !== false}
                    onCorrectPity={openDeclareModal}
                    onAddEarlier={(anchor) => openManualDrawer({
                        bannerKey: banner?.key,
                        anchor,
                        window: pickInsertWindow(anchor),
                    })}
                    onRemoveCorrection={handleRemoveCorrection}
                    onDelete={handleDeleteManual}
                />
            ) : null),
        }] : []),
    ];

    const recentSPulls = banner?.recent_s_pulls || [];

    // Per-banner counters of a group (Endfield, NTE, HoYoverse phases): one row per pool, the same pool may come back as a rerun.
    // The backend sends them oldest first: shown newest first, as long histories (Genshin) reach dozens of phases.
    // The entry without a pool (pulls outside every known banner) aggregates any time, so it always goes last
    const allPoolRows = [...(banner?.pools ?? [])].reverse();
    const poolRows = [
        ...allPoolRows.filter((pool) => hasValue(pool.pool_id)),
        ...allPoolRows.filter((pool) => !hasValue(pool.pool_id)),
    ];
    const poolsHaveSPity = poolRows.some((pool) => hasValue(pool.s_pity));
    const poolsHaveAPity = poolRows.some((pool) => hasValue(pool.a_pity));
    const formatCount = (value) => (typeof value === "number" ? value.toLocaleString() : "—");
    // Banner dates when the backend knows them (irminsul.gg schedules), else the first and last pull
    const formatPeriod = (pool) => {
        const start = formatPoolDate(pool.start_at);
        const end = formatPoolDate(pool.end_at);
        const [from, to] = start && end ? [start, end] : [formatPoolDate(pool.first_pulled_at), formatPoolDate(pool.last_pulled_at)];
        return from && to && from !== to ? `${from} → ${to}` : from || to || "—";
    };
    // Next to the list or on a phone the names need the room: the period and the pity go under them
    const compactPools = !screens.xxl;
    const poolColumns = [
        {
            title: "Banner",
            dataIndex: "pool_name",
            key: "pool_name",
            render: (name, pool) => (
                <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                    {/* Featured (rate-up) items of the banner, with the same icons as the pulls. A click on an icon opens its
                        artwork: neither that click nor those in the preview filter the list */}
                    {pool.featured?.length > 0 && (
                        <Space size={4} align="center" onClick={(event) => event.stopPropagation()}>
                            {pool.featured.map((item, index) => (
                                <FeaturedItemThumbnail key={`${item?.item_id ?? item?.name ?? "item"}-${index}`} item={item} />
                            ))}
                        </Space>
                    )}
                    <div style={{ minWidth: 0 }}>
                        <Text strong>{formatPoolName(name, pool.pool_version) || "—"}</Text>
                        {compactPools && (
                            <Text type="secondary" style={{ display: "block", fontSize: 12 }}>
                                {formatPeriod(pool)}
                                {poolsHaveSPity && <div>{`Pity ${sShort} ${pool.s_pity ?? "—"} · ${aShort} ${pool.a_pity ?? "—"}`}</div>}
                            </Text>
                        )}
                    </div>
                </div>
            ),
        },
        {
            title: pullLabel,
            dataIndex: "total_pulls",
            key: "total_pulls",
            width: isMobile ? 64 : 90,
            render: (value) => <Text style={{ color: "#1677ff" }}>{formatCount(value)}</Text>,
        },
        {
            title: sShort,
            dataIndex: "s_count",
            key: "s_count",
            width: compactPools ? 40 : 60,
            render: (value) => <Text style={{ color: "#fa8c16" }}>{formatCount(value)}</Text>,
        },
        ...(poolsHaveSPity && !compactPools ? [{
            title: `${sShort} Pity`,
            dataIndex: "s_pity",
            key: "s_pity",
            width: 80,
            render: (value) => (hasValue(value)
                ? <Text strong style={{ color: "#fa8c16" }}>{value}</Text>
                : <Text type="secondary">—</Text>),
        }] : []),
        ...(poolsHaveAPity && !compactPools ? [{
            title: `${aShort} Pity`,
            dataIndex: "a_pity",
            key: "a_pity",
            width: 80,
            render: (value) => (hasValue(value)
                ? <Text strong style={{ color: "#722ed1" }}>{value}</Text>
                : <Text type="secondary">—</Text>),
        }] : []),
        ...(compactPools ? [] : [{
            title: "Period",
            key: "period",
            width: 200,
            render: (_, pool) => (
                <Text type="secondary" style={{ fontSize: 13, whiteSpace: "nowrap" }}>{formatPeriod(pool)}</Text>
            ),
        }]),
    ];

    // "Add missing S" goes before the chronologically first S (banner.oldest_s; recent_s_pulls is
    // newest-first and may be capped, so its last element is only a fallback).
    // Without any S the new pull goes in the banner open window (anchor_id = null).
    const oldestS = banner?.oldest_s
        ?? (recentSPulls.length > 0 ? recentSPulls[recentSPulls.length - 1] : null);
    // has_room is irrelevant for the open window (false for an empty banner): a suggested date is enough
    const openWindowUsable = oldestS !== null || hasValue(banner?.open_window?.suggested_at);

    const openAddMissingS = () => {
        openManualDrawer({
            bannerKey: banner?.key,
            anchor: oldestS,
            window: pickInsertWindow(oldestS ?? banner?.open_window),
        });
    };
    // Before an official S nothing is missing: the official history lists every S of the banner
    const oldestSIsOfficial = isOfficial(oldestS);
    const addMissingSHint = operationActive
        ? OPERATION_ACTIVE_HINT
        : oldestSIsOfficial
            ? `The official ${officialLabel} history lists every ${sLabel} of this banner`
            : !openWindowUsable
                ? `No valid date to place a ${sLabel} in this banner`
                : undefined;

    const handlePoolClick = (pool) => {
        // Below the banners on a narrow screen, next to them on a wide one. Before the request: the page puts the scroll
        // position back once the list is loaded
        if (!screens.xl) {
            listRef.current?.scrollIntoView();
        }
        onSelectPool(pool.key === selectedPool?.key
            ? null
            : { key: pool.key, name: formatPoolName(pool.pool_name, pool.pool_version) });
    };

    const closeManualDrawer = () => setManualOpen(false);
    const closeDeclareModal = () => setDeclareOpen(false);

    const stats = [
        { label: `Total ${pullLabel}`, value: (banner?.total_pulls || 0).toLocaleString(), color: "#1677ff" },
        {
            label: `${sLabel} ${pullLabel}`,
            value: (banner?.s_count || 0).toLocaleString(),
            color: "#fa8c16",
            pity: `${banner?.s_pity || 0}/${sMaxPity}`,
            // Banner the pity counters refer to, for groups whose pity resets per banner (Endfield)
            pityOf: banner?.pity_pool_name,
            // Pulls since the last featured S, out of the ones that guarantee it (NTE Arcs)
            featuredPity: hasValue(banner?.featured_pity) && `${banner.featured_pity}/${banner.featured_max_pity}`,
        },
        {
            label: `${aLabel} ${pullLabel}`,
            value: (banner?.a_count || 0).toLocaleString(),
            color: "#722ed1",
            pity: `${banner?.a_pity || 0}/${banner?.a_max_pity || 10}`,
        },
        { label: `Avg ${sLabel} Pity`, value: (banner?.avg_s_pity || 0).toFixed(2), color: "#d48806" },
        { label: `Avg ${aLabel} Pity`, value: (banner?.avg_a_pity || 0).toFixed(2), color: "#531dab" },
    ];

    const summaryCard = (
        <Card styles={{ body: isMobile ? {} : { padding: "16px 20px" } }}>
            <div
                style={{
                    display: "grid",
                    gridTemplateColumns: isMobile ? "repeat(3, 1fr)" : "repeat(auto-fit, minmax(110px, max-content))",
                    gap: isMobile ? "10px 8px" : "12px 28px",
                }}
            >
                {stats.map((stat) => (
                    <div key={stat.label} style={{ minWidth: 0 }}>
                        <Text type="secondary" style={{ display: "block", fontSize: isMobile ? 11 : 13 }}>
                            {stat.label}
                        </Text>
                        <Text strong style={{ color: stat.color, fontSize: isMobile ? 17 : 22 }}>
                            {stat.value}
                        </Text>
                        {stat.pity && (
                            <Text type="secondary" style={{ display: "block", fontSize: isMobile ? 11 : 12 }}>
                                Pity {stat.pity}
                                {stat.pityOf && ` in ${stat.pityOf}`}
                            </Text>
                        )}
                        {stat.featuredPity && (
                            <Tooltip title={`${pullLabel} since the last featured ${sLabel}`}>
                                <Text type="secondary" style={{ display: "block", fontSize: isMobile ? 11 : 12 }}>
                                    Featured {stat.featuredPity}
                                </Text>
                            </Tooltip>
                        )}
                    </div>
                ))}
            </div>

            <div
                style={{
                    display: "flex",
                    justifyContent: "space-between",
                    alignItems: "center",
                    gap: 8,
                    margin: isMobile ? "12px 0 10px" : "16px 0 12px",
                }}
            >
                <Text strong>{`Recent ${sLabel} ${pullLabel} (${recentSPulls.length})`}</Text>
                {/* allow_add_s: false on banners whose pity resets with each banner (Endfield), absent elsewhere */}
                {supportsManualPulls && banner?.allow_add_s !== false && (
                    <Tooltip title={addMissingSHint}>
                        <Button
                            size="small"
                            icon={<PlusOutlined />}
                            disabled={operationActive || oldestSIsOfficial || !openWindowUsable || !banner?.key}
                            onClick={openAddMissingS}
                        >
                            {isMobile ? "Add" : `Add missing ${sLabel}`}
                        </Button>
                    </Tooltip>
                )}
            </div>
            {recentSPulls.length > 0 ? (
                <div
                    style={{
                        display: "flex",
                        // A long history takes dozens of rows on a phone: one row there, scrolled sideways
                        flexWrap: isMobile ? "nowrap" : "wrap",
                        overflowX: isMobile ? "auto" : undefined,
                        gap: isMobile ? 6 : 14,
                        // Room for the badges around the circles, which the scrolled row would cut
                        padding: isMobile ? "6px 6px 4px" : undefined,
                    }}
                >
                    {recentSPulls.map((pull) => (
                        <PullsRecentBadge
                            key={pull.id}
                            pull={pull}
                            maxPity={sMaxPity}
                            softPity={banner?.s_soft_pity}
                            pullSingularLabel={pullSingularLabel}
                        />
                    ))}
                </div>
            ) : (
                <Text type="secondary">{`No ${sLabel} ${pullLabel} found in this banner`}</Text>
            )}
        </Card>
    );

    // Per-banner counters of the group, only when the backend sends them
    const poolsCard = poolRows.length > 0 && (
        <Card
            title={`Banners (${poolRows.length})`}
            styles={{
                header: isMobile ? {} : { padding: "14px 20px" },
                body: { padding: isMobile ? 8 : "18px 20px" },
            }}
        >
            <Table
                size="small"
                columns={poolColumns}
                dataSource={poolRows}
                onRow={(pool) => ({
                    onClick: () => handlePoolClick(pool),
                    style: {
                        cursor: "pointer",
                        background: pool.key === selectedPool?.key ? "rgba(22, 119, 255, 0.1)" : undefined,
                    },
                })}
                pagination={{ pageSize: 10, hideOnSinglePage: true, showSizeChanger: false, size: "small" }}
            />
        </Card>
    );

    // Pulls with rarity pill toggles (B / 3* hidden by default)
    const listCard = (
        <Card
            ref={listRef}
            styles={{
                header: {
                    height: "auto",
                    padding: isMobile ? "10px 12px" : "16px 20px",
                },
                body: {
                    padding: isMobile ? 8 : "20px 24px",
                },
            }}
            title={
                <div
                    style={{
                        display: "flex",
                        justifyContent: "space-between",
                        alignItems: "center",
                        flexWrap: "wrap",
                        gap: 12,
                        width: "100%",
                    }}
                >
                    {/* Rarity Filter Pills (inspired by zzz.rng.moe) */}
                    <Space size={8} wrap>
                        <Text strong style={{ marginRight: 4 }}>
                            Rarity Filter:
                        </Text>
                        {rarityToggles.map((rt) => {
                            const active = selectedRarities.includes(rt.rarity);
                            const pill = (
                                <Button
                                    key={rt.rarity}
                                    size="small"
                                    shape="round"
                                    onClick={() => onToggleRarity(rt.rarity)}
                                    style={{
                                        fontWeight: 700,
                                        minWidth: 42,
                                        backgroundColor: active ? rt.color : "rgba(0, 0, 0, 0.06)",
                                        borderColor: active ? rt.color : "transparent",
                                        color: active ? rt.textColor : "rgba(0, 0, 0, 0.45)",
                                        opacity: active ? 1 : 0.65,
                                    }}
                                >
                                    {rt.label}
                                </Button>
                            );
                            return rt.tooltip ? (
                                <Tooltip key={rt.rarity} title={rt.tooltip}>
                                    {pill}
                                </Tooltip>
                            ) : pill;
                        })}
                        {selectedPool && (
                            <Tag color="blue" closable onClose={() => onSelectPool(null)} style={{ margin: 0, whiteSpace: "normal" }}>
                                {selectedPool.name}
                            </Tag>
                        )}
                    </Space>

                    {/* Search Input */}
                    <Space wrap size="small" style={{ flex: isMobile ? "1 1 100%" : "0 0 auto" }}>
                        <Input
                            placeholder="Search item..."
                            value={search}
                            onChange={(e) => onSearchChange(e.target.value)}
                            onPressEnter={onSearchSubmit}
                            prefix={<SearchOutlined />}
                            allowClear
                            style={{ width: isMobile ? "100%" : 220 }}
                        />
                        <Button type="primary" onClick={onSearchSubmit}>
                            Search
                        </Button>
                        {search && (
                            <Button icon={<CloseCircleOutlined />} onClick={onResetFilters}>
                                Reset
                            </Button>
                        )}
                    </Space>
                </div>
            }
        >
            <Table
                rowKey="id"
                size="small"
                columns={columns}
                dataSource={items}
                loading={loading}
                // Free pulls (Endfield Urgent Recruitment) are muted; every other row gets no extra props
                onRow={(record) => (isFreePull(record) ? { style: { opacity: 0.7 } } : {})}
                onChange={onTableChange}
                pagination={{
                    current: page,
                    pageSize: pageSize,
                    total: total,
                    responsive: true,
                    simple: isMobile,
                    showSizeChanger: !isMobile,
                    pageSizeOptions: [10, 15, 25, 50, 100],
                    showTotal: isMobile
                        ? undefined
                        : (totalCount, range) => `${range[0]}-${range[1]} of ${totalCount} ${pullLabel.toLowerCase()}`,
                    scrollToFirstRowOnChange: false,
                }}
            />
        </Card>
    );

    // Side by side on a wide screen: a click on a banner filters the list next to it
    return (
        <>
            <Row gutter={isMobile ? [0, gap] : [16, 16]}>
                {poolsCard ? (
                    <>
                        <Col span={24}>{summaryCard}</Col>
                        <Col xs={24} xl={10} xxl={9}>{poolsCard}</Col>
                    </>
                ) : (
                    <Col xs={24} xl={10} xxl={9}>{summaryCard}</Col>
                )}
                <Col xs={24} xl={14} xxl={15}>{listCard}</Col>
            </Row>

            {supportsManualPulls && (
                <>
                    <ManualSPullDrawer
                        open={manualOpen && manualTarget !== null}
                        onClose={closeManualDrawer}
                        onSaved={() => {
                            closeManualDrawer();
                            onPullsChanged?.();
                        }}
                        accountId={accountId}
                        gameProfileId={gameProfileId}
                        bannerKey={manualTarget?.bannerKey}
                        anchor={manualTarget?.anchor ?? null}
                        window={manualTarget?.window ?? null}
                        sMaxPity={sMaxPity}
                        rarityConfig={rarityConfig}
                    />
                    <DeclarePityModal
                        open={declareOpen && declareTarget !== null}
                        onClose={closeDeclareModal}
                        onSaved={() => {
                            closeDeclareModal();
                            onPullsChanged?.();
                        }}
                        accountId={accountId}
                        gameProfileId={gameProfileId}
                        pull={declareTarget}
                        sMaxPity={sMaxPity}
                        rarityConfig={rarityConfig}
                    />
                </>
            )}
        </>
    );
}
