import { MailOutlined } from "@ant-design/icons";
import { Alert, Button, Form, Input, Space } from "antd";
import React, { useEffect, useState } from "react";

/** Before this time the providers refuse to send another code (ms) */
const RESEND_AFTER = 60000;

function secondsBeforeResend(codeSentAt) {
    return codeSentAt ? Math.max(0, Math.ceil((codeSentAt + RESEND_AFTER - Date.now()) / 1000)) : 0;
}

/**
 * Email code step of the login wizard (see useLoginWizard): the code the provider sent, and a button for another one.
 *
 * @param {{ wizard: Object, description: string, onCancel: Function }} props
 */
export default function EmailCodeStep({ wizard, description, onCancel }) {
    const { codeSentAt, loading } = wizard;
    const [cooldown, setCooldown] = useState(() => secondsBeforeResend(codeSentAt));

    useEffect(() => {
        setCooldown(secondsBeforeResend(codeSentAt));
        const timer = setInterval(() => setCooldown(secondsBeforeResend(codeSentAt)), 1000);

        return () => clearInterval(timer);
    }, [codeSentAt]);

    return (
        <Form layout="vertical" onFinish={({ code }) => wizard.verifyCode(code.trim())}>
            <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                <Alert type="info" showIcon title="Check your email" description={description} />

                <Form.Item
                    label="Verification Code"
                    name="code"
                    rules={[{ required: true, whitespace: true, message: "Please enter the verification code" }]}
                >
                    <Input
                        prefix={<MailOutlined />}
                        placeholder="Enter the verification code"
                        maxLength={10}
                        autoComplete="one-time-code"
                    />
                </Form.Item>

                <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 8 }}>
                    <Button onClick={wizard.resendCode} disabled={loading || cooldown > 0}>
                        {cooldown > 0 ? `Resend Code (${cooldown}s)` : "Resend Code"}
                    </Button>

                    <Space wrap>
                        <Button onClick={wizard.back} disabled={loading}>
                            Back
                        </Button>
                        <Button onClick={onCancel} disabled={loading}>
                            Cancel
                        </Button>
                        <Button type="primary" htmlType="submit" loading={loading}>
                            Verify & Sign In
                        </Button>
                    </Space>
                </div>
            </Space>
        </Form>
    );
}
