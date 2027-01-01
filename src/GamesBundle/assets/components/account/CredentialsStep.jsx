import { LockOutlined, LoginOutlined, MailOutlined, UserOutlined } from "@ant-design/icons";
import { Alert, Button, Form, Input, Space } from "antd";
import React from "react";

/**
 * First step of the login wizard (see useLoginWizard): the email and the password of the provider account.
 *
 * @param {Object} props
 * @param {Object} props.wizard
 * @param {string} props.provider name of the provider in the texts
 * @param {React.ReactNode} props.description where the credentials go and what is stored
 * @param {?Object} props.reloginAccount its email, when the API gives it, is filled in
 * @param {boolean} [props.withUsername] the provider also takes a username: the field is sent as "account"
 * @param {boolean} [props.withPassword] false when the provider sends a code by email instead
 * @param {Function} props.onCancel
 */
export default function CredentialsStep({
    wizard,
    provider,
    description,
    reloginAccount,
    withUsername = false,
    withPassword = true,
    onCancel,
}) {
    const field = withUsername ? "account" : "email";
    const submitLabel = reloginAccount ? "Re-login" : "Sign In";

    const handleFinish = (values) => wizard.start({ ...values, [field]: values[field].trim() });

    return (
        <Form
            // The fields of another account are not kept when the drawer is opened again during its closing animation
            key={reloginAccount?.id ?? "new"}
            layout="vertical"
            onFinish={handleFinish}
            initialValues={{ [field]: wizard.email ?? reloginAccount?.email ?? undefined }}
        >
            <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
                <Alert type="info" showIcon title={`${provider} Login`} description={description} />

                <Form.Item
                    label={withUsername ? "Email or Username" : "Email Address"}
                    name={field}
                    rules={[
                        {
                            required: true,
                            whitespace: true,
                            message: `Please enter your ${provider} ${withUsername ? "email or username" : "email address"}`,
                        },
                        ...(withUsername ? [] : [{
                            type: "email",
                            // A pasted address often has a space around it, which is not sent
                            transform: (value) => value?.trim(),
                            message: "Please enter a valid email address",
                        }]),
                    ]}
                >
                    <Input
                        prefix={withUsername ? <UserOutlined /> : <MailOutlined />}
                        placeholder="user@example.com"
                        autoComplete={withUsername ? "username" : "email"}
                    />
                </Form.Item>

                {withPassword && (
                    <Form.Item
                        label="Password"
                        name="password"
                        rules={[{ required: true, message: "Please enter your password" }]}
                    >
                        <Input.Password
                            prefix={<LockOutlined />}
                            placeholder={`Enter your ${provider} password`}
                            autoComplete="current-password"
                        />
                    </Form.Item>
                )}

                <Form.Item style={{ marginBottom: 0, textAlign: "right" }}>
                    <Space>
                        <Button onClick={onCancel} disabled={wizard.loading}>
                            Cancel
                        </Button>
                        <Button type="primary" htmlType="submit" icon={<LoginOutlined />} loading={wizard.loading}>
                            {withPassword ? submitLabel : "Send Code"}
                        </Button>
                    </Space>
                </Form.Item>
            </Space>
        </Form>
    );
}
