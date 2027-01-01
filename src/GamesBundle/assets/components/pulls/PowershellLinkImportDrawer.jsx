import FormDrawer from "@GamesBundle/components/FormDrawer";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import PowershellCommand from "@GamesBundle/components/pulls/PowershellCommand";
import { SnippetsOutlined, WindowsOutlined } from "@ant-design/icons";
import { Alert, App, Button, Input, Space, Steps, Typography } from "antd";
import React, { useState } from "react";

const { Text } = Typography;

/**
 * Pull import from the link of the in-game history (PC only): a PowerShell one-liner served by the site finds the link,
 * the user pastes it here, and the pulls are imported in the background. The pulls page shows the progress
 * (onImportStarted). The provider gives its texts, how to recognize its link and the API call.
 *
 * @param {Object} props besides the props of every provider importer (see PullsPage):
 * @param {?number} [props.scriptGameId] game of the script, for a provider with one script for several games
 * @param {{ title: string, description: React.ReactNode }} props.info how the link is found
 * @param {{ title: string, content: React.ReactNode }} props.historyStep how to open the history in the game
 * @param {string} props.placeholder
 * @param {(link: string) => boolean} props.isHistoryLink
 * @param {(gameProfilesApi: Object, accountId: number, profileId: number, data: { url: string }) => Promise} props.importLink
 */
export default function PowershellLinkImportDrawer({
    open,
    profile,
    accountId,
    profileId,
    onClose,
    onImportStarted,
    scriptGameId,
    info,
    historyStep,
    placeholder,
    isHistoryLink,
    importLink,
}) {
    const [link, setLink] = useState("");
    const [loading, setLoading] = useState(false);
    const { message } = App.useApp();
    const api = useBackendApi();

    const profileLabel = profile?.nickname || profile?.game_name;
    const scriptUrl = api.gameProfiles().getPowershellScriptUrl(scriptGameId);

    const handleClose = () => {
        setLink("");
        onClose();
    };

    const handlePaste = async () => {
        try {
            const text = await navigator.clipboard.readText();
            if (text) {
                setLink(text.trim());
                message.success("Link pasted from clipboard!");
            }
        } catch {
            message.info("Please paste the link by hand into the text field.");
        }
    };

    const handleSubmit = () => {
        const url = link.trim();
        if (!url) {
            message.warning("Please paste the link found by the PowerShell command.");
            return;
        }
        if (!isHistoryLink(url)) {
            message.error("This does not look like the link of the in-game history.");
            return;
        }

        setLoading(true);
        const gameProfilesApi = api
            .withLoadingMessage({
                key: "import-pulls-link",
                loadingContent: "Queueing background import...",
                successContent: "Import queued successfully! Your pulls will be processed shortly.",
            })
            .gameProfiles();
        importLink(gameProfilesApi, accountId, profile?.id ?? profileId, { url })
            .then((res) => {
                setLink("");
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
                    <WindowsOutlined style={{ color: "#1890ff" }} />
                    <span>Import Pulls via PowerShell{profileLabel ? ` - ${profileLabel}` : ""}</span>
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
            <Alert type="info" showIcon style={{ marginBottom: 20 }} title={info.title} description={info.description} />

            <Steps
                orientation="vertical"
                size="small"
                current={link ? 2 : 1}
                items={[
                    {
                        title: `1. ${historyStep.title}`,
                        content: <Text type="secondary">{historyStep.content}</Text>,
                    },
                    {
                        title: "2. Run the command in PowerShell",
                        content: (
                            <PowershellCommand
                                command={`Invoke-Expression (New-Object Net.WebClient).DownloadString("${scriptUrl}")`}
                            />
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
                                        placeholder={placeholder}
                                        value={link}
                                        onChange={(e) => setLink(e.target.value)}
                                        allowClear
                                    />
                                    <Button icon={<SnippetsOutlined />} onClick={handlePaste}>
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
