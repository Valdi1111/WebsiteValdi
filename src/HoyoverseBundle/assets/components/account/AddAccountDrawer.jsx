import FormDrawer from "@GamesBundle/components/FormDrawer";
import {
    CheckCircleOutlined,
    CloseCircleOutlined,
    KeyOutlined,
    LoginOutlined,
} from "@ant-design/icons";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import CredentialsStep from "@GamesBundle/components/account/CredentialsStep";
import EmailCodeStep from "@GamesBundle/components/account/EmailCodeStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { Alert, Button, Descriptions, Form, Input, Space, Tabs, Tag } from "antd";
import React, { useEffect, useMemo, useState } from "react";

export default function AddAccountDrawer({
    open,
    onCancel,
    onSubmit,
    onLoginSuccess,
    loading,
    reloginAccount = null,
}) {
    const api = useBackendApi();
    const [cookieForm] = Form.useForm();

    const [activeTab, setActiveTab] = useState("login");

    const rawCookie = Form.useWatch("cookie", cookieForm);

    const wizard = useLoginWizard({
        api,
        reloginAccount,
        onLoginSuccess: (account) => {
            cookieForm.resetFields();
            onLoginSuccess?.(account);
        },
    });
    const { step: wizardStep, loginSessionId, reset: resetWizard } = wizard;

    useEffect(() => {
        if (open) {
            setActiveTab("login");
            resetWizard();
            cookieForm.resetFields();
        }
    }, [open, reloginAccount, resetWizard, cookieForm]);

    const parsedTokens = useMemo(() => {
        if (!rawCookie || typeof rawCookie !== "string") {
            return { tokens: {}, isValid: false, canRedeemCodes: false, canAutoRenew: false };
        }

        const tokens = {};
        for (const pair of rawCookie.split(";")) {
            const index = pair.indexOf("=");
            if (index > -1) {
                const key = pair.slice(0, index).trim();
                const value = decodeURIComponent(pair.slice(index + 1).trim());
                if (key) {
                    tokens[key] = value;
                }
            }
        }

        const isValid = Boolean(tokens.ltoken_v2 && tokens.ltuid_v2 && tokens.ltmid_v2);
        const canRedeemCodes = Boolean(tokens.cookie_token_v2 && tokens.account_mid_v2 && tokens.account_id_v2);
        const canAutoRenew = Boolean(tokens.stoken_v2);

        return { tokens, isValid, canRedeemCodes, canAutoRenew };
    }, [rawCookie]);

    const handleClose = () => {
        resetWizard();
        cookieForm.resetFields();
        onCancel();
    };

    const handleCookieFinish = (values) => {
        const payload = reloginAccount
            ? { ...values, account_id: reloginAccount.id }
            : values;
        onSubmit(payload, () => cookieForm.resetFields());
    };

    const renderLoginTab = () => {
        if (wizardStep === "captcha" && loginSessionId) {
            return (
                <CaptchaStep
                    frameUrl={api.accounts().getGeetestFrameUrl(loginSessionId)}
                    onSuccess={wizard.submitCaptcha}
                    submitting={wizard.loading}
                    onBack={wizard.back}
                    onCancel={handleClose}
                />
            );
        }

        if (wizardStep === "email_code") {
            return (
                <EmailCodeStep
                    wizard={wizard}
                    description="HoYoverse sent a verification code to the email address of your account, to authorize this device. Enter it below to sign in."
                    onCancel={handleClose}
                />
            );
        }

        return (
            <CredentialsStep
                wizard={wizard}
                provider="HoYoverse"
                description="Your credentials are encrypted and sent only to the login server of HoYoverse, and your password is never stored. This login also enables the automatic renewal of the session and the redemption of codes. Accounts created with Google, Apple or PSN need a password set in the HoYoverse Account Center first, or the 'Paste Cookie' tab."
                reloginAccount={reloginAccount}
                withUsername
                onCancel={handleClose}
            />
        );
    };

    const renderPasteCookieTab = () => (
        <Form form={cookieForm} layout="vertical" onFinish={handleCookieFinish}>
            <Form.Item
                label="HoYoverse / HoYoLAB Cookie"
                name="cookie"
                extra="Paste the full cookie header containing at least ltoken_v2, ltuid_v2, and ltmid_v2."
                rules={[{ required: true, message: "Cookie is required" }]}
            >
                <Input.TextArea rows={4} placeholder="ltoken_v2=...; ltuid_v2=...; ltmid_v2=...;" />
            </Form.Item>

            {rawCookie && (
                <div style={{ marginBottom: 20 }}>
                    <Descriptions
                        title={
                            <Space size={6}>
                                <KeyOutlined />
                                <span>Extracted Tokens</span>
                            </Space>
                        }
                        size="small"
                        column={1}
                        bordered
                    >
                        <Descriptions.Item label={<strong>Required (Account Access)</strong>}>
                            <Space wrap>
                                <Tag color={parsedTokens.tokens.ltoken_v2 ? "success" : "error"} icon={parsedTokens.tokens.ltoken_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    ltoken_v2
                                </Tag>
                                <Tag color={parsedTokens.tokens.ltuid_v2 ? "success" : "error"} icon={parsedTokens.tokens.ltuid_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    ltuid_v2
                                </Tag>
                                <Tag color={parsedTokens.tokens.ltmid_v2 ? "success" : "error"} icon={parsedTokens.tokens.ltmid_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    ltmid_v2
                                </Tag>
                            </Space>
                        </Descriptions.Item>

                        <Descriptions.Item label={<strong>Auto Renewal Tokens</strong>}>
                            <Space wrap>
                                <Tag color={parsedTokens.tokens.stoken_v2 ? "success" : "default"} icon={parsedTokens.tokens.stoken_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    stoken_v2
                                </Tag>
                            </Space>
                        </Descriptions.Item>

                        <Descriptions.Item label={<strong>Code Redemption Tokens</strong>}>
                            <Space wrap>
                                <Tag color={parsedTokens.tokens.cookie_token_v2 ? "success" : "default"} icon={parsedTokens.tokens.cookie_token_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    cookie_token_v2
                                </Tag>
                                <Tag color={parsedTokens.tokens.account_mid_v2 ? "success" : "default"} icon={parsedTokens.tokens.account_mid_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    account_mid_v2
                                </Tag>
                                <Tag color={parsedTokens.tokens.account_id_v2 ? "success" : "default"} icon={parsedTokens.tokens.account_id_v2 ? <CheckCircleOutlined /> : <CloseCircleOutlined />}>
                                    account_id_v2
                                </Tag>
                            </Space>
                        </Descriptions.Item>
                    </Descriptions>

                    <div style={{ marginTop: 12, display: "flex", flexDirection: "column", gap: 8 }}>
                        {!parsedTokens.isValid && (
                            <Alert
                                type="error"
                                showIcon
                                title="Invalid Cookie"
                                description="Missing required base credentials (ltoken_v2, ltuid_v2, or ltmid_v2). The account cannot be saved without them."
                            />
                        )}

                        {parsedTokens.isValid && (
                            <>
                                {parsedTokens.canAutoRenew ? (
                                    <Alert
                                        type="success"
                                        showIcon
                                        title="Auto-Renewal Enabled"
                                        description="The 'stoken_v2' token is present. The system will be able to refresh session cookies automatically."
                                    />
                                ) : (
                                    <Alert
                                        type="warning"
                                        showIcon
                                        title="Auto-Renewal Unavailable"
                                        description="Missing 'stoken_v2'. Cookies will not refresh automatically and will expire over time."
                                    />
                                )}

                                {parsedTokens.canRedeemCodes ? (
                                    <Alert
                                        type="success"
                                        showIcon
                                        title="Code Redemption Enabled"
                                        description="All 3 redemption tokens (cookie_token_v2, account_mid_v2, and account_id_v2) are present. New codes are redeemed automatically."
                                    />
                                ) : (
                                    <Alert
                                        type="warning"
                                        showIcon
                                        title="Code Redemption Disabled"
                                        description="Missing one or more redemption tokens (cookie_token_v2, account_mid_v2, account_id_v2). Daily check-in and stamina checks will work, but new codes are only notified."
                                    />
                                )}
                            </>
                        )}
                    </div>
                </div>
            )}

            <Form.Item style={{ marginBottom: 0, textAlign: "right" }}>
                <Space>
                    <Button onClick={handleClose}>Cancel</Button>
                    <Button
                        type="primary"
                        htmlType="submit"
                        loading={loading}
                        disabled={Boolean(rawCookie && !parsedTokens.isValid)}
                    >
                        Save
                    </Button>
                </Space>
            </Form.Item>
        </Form>
    );

    return (
        <FormDrawer
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add HoYoverse Account"}
            open={open}
            onClose={handleClose}
        >
            <Tabs
                activeKey={activeTab}
                onChange={setActiveTab}
                items={[
                    {
                        key: "login",
                        label: (
                            <Space size={6}>
                                <LoginOutlined />
                                <span>Login</span>
                            </Space>
                        ),
                        children: renderLoginTab(),
                    },
                    {
                        key: "cookie",
                        label: (
                            <Space size={6}>
                                <KeyOutlined />
                                <span>Paste Cookie</span>
                            </Space>
                        ),
                        children: renderPasteCookieTab(),
                    },
                ]}
            />
        </FormDrawer>
    );
}
