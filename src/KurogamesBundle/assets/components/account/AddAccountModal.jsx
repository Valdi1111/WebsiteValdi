import { LockOutlined, LoginOutlined, MailOutlined } from "@ant-design/icons";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { Alert, Button, Form, Input, Modal, Space } from "antd";
import React, { useEffect } from "react";

/**
 * Kuro Games account: email + password login through the launcher SDK, with a GeeTest captcha step when Kuro asks
 * for one. There is no token paste flow: onSubmit and loading are unused (same props as the other providers).
 */
export default function AddAccountModal({
    open,
    onCancel,
    onLoginSuccess,
    reloginAccount = null,
}) {
    const api = useBackendApi();
    const [loginForm] = Form.useForm();

    // Wizard steps: credentials | captcha
    const wizard = useLoginWizard({
        api,
        reloginAccount,
        onLoginSuccess: (account) => onLoginSuccess?.(account),
        onReset: () => loginForm.resetFields(),
    });
    const { step: wizardStep, loginSessionId, loading: wizardLoading, reset: resetWizard } = wizard;

    useEffect(() => {
        if (open) {
            resetWizard();
            // The form store outlives the modal body: set the email of this opening explicitly (re-login prefill)
            loginForm.setFieldsValue({ email: reloginAccount?.email ?? "", password: undefined });
        }
    }, [open, reloginAccount, resetWizard, loginForm]);

    const handleClose = () => {
        resetWizard();
        onCancel();
    };

    const handleLoginStart = (values) => {
        wizard.start({
            email: values.email?.trim(),
            password: values.password,
        });
    };

    const renderLoginWizard = () => {
        if (wizardStep === "captcha" && loginSessionId) {
            return (
                <CaptchaStep
                    frameUrl={api.accounts().getGeetestFrameUrl(loginSessionId)}
                    onSuccess={wizard.submitCaptcha}
                    submitting={wizardLoading}
                    onBack={resetWizard}
                    onCancel={handleClose}
                />
            );
        }

        return (
            <Form
                form={loginForm}
                layout="vertical"
                onFinish={handleLoginStart}
                // A re-login starts from the email of the account; resetFields() restores it
                initialValues={{ email: reloginAccount?.email ?? undefined }}
            >
                <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                    <Alert
                        type="info"
                        showIcon
                        title="Kuro Games Login"
                        description="Your credentials are sent only to Kuro Games' official servers, as the game launcher does. Your password is not stored. Accounts linked only through Google, Apple, Steam or PSN, without a Kuro password, may not work."
                    />

                    <Form.Item
                        label="Email Address"
                        name="email"
                        rules={[
                            { required: true, message: "Please enter your Kuro Games email address" },
                            { type: "email", message: "Please enter a valid email address" },
                        ]}
                    >
                        <Input
                            prefix={<MailOutlined />}
                            placeholder="user@example.com"
                            autoComplete="email"
                        />
                    </Form.Item>

                    <Form.Item
                        label="Password"
                        name="password"
                        rules={[{ required: true, message: "Please enter your password" }]}
                    >
                        <Input.Password
                            prefix={<LockOutlined />}
                            placeholder="Enter your Kuro Games password"
                            autoComplete="current-password"
                        />
                    </Form.Item>

                    <Form.Item style={{ marginBottom: 0, textAlign: "right" }}>
                        <Space>
                            <Button onClick={handleClose} disabled={wizardLoading}>
                                Cancel
                            </Button>
                            <Button type="primary" htmlType="submit" icon={<LoginOutlined />} loading={wizardLoading}>
                                {reloginAccount ? "Re-login" : "Sign In"}
                            </Button>
                        </Space>
                    </Form.Item>
                </Space>
            </Form>
        );
    };

    return (
        <Modal
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Kuro Games Account"}
            open={open}
            width={640}
            onCancel={handleClose}
            footer={null}
            destroyOnHidden
        >
            {renderLoginWizard()}
        </Modal>
    );
}
