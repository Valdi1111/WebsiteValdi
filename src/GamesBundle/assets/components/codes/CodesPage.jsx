import usePageGap from "@CoreBundle/components/layout/usePageGap";
import PageBody from "@CoreBundle/components/layout/PageBody";
import ProfilePageHeader from "@GamesBundle/components/ProfilePageHeader";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useGameProvider } from "@GamesBundle/components/GameProviderContext";
import CodeHistory from "@GamesBundle/components/codes/CodeHistory";
import CodesToRedeem from "@GamesBundle/components/codes/CodesToRedeem";
import useProfileCodes from "@GamesBundle/components/codes/useProfileCodes";
import { ArrowLeftOutlined, GiftOutlined } from "@ant-design/icons";
import {
    Alert,
    Button,
    Card,
    Col,
    Empty,
    Flex,
    Form,
    Grid,
    Input,
    Row,
    Space,
    Typography,
} from "antd";
import React, { useCallback, useEffect, useState } from "react";
import { useNavigate, useParams, useSearchParams } from "react-router";

const { Text } = Typography;
const { useBreakpoint } = Grid;

// Same rule as the backend, which uppercases and trims the code before checking it
const CODE_PATTERN = /^[A-Z0-9]{4,32}$/;
const CODE_MAX_LENGTH = 32;

const normalizeCode = (value) => (value ?? "").trim().toUpperCase();

/**
 * "Redeem a code" card: one code at a time for the profile's role. The code typed or
 * prefilled from the link is never redeemed until the user presses Redeem.
 *
 * Errors are shown by withErrorHandling (toast); a 409 (session refused by the provider)
 * is also reported to the page, which asks to log in again.
 */
function RedeemCodeCard({ accountId, gameProfileId, initialCode, isMobile, refusedTitle, onRedeemed, onSessionRefused }) {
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
                            : refusedTitle(result.code)}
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

function ProfileCodesPage({ refusedTitle = (code) => `Code ${code} was not redeemed`, sessionRefusedTitle, History }) {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;
    const gap = usePageGap(24);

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
    const refuseSession = useCallback(() => setSessionRefused(true), []);
    const [redeemedCount, setRedeemedCount] = useState(0);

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

    const supportsCodeRedeem = Boolean(profile?.supports_code_redeem);
    const hasCodes = Boolean(profile?.has_codes);
    const profileCodes = useProfileCodes(hasCodes ? profile.id : null, redeemedCount);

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
            setRedeemedCount((count) => count + 1);
        }
    };

    const goBack = () => navigate(provider.basePath);

    if (loadingProfile) {
        return <SpinComponent loading size="large" />;
    }

    if (!profile || (!supportsCodeRedeem && !hasCodes)) {
        return (
            <PageBody>
                <Button icon={<ArrowLeftOutlined />} onClick={goBack}>
                    Back to Accounts
                </Button>
                <Empty
                    style={{ marginTop: "20vh" }}
                    description={profile
                        ? "Code redemption is not available for this profile."
                        : "The game profile could not be loaded."}
                />
            </PageBody>
        );
    }

    const server = profile.region_name || profile.region || profile.server_id;

    return (
        <div style={{ display: "flex", flexDirection: "column", height: "100%", width: "100%", overflow: "hidden" }}>
            <ProfilePageHeader
                breadcrumb={[
                    { title: <a onClick={goBack}>{provider.label}</a> },
                    { title: `Account #${accountId}` },
                    { title: `${profile.nickname || "Profile"} (${profile.game_name || ""})` },
                    { title: "Redeem Codes" },
                ]}
                title="Redeem Codes"
                subtitle={`${profile.nickname || "Profile"} · UID: ${profile.game_uid}${server ? ` · ${server}` : ""}`}
                onBack={goBack}
            />

            <PageBody>
                <Flex vertical gap={gap}>
                    {sessionRefused && (
                        <Alert
                            type="error"
                            showIcon
                            title={sessionRefusedTitle}
                            description="Log in again from the accounts list, then come back to redeem the code."
                            action={
                                <Button size="small" onClick={goBack}>
                                    Accounts
                                </Button>
                            }
                        />
                    )}

                    <Row gutter={[gap, gap]}>
                        <Col xs={24} xl={12}>
                            <Flex vertical gap={gap}>
                                {supportsCodeRedeem && (
                                    <RedeemCodeCard
                                        accountId={accountId}
                                        gameProfileId={gameProfileId}
                                        initialCode={initialCode}
                                        isMobile={isMobile}
                                        refusedTitle={refusedTitle}
                                        onRedeemed={handleRedeemed}
                                        onSessionRefused={refuseSession}
                                    />
                                )}
                                {hasCodes && <CodesToRedeem {...profileCodes} />}
                            </Flex>
                        </Col>
                        <Col xs={24} xl={12}>
                            {hasCodes && !profileCodes.failed && <CodeHistory {...profileCodes} />}
                            {History && (
                                <History
                                    accountId={accountId}
                                    gameProfileId={gameProfileId}
                                    redeemedCount={redeemedCount}
                                    isMobile={isMobile}
                                    onSessionRefused={refuseSession}
                                />
                            )}
                        </Col>
                    </Row>
                </Flex>
            </PageBody>
        </div>
    );
}

/**
 * Page of the redeem codes of a game profile, the same for every provider (ProviderScope):
 * - the form, for the profiles with `supports_code_redeem`. The API of the provider answers POST .../codes/redeem with
 *   {status, code, message}: the status "redeemed", or any other one with the reason in the message;
 * - the codes to redeem by hand and the history, for the profiles with `has_codes`.
 *
 * `?code=XXXX` prefills the input (same link format as the official pages) without redeeming.
 *
 * @param {Object} props the `codesPage` of the provider descriptor
 * @param {(code: string) => string} [props.refusedTitle] what is said of a code that was not redeemed
 * @param {string} [props.sessionRefusedTitle] for a provider that answers 409 when the account has to log in again
 * @param {React.ComponentType<{accountId: string, gameProfileId: string, redeemedCount: number, isMobile: boolean, onSessionRefused: () => void}>} [props.History]
 *     the codes that the role has redeemed, for a provider that knows them, without `has_codes`; it reads them again when
 *     `redeemedCount` changes
 */
export default function CodesPage(props) {
    const { accountId, gameProfileId } = useParams();

    // The history of the browser can go from the codes of a profile to the ones of another: nothing of the first may stay
    return <ProfileCodesPage key={`${accountId}-${gameProfileId}`} {...props} />;
}
