import GeetestCaptchaFrame from "@GamesBundle/components/GeetestCaptchaFrame";
import { Button, Space } from "antd";
import React from "react";

/**
 * Captcha step of the login wizard (see useLoginWizard).
 *
 * Renders the GeeTest frame by default; a provider using another captcha passes its own frame as FrameComponent
 * (same props as GeetestCaptchaFrame: frameUrl, onSuccess, onError, submitting), e.g. the Elementa Games
 * Tencent captcha frame.
 */
export default function CaptchaStep({
    frameUrl,
    onSuccess,
    submitting,
    onBack,
    onCancel,
    FrameComponent = GeetestCaptchaFrame,
}) {
    return (
        <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
            <FrameComponent
                frameUrl={frameUrl}
                onSuccess={onSuccess}
                submitting={submitting}
            />
            <div style={{ textAlign: "right" }}>
                <Space>
                    <Button onClick={onBack} disabled={submitting}>
                        Back to Credentials
                    </Button>
                    <Button onClick={onCancel} disabled={submitting}>
                        Cancel
                    </Button>
                </Space>
            </div>
        </Space>
    );
}
