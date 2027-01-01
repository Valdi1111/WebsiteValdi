import FormDrawer from "@GamesBundle/components/FormDrawer";
import {
    CheckCircleOutlined,
    CloseCircleOutlined,
    KeyOutlined,
    LoginOutlined,
} from "@ant-design/icons";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import CredentialsStep from "@GamesBundle/components/account/CredentialsStep";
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
    const [tokenForm] = Form.useForm();

    const [activeTab, setActiveTab] = useState("login");

    const rawInput = Form.useWatch("account_token", tokenForm);

    const wizard = useLoginWizard({
        api,
        reloginAccount,
        onLoginSuccess: (account) => {
            tokenForm.resetFields();
            onLoginSuccess?.(account);
        },
    });
    const { step: wizardStep, loginSessionId, reset: resetWizard } = wizard;

    useEffect(() => {
        if (open) {
            setActiveTab("login");
            resetWizard();
            tokenForm.resetFields();
        }
    }, [open, reloginAccount, resetWizard, tokenForm]);

    const parsedToken = useMemo(() => {
        if (!rawInput || typeof rawInput !== "string") {
            return { token: "", isValid: false };
        }

        const trimmed = rawInput.trim();
        const match = trimmed.match(/(?:token|account_token)=([^&;\s]+)/i);
        const extracted = match ? decodeURIComponent(match[1]) : trimmed;

        return {
            token: extracted,
            isValid: extracted.length > 5,
        };
    }, [rawInput]);

    const handleClose = () => {
        resetWizard();
        tokenForm.resetFields();
        onCancel();
    };

    const handleTokenFinish = (values) => {
        const tokenToSubmit = parsedToken.isValid ? parsedToken.token : values.account_token?.trim();
        const payload = reloginAccount
            ? { account_token: tokenToSubmit, account_id: reloginAccount.id }
            : { account_token: tokenToSubmit };
        onSubmit(payload, () => tokenForm.resetFields());
    };

    const renderLoginTab = () => wizardStep === "captcha" && loginSessionId ? (
        <CaptchaStep
            frameUrl={api.accounts().getGeetestFrameUrl(loginSessionId)}
            onSuccess={wizard.submitCaptcha}
            submitting={wizard.loading}
            onBack={wizard.back}
            onCancel={handleClose}
        />
    ) : (
        <CredentialsStep
            wizard={wizard}
            provider="Gryphline"
            description="Your credentials are sent only to the login server of Gryphline (as.gryphline.com), and your password is never stored. Accounts created with Google or Apple need a password set in the Gryphline User Center first, or the 'Paste Token' tab."
            reloginAccount={reloginAccount}
            onCancel={handleClose}
        />
    );

    const renderPasteTokenTab = () => (
        <Form form={tokenForm} layout="vertical" onFinish={handleTokenFinish}>
            <Form.Item
                label="Gryphline / SKPort Account Token"
                name="account_token"
                extra="Paste your Gryphline account_token. You can find it from developer tools when logged in to skport.com or gryphline.com."
                rules={[{ required: true, message: "Account token is required" }]}
            >
                <Input.TextArea rows={4} placeholder="Enter your account_token or login URL containing token=..." />
            </Form.Item>

            {rawInput && (
                <div style={{ marginBottom: 20 }}>
                    <Descriptions
                        title={
                            <Space size={6}>
                                <KeyOutlined />
                                <span>Extracted Credentials</span>
                            </Space>
                        }
                        size="small"
                        column={1}
                        bordered
                    >
                        <Descriptions.Item label={<strong>Required (Account Token)</strong>}>
                            <Space wrap>
                                <Tag
                                    color={parsedToken.isValid ? "success" : "error"}
                                    icon={parsedToken.isValid ? <CheckCircleOutlined /> : <CloseCircleOutlined />}
                                >
                                    account_token {parsedToken.isValid ? `(${parsedToken.token.length} chars)` : ""}
                                </Tag>
                            </Space>
                        </Descriptions.Item>
                    </Descriptions>

                    <div style={{ marginTop: 12 }}>
                        {parsedToken.isValid ? (
                            <Alert
                                type="success"
                                showIcon
                                title="Token Ready"
                                description="The token is saved, then the game profiles are loaded."
                            />
                        ) : (
                            <Alert
                                type="warning"
                                showIcon
                                title="Invalid Token"
                                description="The provided token appears too short or invalid. Please check your credentials."
                            />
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
                        disabled={Boolean(rawInput && !parsedToken.isValid)}
                    >
                        Save
                    </Button>
                </Space>
            </Form.Item>
        </Form>
    );

    return (
        <FormDrawer
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Gryphline Account"}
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
                        key: "token",
                        label: (
                            <Space size={6}>
                                <KeyOutlined />
                                <span>Paste Token</span>
                            </Space>
                        ),
                        children: renderPasteTokenTab(),
                    },
                ]}
            />
        </FormDrawer>
    );
}
