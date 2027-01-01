import FormDrawer from "@GamesBundle/components/FormDrawer";
import { KeyOutlined, LoginOutlined } from "@ant-design/icons";
import CredentialsStep from "@GamesBundle/components/account/CredentialsStep";
import EmailCodeStep from "@GamesBundle/components/account/EmailCodeStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { Alert, Button, Form, Input, Space, Tabs, Typography } from "antd";
import React, { useEffect, useMemo, useState } from "react";

const { Text } = Typography;

/**
 * Parses the "_websdk_" Local Storage value ({"uid":…,"token":…}) for the live preview.
 */
function parseWebsdk(raw) {
    if (!raw || typeof raw !== "string") {
        return null;
    }
    try {
        const data = JSON.parse(raw.trim());
        const uid = data?.uid !== undefined ? String(data.uid).trim() : "";
        const token = typeof data?.token === "string" ? data.token.trim() : "";
        return /^\d+$/.test(uid) && token.length >= 8 ? { uid, token } : null;
    } catch {
        return null;
    }
}

/**
 * Perfect World account: email + code login (no password, no captcha) or a pasted website token.
 */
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
    const [tokenReloginLoading, setTokenReloginLoading] = useState(false);

    const rawWebsdk = Form.useWatch("websdk", tokenForm);
    const parsedWebsdk = useMemo(() => parseWebsdk(rawWebsdk), [rawWebsdk]);

    const wizard = useLoginWizard({
        api,
        reloginAccount,
        onLoginSuccess: (account) => {
            tokenForm.resetFields();
            onLoginSuccess?.(account);
        },
    });
    const { step: wizardStep, reset: resetWizard } = wizard;

    useEffect(() => {
        if (open) {
            setActiveTab("login");
            resetWizard();
            tokenForm.resetFields();
        }
    }, [open, reloginAccount, resetWizard, tokenForm]);

    const handleClose = () => {
        resetWizard();
        tokenForm.resetFields();
        onCancel();
    };

    const handleTokenFinish = (values) => {
        const payload = { websdk: values.websdk?.trim() };
        if (!reloginAccount) {
            onSubmit(payload, () => tokenForm.resetFields());
            return;
        }

        setTokenReloginLoading(true);
        api.withErrorHandling()
            .accounts()
            .tokenRelogin(reloginAccount.id, payload)
            .then((res) => {
                tokenForm.resetFields();
                onLoginSuccess?.(res.data);
            })
            .catch(() => {})
            .finally(() => setTokenReloginLoading(false));
    };

    const renderLoginTab = () => wizardStep === "email_code" ? (
        <EmailCodeStep
            wizard={wizard}
            description={`Perfect World sent a verification code to ${wizard.email ?? "your email address"}. Enter it below to sign in.`}
            onCancel={handleClose}
        />
    ) : (
        <CredentialsStep
            wizard={wizard}
            provider="Perfect World"
            description="A one-time code is sent to the email address of your Perfect World account. Only the resulting session token is stored (valid for 30 days); no password is used. Accounts created with Google, Steam or PlayStation can use the 'Paste Token' tab."
            reloginAccount={reloginAccount}
            withPassword={false}
            onCancel={handleClose}
        />
    );

    const renderTokenTab = () => (
        <Form form={tokenForm} layout="vertical" onFinish={handleTokenFinish}>
            <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                <Alert
                    type="info"
                    showIcon
                    title="Paste the website token"
                    description={
                        <span>
                            Sign in on the NTE Top-Up Center (nte.perfectworld.com), open DevTools → Application →
                            Local Storage → https://nte.perfectworld.com and copy the value of <Text code>_websdk_</Text>.
                        </span>
                    }
                />

                <Form.Item
                    label="_websdk_ value"
                    name="websdk"
                    rules={[
                        { required: true, message: "Please paste the _websdk_ value" },
                        {
                            validator: (_, value) => (!value || parseWebsdk(value)
                                ? Promise.resolve()
                                : Promise.reject(new Error('Expected {"uid":…,"token":"…"}'))),
                        },
                    ]}
                >
                    <Input.TextArea rows={3} placeholder='{"uid":1234567890,"token":"xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"}' />
                </Form.Item>

                {parsedWebsdk && (
                    <Text type="secondary">Perfect World account UID: {parsedWebsdk.uid}</Text>
                )}

                <Form.Item style={{ marginBottom: 0, textAlign: "right" }}>
                    <Space>
                        <Button onClick={handleClose}>Cancel</Button>
                        <Button
                            type="primary"
                            htmlType="submit"
                            loading={loading || tokenReloginLoading}
                            disabled={Boolean(rawWebsdk && !parsedWebsdk)}
                        >
                            Save
                        </Button>
                    </Space>
                </Form.Item>
            </Space>
        </Form>
    );

    return (
        <FormDrawer
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Perfect World Account"}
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
                        children: renderTokenTab(),
                    },
                ]}
            />
        </FormDrawer>
    );
}
