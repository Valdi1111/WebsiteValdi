import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import React from 'react';
import { App, Button, Modal, Spin, Space } from 'antd';
import { SaveOutlined } from '@ant-design/icons';
import CodeEditor from '@CoreBundle/components/code-editor/CodeEditor';
import { useFileManager } from '@CoreBundle/components/file-manager/FileManagerContext';

/**
 * Text and code editor modal of the file manager, on the shared CodeEditor (grammar from the file name, theme of the
 * site, Ctrl+S to save).
 *
 * @param {boolean} visible
 * @param {(visible: boolean) => void} setVisible
 * @param {{ id: string, title: string, extension: string }} file
 * @returns {React.JSX.Element}
 */
export default function CodeEditorModal({ visible, setVisible, file }) {
    const { api } = useFileManager();
    const { message } = App.useApp();

    const [content, setContent] = React.useState('');
    const [initialContent, setInitialContent] = React.useState('');
    const [loading, setLoading] = React.useState(false);
    const isMobile = useIsMobile();
    const [saving, setSaving] = React.useState(false);

    const hasChanges = content !== initialContent;

    // Fetch raw file text from backend (/text GET)
    React.useEffect(() => {
        if (visible && file?.id) {
            setLoading(true);
            api.fmTextGet(file.id)
                .then(res => {
                    const text = typeof res.data === 'string' ? res.data : (res.data != null ? String(res.data) : '');
                    setContent(text);
                    setInitialContent(text);
                })
                .catch((err) => {
                    console.error("Failed to load file text", err);
                    message.error('Error loading file content');
                    setVisible(false);
                })
                .finally(() => setLoading(false));
        }
    }, [visible, file?.id, api, message, setVisible]);

    // Save updated content to backend (/text POST)
    const handleSave = React.useCallback(() => {
        if (!file?.id || saving) return;

        setSaving(true);
        api.fmTextPost(file.id, content)
            .then(() => {
                setInitialContent(content);
                message.success('File saved successfully');
            })
            .catch(() => {
                message.error('Error saving file');
            })
            .finally(() => setSaving(false));
    }, [file?.id, content, saving, api, message]);

    return (
        <Modal
            open={visible}
            title={
                <Space>
                    <span>{file?.title}</span>
                    {hasChanges && <span style={{ color: '#faad14', fontSize: '12px' }}>(unsaved changes)</span>}
                </Space>
            }
            // On a phone the width that antd leaves, near the whole screen
            width={isMobile ? "100%" : "80vw"}
            style={isMobile ? undefined : { top: 20 }}
            destroyOnHidden
            afterClose={() => {
                setContent('');
                setInitialContent('');
            }}
            onCancel={() => {
                if (hasChanges && !window.confirm('You have unsaved changes. Are you sure you want to close?')) {
                    return;
                }
                setVisible(false);
            }}
            footer={[
                <Button key="cancel" onClick={() => setVisible(false)}>
                    Close
                </Button>,
                <Button
                    key="save"
                    type="primary"
                    icon={<SaveOutlined />}
                    loading={saving}
                    disabled={!hasChanges}
                    onClick={handleSave}
                >
                    Save (Ctrl+S)
                </Button>
            ]}
        >
            <div
                style={{
                    minHeight: '60vh',
                    border: '1px solid #d9d9d9',
                    borderRadius: 4,
                    overflow: 'hidden'
                }}
            >
                {loading ? (
                    <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', height: '60vh' }}>
                        <Spin size="large" description="Loading file..." />
                    </div>
                ) : (
                    <CodeEditor
                        value={content}
                        height="60vh"
                        // The title is the file name; the extension is given apart, for names without one in the title
                        fileName={file?.extension && !file.title?.toLowerCase().endsWith('.' + file.extension.toLowerCase()) ? `${file.title}.${file.extension}` : (file?.title ?? '')}
                        onChange={(value) => setContent(value)}
                        onSave={handleSave}
                    />
                )}
            </div>
        </Modal>
    );
}
