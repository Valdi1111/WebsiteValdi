import FormDrawer from "@GamesBundle/components/FormDrawer";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import BackupPullImportDrawer from "@GamesBundle/components/pulls/BackupPullImportDrawer";
import { CheckOutlined, CopyOutlined, FileSearchOutlined, UploadOutlined, WindowsOutlined } from "@ant-design/icons";
import { Alert, App, Button, Space, Steps, Typography } from "antd";
import React, { useEffect, useState } from "react";

const { Text } = Typography;

// The silver-palace-exporter file importer (SilverPalaceHistoryExportImporter): the script writes the same format, so
// the second step is the shared upload drawer with this importer
const SCRIPT_FILE_IMPORTER = {
    key: "silver_palace_exporter",
    label: "PowerShell export",
    description:
        "Upload the SilverPalace_<UID>.json file the script saved in your Downloads folder: every banner it holds is imported. The game keeps about 6 months of history, so run the script again every few months; importing the same file twice changes nothing.",
    accept: ".json",
    multiple: false,
    max_files: 1,
    // PullBackupImporterManager::MAX_UPLOAD_BYTES
    max_size_mb: 5,
};

/**
 * Silver Palace pull import in two steps: run the self-hosted PowerShell script (it reads the pull history while the
 * game opens it and downloads it on the player's PC), then upload the file it saved. The upload step is the shared
 * backup import drawer, which follows the import operation (activeOperation, given by the pulls page).
 */
export default function PowershellPullImportDrawer({ open, profile, accountId, profileId, activeOperation, onClose, onImportStarted }) {
    const [step, setStep] = useState(0);
    const [copied, setCopied] = useState(false);
    const { message } = App.useApp();
    const api = useBackendApi();

    const resolvedProfileId = profile?.id ?? profileId;
    const scriptUrl = api.gameProfiles().getPowershellScriptUrl();
    // TLS 1.2 is switched on first: Windows PowerShell 5.1 may not use it by default
    const scriptCommand = `[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12; irm "${scriptUrl}" | iex`;

    useEffect(() => {
        if (!open) {
            setStep(0);
            setCopied(false);
        }
    }, [open]);

    const handleCopyCommand = () => {
        if (!navigator.clipboard) {
            message.info("Select the command and copy it by hand.");
            return;
        }
        navigator.clipboard.writeText(scriptCommand).then(
            () => {
                setCopied(true);
                message.success("PowerShell command copied to clipboard!");
                setTimeout(() => setCopied(false), 2500);
            },
            () => message.info("Select the command and copy it by hand.")
        );
    };

    const profileLabel = profile?.nickname || profile?.game_name;

    return (
        <>
            <FormDrawer
                title={
                    <Space>
                        <WindowsOutlined style={{ color: "#1890ff" }} />
                        <span>Import Pulls via PowerShell{profileLabel ? ` - ${profileLabel}` : ""}</span>
                    </Space>
                }
                open={open && step === 0}
                onClose={onClose}
                footer={[
                    <Button key="close" onClick={onClose}>
                        Close
                    </Button>,
                    <Button key="upload" type="primary" icon={<UploadOutlined />} onClick={() => setStep(1)}>
                        Upload the file
                    </Button>,
                ]}
            >
                <Alert
                    type="info"
                    showIcon
                    style={{ marginBottom: 20 }}
                    title="What the script does on your PC"
                    description={
                        <ul style={{ margin: 0, paddingLeft: 18 }}>
                            <li>
                                It makes a <strong>temporary certificate</strong> valid only for <Text code>*.silverpalacegame.com</Text>{" "}
                                (2 hours, it cannot sign certificates for other sites) and trusts it for your Windows user:
                                Windows asks you to confirm, click <strong>Yes</strong>.
                            </li>
                            <li>
                                It points Windows&apos; automatic proxy setting at a <strong>temporary proxy on your PC</strong> used
                                only for the game&apos;s pull history pages; everything else stays direct.
                            </li>
                            <li>
                                While you open each banner tab in Revelation Records, it notes the access token the game gets,
                                then downloads your history from the game&apos;s server, <strong>from your PC</strong>. No token
                                leaves your PC and nothing is sent to this site: you upload the file yourself.
                            </li>
                            <li>
                                <strong>Everything is put back at the end</strong> (Windows asks you to confirm the certificate
                                removal). If the window gets closed early, running the script again cleans up first.
                            </li>
                        </ul>
                    }
                />

                <Steps
                    orientation="vertical"
                    size="small"
                    current={1}
                    items={[
                        {
                            title: "1. Read the script (optional)",
                            content: (
                                <Text type="secondary">
                                    <a href={scriptUrl} target="_blank" rel="noopener noreferrer">
                                        <FileSearchOutlined /> Open the script in your browser
                                    </a>{" "}
                                    to see exactly what it runs.
                                </Text>
                            ),
                        },
                        {
                            title: "2. Run it in PowerShell",
                            content: (
                                <div style={{ marginTop: 8 }}>
                                    <Text type="secondary">
                                        Open <strong>Windows PowerShell</strong> on the PC where you play (no administrator rights
                                        needed) and run:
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
                                            icon={copied ? <CheckOutlined /> : <CopyOutlined />}
                                            onClick={handleCopyCommand}
                                        >
                                            {copied ? "Copied!" : "Copy"}
                                        </Button>
                                    </div>
                                </div>
                            ),
                        },
                        {
                            title: "3. Open Revelation Records in the game",
                            content: (
                                <Text type="secondary">
                                    Start <strong>{profile?.game_name || "Silver Palace"}</strong> (restart it if it was already
                                    running), open <strong>Revelation Records</strong> and click each banner tab once: the first
                                    page is enough. The banners appear in PowerShell; then press Enter there.
                                </Text>
                            ),
                        },
                        {
                            title: "4. Upload the file",
                            content: (
                                <Text type="secondary">
                                    The script saves <Text code>SilverPalace_{profile?.game_uid || "<UID>"}.json</Text> in your
                                    Downloads folder: upload it with the button below.
                                </Text>
                            ),
                        },
                    ]}
                />

                <Text type="secondary" style={{ fontSize: 12 }}>
                    The approach is the one of silver-palace-exporter. Using third-party tools with the game may be against
                    its terms of service.
                </Text>
            </FormDrawer>

            <BackupPullImportDrawer
                open={open && step === 1}
                importer={SCRIPT_FILE_IMPORTER}
                profile={profile}
                activeOperation={activeOperation}
                onUpload={(importerKey, file) =>
                    api.gameProfiles().importBackupPulls(accountId, resolvedProfileId, importerKey, file)
                }
                onClose={onClose}
                onOperationStarted={(operation) => onImportStarted?.(operation)}
            />
        </>
    );
}
