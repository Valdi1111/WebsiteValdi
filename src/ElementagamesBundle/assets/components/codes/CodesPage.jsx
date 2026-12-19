import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import { ArrowLeftOutlined, GiftOutlined, ReloadOutlined } from "@ant-design/icons";
import {
    Alert,
    Breadcrumb,
    Button,
    Card,
    Empty,
    Form,
    Grid,
    Input,
    Space,
    Spin,
    Table,
    Tooltip,
    Typography,
} from "antd";
import { DateTime } from "luxon";
import React, { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate, useParams, useSearchParams } from "react-router";

const { Title, Text } = Typography;
const { useBreakpoint } = Grid;

// Same rule as the backend, which uppercases and trims the code before checking it
const CODE_PATTERN = /^[A-Z0-9]{4,32}$/;
const CODE_MAX_LENGTH = 32;

const normalizeCode = (value) => (value ?? "").trim().toUpperCase();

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
 * "Redeem a code" card: one code at a time for the profile's role. The code typed or
 * prefilled from the link is never redeemed until the user presses Redeem.
 *
 * Errors are shown by withErrorHandling (toast); a 409 (session refused by Elementa Games)
 * is also reported to the page, which asks to log in again.
 */
function RedeemCodeCard({ accountId, gameProfileId, initialCode, isMobile, onRedeemed, onSessionRefused }) {
    const api = useBackendApi();
    const [form] = Form.useForm();
    const [redeeming, setRedeeming] = useState(false);
    const [result, setResult] = useState(null);

    // A prefilled code that does not match the pattern shows its error right away
    useEffect(() => {
        if (initialCode) {
            form.validateFields(["code"]).catch(() => {});
        }
    }, [form, initialCode]);

    const handleFinish = ({ code }) => {
        setRedeeming(true);
        setResult(null);
        api
            .withErrorHandling()
            .codes()
            .redeem(accountId, gameProfileId, normalizeCode(code))
            .then((res) => {
                setResult(res.data);
                form.setFieldsValue({ code: "" });
                onRedeemed(res.data);
            })
            .catch((err) => {
                if (err?.response?.status === 409) {
                    onSessionRefused();
                }
            })
            .finally(() => setRedeeming(false));
    };

    const redeemed = result?.status === "redeemed";

    return (
        <Card size={isMobile ? "small" : undefined} title="Redeem a code">
            <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                <Text type="secondary">
                    Codes are redeemed for this role: the rewards arrive in the in-game mail.
                </Text>

                <Form form={form} onFinish={handleFinish} initialValues={{ code: initialCode }}>
                    <div
                        style={{
                            display: "flex",
                            flexWrap: isMobile ? "wrap" : "nowrap",
                            alignItems: "flex-start",
                            gap: 8,
                        }}
                    >
                        <Form.Item
                            name="code"
                            normalize={normalizeCode}
                            validateDebounce={400}
                            rules={[
                                { required: true, message: "Enter a code." },
                                { pattern: CODE_PATTERN, message: "A code has 4 to 32 letters and digits." },
                            ]}
                            style={{ flex: 1, minWidth: isMobile ? "100%" : 0, marginBottom: 0 }}
                        >
                            <Input
                                placeholder="Code"
                                maxLength={CODE_MAX_LENGTH}
                                allowClear
                                autoComplete="off"
                                autoCapitalize="characters"
                                autoCorrect="off"
                                spellCheck={false}
                                disabled={redeeming}
                                style={{ fontFamily: "monospace" }}
                            />
                        </Form.Item>
                        <Button
                            type="primary"
                            htmlType="submit"
                            icon={<GiftOutlined />}
                            loading={redeeming}
                            block={isMobile}
                        >
                            Redeem
                        </Button>
                    </div>
                </Form>

                {result && (
                    <Alert
                        type={redeemed ? "success" : "warning"}
                        showIcon
                        closable={{ onClose: () => setResult(null) }}
                        title={redeemed
                            ? `Code ${result.code} redeemed`
                            : `Code ${result.code} was already redeemed by this role`}
                        description={redeemed ? (
                            <>
                                {result.message && <div>{result.message}</div>}
                                <div>The rewards arrive in the in-game mail.</div>
                            </>
                        ) : (result.message || undefined)}
                    />
                )}
            </Space>
        </Card>
    );
}

/**
 * Silver Palace code redemption page of a game profile (Elementa Games):
 * redeems a code for the role and lists the codes the role already redeemed.
 *
 * The history comes from Elementa Games and also covers codes redeemed from the official
 * page or in game. Its times are shown in the viewer's local time (see RedeemedAt).
 *
 * `?code=XXXX` prefills the input (same link format as the official page) without redeeming.
 */
