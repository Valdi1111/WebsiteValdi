import { ReloadOutlined, SafetyCertificateOutlined } from "@ant-design/icons";
import { Alert, Button, Space, Spin } from "antd";
import React, { useEffect, useRef, useState } from "react";

// The frame page posts TCAPTCHA_READY or TCAPTCHA_ERROR; an error answer of the frame URL (e.g. an expired login)
// posts nothing, so the spinner gives way to an error after this delay
const LOAD_TIMEOUT_MS = 20000;

/**
 * Tencent captcha of the Elementa Games login, rendered by the backend captcha frame page in a same-origin iframe.
 *
 * Same props and UX as GeetestCaptchaFrame (plug it into CaptchaStep with FrameComponent). The frame page talks
 * to this component with window.postMessage:
 * - TCAPTCHA_READY: the widget is shown;
 * - TCAPTCHA_SUCCESS { ticket, randstr }: solved, forwarded to onSuccess;
 * - TCAPTCHA_CLOSE: the user closed the widget;
 * - TCAPTCHA_ERROR { message }: the widget failed, the message is shown here and forwarded to onError.
 * Posting TCAPTCHA_OPEN to the frame shows the widget again.
 *
 * A solved ticket is single use: when the server rejects it or asks for a new captcha on the same login session,
 * the step stays open and "Show Captcha / Retry" opens the widget again for a new ticket.
 */
export default function TencentCaptchaFrame({
    frameUrl,
    onSuccess,
    onError,
    submitting = false,
}) {
    const iframeRef = useRef(null);
    const [frameReady, setFrameReady] = useState(false);
    const [closedOrErrored, setClosedOrErrored] = useState(false);
    // A ticket was sent: once its verification ends without leaving the step, the widget must be shown again
    const [solved, setSolved] = useState(false);
    const [errorMessage, setErrorMessage] = useState(null);
    const [iframeKey, setIframeKey] = useState(0);

    useEffect(() => {
        setFrameReady(false);
        setClosedOrErrored(false);
        setSolved(false);
        setErrorMessage(null);
    }, [frameUrl, iframeKey]);

    useEffect(() => {
        if (frameReady || closedOrErrored) {
            return undefined;
        }
        const timer = setTimeout(() => {
            setClosedOrErrored(true);
            setErrorMessage("The security challenge did not load. Reload it; if the login has expired, go back and sign in again.");
        }, LOAD_TIMEOUT_MS);
        return () => clearTimeout(timer);
    }, [frameReady, closedOrErrored, frameUrl, iframeKey]);

    useEffect(() => {
        const handleMessage = (event) => {
            if (event.origin !== window.location.origin) {
                return;
            }
            if (!iframeRef.current || event.source !== iframeRef.current.contentWindow) {
                return;
            }

            const data = event.data;
            if (!data || typeof data !== "object") {
                return;
            }

            switch (data.type) {
                case "TCAPTCHA_READY":
                    // Posted every time the widget is shown, also when reopened from inside the frame
                    setFrameReady(true);
                    setClosedOrErrored(false);
                    setSolved(false);
                    setErrorMessage(null);
                    break;
                case "TCAPTCHA_SUCCESS": {
                    const { ticket, randstr } = data.payload ?? {};
                    if (ticket) {
                        setSolved(true);
                        onSuccess?.({ ticket, randstr });
                    }
                    break;
                }
                case "TCAPTCHA_CLOSE":
                    setClosedOrErrored(true);
                    break;
                case "TCAPTCHA_ERROR":
                    setClosedOrErrored(true);
                    setErrorMessage(data.payload?.message || "The captcha could not be loaded.");
                    onError?.(data.payload);
                    break;
                default:
                    break;
            }
        };

        window.addEventListener("message", handleMessage);
        return () => window.removeEventListener("message", handleMessage);
    }, [onSuccess, onError]);

    const handleReopen = () => {
        setClosedOrErrored(false);
        setSolved(false);
        setErrorMessage(null);
        // The widget never loaded (e.g. its script failed): reload the whole frame instead
        if (frameReady && iframeRef.current?.contentWindow) {
            iframeRef.current.contentWindow.postMessage({ type: "TCAPTCHA_OPEN" }, window.location.origin);
        } else {
            setIframeKey((prev) => prev + 1);
        }
    };

    const handleReloadFrame = () => {
        setIframeKey((prev) => prev + 1);
    };

    const showOverlay = submitting || (!frameReady && !closedOrErrored);
    const showRetry = closedOrErrored || (solved && !submitting);

    return (
        <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
            <Alert
                type="info"
                showIcon
                icon={<SafetyCertificateOutlined />}
                title="Security Verification Required"
                description="Please complete the captcha in the frame below to continue signing in."
            />

            {errorMessage && (
                <Alert
                    type="error"
                    showIcon
                    title="Captcha Error"
                    description={errorMessage}
                />
            )}

            <div
                style={{
                    position: "relative",
                    width: "100%",
                    minHeight: 420,
                    border: "1px solid rgba(140, 140, 140, 0.25)",
                    borderRadius: 8,
                    overflow: "hidden",
                    background: "rgba(0, 0, 0, 0.02)",
                }}
            >
                {showOverlay && (
                    <div
                        style={{
                            position: "absolute",
                            inset: 0,
                            display: "flex",
                            alignItems: "center",
                            justifyContent: "center",
                            background: "rgba(0, 0, 0, 0.04)",
                            zIndex: 2,
                        }}
                    >
                        <Spin description={submitting ? "Verifying captcha..." : "Loading security challenge..."} />
                    </div>
                )}

                <iframe
                    key={iframeKey}
                    ref={iframeRef}
                    src={frameUrl}
                    title="Tencent Captcha Security Verification"
                    sandbox="allow-scripts allow-same-origin"
                    style={{
                        width: "100%",
                        height: 420,
                        border: "none",
                        display: "block",
                    }}
                />
            </div>

            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                <Button size="small" icon={<ReloadOutlined />} onClick={handleReloadFrame} disabled={submitting}>
                    Reload Challenge
                </Button>
                {showRetry && (
                    <Button type="primary" size="small" onClick={handleReopen} disabled={submitting}>
                        Show Captcha / Retry
                    </Button>
                )}
            </div>
        </Space>
    );
}
