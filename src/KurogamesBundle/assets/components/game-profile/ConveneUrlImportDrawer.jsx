import FormDrawer from "@GamesBundle/components/FormDrawer";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { CheckOutlined, CopyOutlined, SnippetsOutlined, WindowsOutlined } from "@ant-design/icons";
import { Alert, App, Button, Input, Space, Steps, Typography } from "antd";
import React, { useState } from "react";

const { Text } = Typography;

// Same hosts and page as the backend (ConveneUrl): a quick check before the request
const CONVENE_URL_PATTERN = /^https:\/\/aki-gm-resources(-oversea)?\.aki-game\.(net|com)\/aki\/gacha\/index\.html#\/record\?/i;

/**
 * Import of the convene history from the link the game writes in its log (PC only): a PowerShell one-liner
 * served by the site finds the link, the user pastes it here and the thirteen banner types are imported in the
 * background. The progress is shown by the shared banner of the pulls page (onImportStarted).
 * Same props as the other provider importers (see PullsPage).
 */
export default function ConveneUrlImportDrawer({ open, profile, accountId, profileId, onClose, onImportStarted }) {
    const [url, setUrl] = useState("");
    const [loading, setLoading] = useState(false);
    const [copied, setCopied] = useState(false);
    const { message } = App.useApp();
    const api = useBackendApi();

    const resolvedProfileId = profile?.id ?? profileId;
    const scriptUrl = api.gameProfiles().getPowershellScriptUrl();
    const scriptCommand = `[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12; Invoke-Expression (New-Object Net.WebClient).DownloadString("${scriptUrl}")`;

    const handleClose = () => {
        setUrl("");
        onClose();
    };

    const handleCopyCommand = () => {
        navigator.clipboard.writeText(scriptCommand).then(() => {
            setCopied(true);
            message.success("PowerShell command copied to clipboard!");
            setTimeout(() => setCopied(false), 2500);
        });
    };

    const handlePasteUrl = async () => {
        try {
            const text = await navigator.clipboard.readText();
            if (text) {
                setUrl(text.trim());
                message.success("Link pasted from clipboard!");
            }
        } catch {
            message.info("Please paste the link manually into the text field.");
        }
    };

    const handleSubmit = () => {
        const cleanUrl = url.trim();
        if (!cleanUrl) {
            message.warning("Please paste the link found by the PowerShell command.");
            return;
        }
        if (!CONVENE_URL_PATTERN.test(cleanUrl) || !cleanUrl.includes("record_id=")) {
            message.error("This does not look like a Convene History link.");
            return;
        }

        setLoading(true);
        api
            .withLoadingMessage({
                key: "import-convene-url",
                loadingContent: "Queueing background import...",
                successContent: "Import queued successfully! Your convenes will be processed shortly.",
            })
            .gameProfiles()
            .importPullsFromUrl(accountId, resolvedProfileId, { url: cleanUrl })
            .then((res) => {
                setUrl("");
                onImportStarted?.(res?.data?.operation || null);
                onClose();
            })
            .catch(() => {
                // Error already displayed by withLoadingMessage
            })
            .finally(() => {
                setLoading(false);
            });
    };

    return (
        <FormDrawer
            title={
                <Space>
                    <WindowsOutlined style={{ color: "#1890ff" }}/>
                    <span>Import Pulls via PowerShell{profile?.nickname ? ` - ${profile.nickname}` : ""}</span>
                </Space>
            }
            open={open}
            onClose={handleClose}
            footer={[
                <Button key="cancel" onClick={handleClose} disabled={loading}>
                    Cancel
                </Button>,
                <Button key="submit" type="primary" loading={loading} onClick={handleSubmit}>
                    Start Import
                </Button>,
            ]}
        >
            <Alert
                type="info"
                showIcon
                style={{ marginBottom: 20 }}
                title="How the link is found"
                description={
                    <ul style={{ margin: 0, paddingLeft: 18 }}>
                        <li>PC only: the game writes the link of the Convene History in its log, and the command reads that log in read-only mode.</li>
                        <li>The link lasts about an hour: import it right after opening the history.</li>
                        <li>Convenes of the last 30 minutes or so may not be in the history yet: import again later to get them.</li>
                        <li>The game only keeps the last six months: older convenes can be brought back from a backup file.</li>
                    </ul>
                }
            />

            <Steps
                orientation="vertical"
                size="small"
                current={url ? 2 : 1}
                items={[
                    {
                        title: "1. Open the Convene History in game",
                        content: (
                            <Text type="secondary">
                                Launch <strong>{profile?.game_name || "Wuthering Waves"}</strong> on your PC with the account of this profile
                                {profile?.game_uid ? <> (UID <strong>{profile.game_uid}</strong>)</> : null}, open <strong>Convene</strong> and
                                then <strong>History</strong>, and wait for the list to load.
                            </Text>
                        ),
                    },
                    {
                        title: "2. Run the command in PowerShell",
                        content: (
                            <div style={{ marginTop: 8 }}>
                                <Text type="secondary">
                                    Open <strong>Windows PowerShell</strong> on your PC and run the following command:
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
                                        {scriptCommand}
                                    </code>
                                    <Button
                                        size="small"
                                        type={copied ? "primary" : "default"}
                                        icon={copied ? <CheckOutlined/> : <CopyOutlined/>}
                                        onClick={handleCopyCommand}
                                    >
                                        {copied ? "Copied!" : "Copy"}
                                    </Button>
                                </div>
                            </div>
                        ),
                    },
                    {
                        title: "3. Paste the link",
                        content: (
                            <div style={{ marginTop: 8 }}>
                                <Text type="secondary">
                                    The command copies the link to your clipboard. Paste it below:
                                </Text>
                                <Space.Compact style={{ width: "100%", marginTop: 8 }}>
                                    <Input
                                        placeholder="https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?..."
                                        value={url}
                                        onChange={(e) => setUrl(e.target.value)}
                                        allowClear
                                    />
                                    <Button icon={<SnippetsOutlined/>} onClick={handlePasteUrl}>
                                        Paste
                                    </Button>
                                </Space.Compact>
                            </div>
                        ),
                    },
                ]}
            />
        </FormDrawer>
    );
}