export default function CodesPage() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { accountId, gameProfileId } = useParams();
    const [searchParams, setSearchParams] = useSearchParams();
    const navigate = useNavigate();
    const api = useBackendApi();
    const provider = useGameProvider();

    // Read once: the link only prefills the first value of the input
    const [initialCode] = useState(() => normalizeCode(searchParams.get("code")));

    const [loadingProfile, setLoadingProfile] = useState(true);
    const [profile, setProfile] = useState(null);
    const [sessionRefused, setSessionRefused] = useState(false);

    const [history, setHistory] = useState({ items: [], total: 0, page: 1, limit: 10 });
    const [loadingHistory, setLoadingHistory] = useState(false);
    const [historyFailed, setHistoryFailed] = useState(false);
    // Only the latest history request updates the table (fast page changes)
    const historyRequestRef = useRef(0);

    useEffect(() => {
        setLoadingProfile(true);
        api
            .withErrorHandling()
            .gameProfiles()
            .getId(accountId, gameProfileId)
            .then((res) => setProfile(res.data))
            .catch(() => setProfile(null))
            .finally(() => setLoadingProfile(false));
    }, [api, accountId, gameProfileId]);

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
                    setSessionRefused(true);
                }
            })
            .finally(() => {
                if (requestId === historyRequestRef.current) {
                    setLoadingHistory(false);
                }
            });
    }, [api, accountId, gameProfileId]);

    const supportsCodeRedeem = Boolean(profile?.supports_code_redeem);

    useEffect(() => {
        if (supportsCodeRedeem) {
            loadHistory(1);
        }
    }, [supportsCodeRedeem, loadHistory]);

    const handleRedeemed = (data) => {
        setSessionRefused(false);
        // The prefilled link has been used: a reload must not offer the same code again
        if (searchParams.has("code")) {
            setSearchParams((prev) => {
                const next = new URLSearchParams(prev);
                next.delete("code");
                return next;
            }, { replace: true });
        }
        if (data?.status === "redeemed") {
            loadHistory(1);
        }
    };

    const goBack = () => navigate(provider.basePath);

    if (loadingProfile) {
        return (
            <div style={{ textAlign: "center", padding: 80 }}>
                <Spin size="large" />
            </div>
        );
    }

    if (!profile || !supportsCodeRedeem) {
        return (
            <div
                style={{
                    display: "flex",
                    flexDirection: "column",
                    height: "100%",
                    width: "100%",
                    padding: isMobile ? 14 : 24,
                    boxSizing: "border-box",
                }}
            >
                <div>
                    <Button icon={<ArrowLeftOutlined />} onClick={goBack}>
                        Back to Accounts
                    </Button>
                </div>
                <div style={{ flex: 1, display: "flex", alignItems: "center", justifyContent: "center" }}>
                    <Empty
                        description={profile
                            ? "Code redemption is not available for this profile."
                            : "The game profile could not be loaded."}
                    />
                </div>
            </div>
        );
    }

    const server = profile.region_name || profile.region || profile.server_id;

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
        <div style={{ display: "flex", flexDirection: "column", height: "100%", width: "100%", overflow: "hidden" }}>
            {/* Header */}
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
                        { title: <a onClick={goBack}>{provider.label}</a> },
                        { title: `Account #${accountId}` },
                        { title: `${profile.nickname || "Profile"} (${profile.game_name || ""})` },
                        { title: "Redeem Codes" },
                    ]}
                />

                <div
                    style={{
                        display: "flex",
                        justifyContent: "space-between",
                        alignItems: "center",
                        gap: isMobile ? 12 : 16,
                    }}
                >
                    <div style={{ minWidth: 0 }}>
                        <Title level={isMobile ? 4 : 3} style={{ margin: 0 }}>Redeem Codes</Title>
                        <Text type="secondary" style={{ fontSize: isMobile ? 12 : 14 }}>
                            {profile.nickname || "Profile"} - UID: {profile.game_uid}
                            {server ? ` | ${server}` : ""}
                        </Text>
                    </div>

                    <Button icon={<ArrowLeftOutlined />} onClick={goBack} style={{ flexShrink: 0 }}>
                        {!isMobile && "Back"}
                    </Button>
                </div>
            </div>

            {/* Scrollable body */}
            <div
                style={{
                    flex: 1,
                    overflowY: "auto",
                    padding: isMobile ? "12px 10px" : 24,
                    width: "100%",
                    boxSizing: "border-box",
                }}
            >
                <Space
                    orientation="vertical"
                    size={isMobile ? "middle" : "large"}
                    style={{ width: "100%", maxWidth: 820, margin: "0 auto", display: "flex" }}
                >
                    {sessionRefused && (
                        <Alert
                            type="error"
                            showIcon
                            title="Elementa Games refused the session of this account"
                            description="Log in again from the accounts list, then come back to redeem the code."
                            action={
                                <Button size="small" onClick={goBack}>
                                    Accounts
                                </Button>
                            }
                        />
                    )}

                    <RedeemCodeCard
                        accountId={accountId}
                        gameProfileId={gameProfileId}
                        initialCode={initialCode}
                        isMobile={isMobile}
                        onRedeemed={handleRedeemed}
                        onSessionRefused={() => setSessionRefused(true)}
                    />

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
                                Times are the game server&apos;s clock.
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
                </Space>
            </div>
        </div>
    );
}
