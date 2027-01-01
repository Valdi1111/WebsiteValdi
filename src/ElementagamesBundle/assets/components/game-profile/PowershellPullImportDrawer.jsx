import FormDrawer from "@GamesBundle/components/FormDrawer";
import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import BackupPullImportDrawer from "@GamesBundle/components/pulls/BackupPullImportDrawer";
import PowershellCommand from "@GamesBundle/components/pulls/PowershellCommand";
import { FileSearchOutlined, UploadOutlined, WindowsOutlined } from "@ant-design/icons";
import { Alert, Button, Space, Steps, Typography } from "antd";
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
    const api = useBackendApi();

    const resolvedProfileId = profile?.id ?? profileId;
    const scriptUrl = api.gameProfiles().getPowershellScriptUrl();

    useEffect(() => {
        if (!open) {
            setStep(0);
        }
    }, [open]);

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
                    <Button key="cancel" onClick={onClose}>
                        Cancel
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
                            title: "2. Run the command in PowerShell (no administrator rights needed)",
                            content: (
                                <PowershellCommand command={`irm "${scriptUrl}" | iex`} />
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
