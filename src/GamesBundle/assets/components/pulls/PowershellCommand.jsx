import { CheckOutlined, CopyOutlined } from "@ant-design/icons";
import { App, Button, Typography } from "antd";
import React, { useState } from "react";

const { Text } = Typography;

/** Windows PowerShell 5.1 may not use TLS 1.2 by default */
const ENABLE_TLS_12 = "[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12";

/**
 * The PowerShell one-liner of a pull import, with a button that copies it.
 *
 * @param {string} command the command, without the line that turns TLS 1.2 on
 */
export default function PowershellCommand({ command }) {
    const [copied, setCopied] = useState(false);
    const { message } = App.useApp();
    const fullCommand = `${ENABLE_TLS_12}; ${command}`;

    const handleCopy = () => {
        const copyByHand = () => message.info("Select the command and copy it by hand.");
        // Missing on a page that is not served over HTTPS
        if (!navigator.clipboard) {
            copyByHand();
            return;
        }
        navigator.clipboard.writeText(fullCommand).then(() => {
            setCopied(true);
            message.success("PowerShell command copied to clipboard!");
            setTimeout(() => setCopied(false), 2500);
        }, copyByHand);
    };

    return (
        <div style={{ marginTop: 8 }}>
            <Text type="secondary">
                Open <strong>Windows PowerShell</strong> on the PC where you play and run this command:
            </Text>
            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    // The button goes under a command that leaves it no room (phones)
                    flexWrap: "wrap",
                    gap: 8,
                    background: "#1e1e1e",
                    padding: "8px 12px",
                    borderRadius: 6,
                    marginTop: 6,
                    border: "1px solid #333",
                }}
            >
                <code style={{ color: "#4ec9b0", flex: "1 1 240px", wordBreak: "break-all", fontSize: 13 }}>
                    {fullCommand}
                </code>
                <Button
                    size="small"
                    type={copied ? "primary" : "default"}
                    icon={copied ? <CheckOutlined /> : <CopyOutlined />}
                    onClick={handleCopy}
                >
                    {copied ? "Copied!" : "Copy"}
                </Button>
            </div>
        </div>
    );
}
