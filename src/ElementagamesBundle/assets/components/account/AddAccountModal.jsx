import { LockOutlined, LoginOutlined, MailOutlined } from "@ant-design/icons";
import TencentCaptchaFrame from "@ElementagamesBundle/components/account/TencentCaptchaFrame";
import CaptchaStep from "@GamesBundle/components/account/CaptchaStep";
import useLoginWizard from "@GamesBundle/components/account/useLoginWizard";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { Alert, Button, Form, Input, Modal, Space } from "antd";
import React, { useEffect, useRef } from "react";

/**
 * Elementa Games account: email + password login, with a Tencent captcha step when the login server asks for one.
 * There is no token paste: the session can only be opened by a login.
 *
 * onSubmit and loading are part of the shared modal props (see AccountsPage) but unused here: the account is
 * created or updated by the login itself and reported through onLoginSuccess.
 */
export default function AddAccountModal({
    open,
    onCancel,
    onSubmit,
    onLoginSuccess,
    loading,
    reloginAccount = null,
}) {
    const api = useBackendApi();
    const [loginForm] = Form.useForm();
    // Email of the login in progress: typed again into the form when a refused captcha retry sends the user back
    const lastEmailRef = useRef(null);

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
            lastEmailRef.current = null;
            resetWizard();
        }
    }, [open, reloginAccount, resetWizard]);

    // Declared after the reset above, which clears the form: prefill the email again on every credentials step
    useEffect(() => {
        const email = lastEmailRef.current || reloginAccount?.email;
        if (open && wizardStep === "credentials" && email) {
            loginForm.setFieldsValue({ email });
        }
    }, [open, reloginAccount, loginForm, wizardStep]);

    const handleClose = () => {
        resetWizard();
        onCancel();
    };

    const handleLoginStart = (values) => {
        lastEmailRef.current = values.email?.trim() || null;
        wizard.start({
            email: values.email?.trim(),
            password: values.password,
        });
    };

    // The server ends the pending login on any refusal of the retry (wrong password, expired login...) except an
    // outage (502): go back to the credentials instead of offering a captcha for a login that no longer exists
    const handleCaptchaSolved = (captchaPayload) => {
        if (!loginSessionId) {
            return;
        }
        wizard.run(
            api.withErrorHandling().accounts().loginCaptcha({
                login_session_id: loginSessionId,
                captcha: captchaPayload,
            }).catch((error) => {
                if (error?.response && error.response.status !== 502) {
                    resetWizard();
                }
                throw error;
            })
        );
    };

    const renderContent = () => {
        if (wizardStep === "captcha" && loginSessionId) {
            return (
                <CaptchaStep
                    FrameComponent={TencentCaptchaFrame}
                    frameUrl={api.accounts().getCaptchaFrameUrl(loginSessionId)}
                    onSuccess={handleCaptchaSolved}
                    submitting={wizardLoading}
                    onBack={resetWizard}
                    onCancel={handleClose}
                />
            );
        }

        return (
            <Form form={loginForm} layout="vertical" onFinish={handleLoginStart}>
                <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                    <Alert
                        type="info"
                        showIcon
                        title="Direct Elementa Games Login"
                        description={
                            <>
                                Your credentials are sent directly to Elementa's login server (login.elementagames.com)
                                to open a session; your password is never stored. The first sign-in from this site
                                usually asks for a captcha, later re-logins of the same account normally do not.
                                Accounts created with Google, Apple or Facebook need a password set in the Elementa
                                User Center (usercenter.elementagames.com) first.
                            </>
                        }
                    />

                    <Form.Item
                        label="Email Address"
                        name="email"
                        rules={[
                            { required: true, message: "Please enter your Elementa Games email address" },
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
                            placeholder="Enter your Elementa Games password"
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
            title={reloginAccount ? `Re-login Account #${reloginAccount.id}` : "Add Elementa Games Account"}
            open={open}
            width={640}
            onCancel={handleClose}
            footer={null}
            destroyOnHidden
        >
            {renderContent()}
        </Modal>
    );
}
