import CodeEditorModal from "@CoreBundle/components/file-manager/editor/CodeEditorModal"; // Adjust path as needed
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import useFileActions from "@CoreBundle/components/file-manager/files/useFileActions";
import useCopyLink from "@CoreBundle/components/file-manager/useCopyLink";
import { Dropdown, Form, Input, Modal } from "antd";
import {
    CodeOutlined,
    CopyOutlined,
    DeleteOutlined,
    DownloadOutlined,
    EditOutlined,
    EyeOutlined,
    FileZipOutlined,
    FolderOpenOutlined,
    LinkOutlined,
    ScissorOutlined,
    ShareAltOutlined,
    SnippetsOutlined,
    TagsOutlined,
} from "@ant-design/icons";
import React from "react";

/**
 * Context menu and action dropdown wrapper for file manager table rows.
 * Supports both right-click context menus on desktop and tap-triggered popups on mobile.
 * The menu always acts on its own row, also when other rows are selected: their actions are in the selection bar.
 *
 * @param {Object} [row]
 * @param {string[]} [trigger]
 * @param {boolean} [inResults] for a result of the search: with "Open folder" for a file, without "Paste", which works
 *        in the open folder
 */
export default function FilesTableRowDropdown({ children, row, trigger = ['contextMenu'], inResults = false }) {
    const [visibleRename, setVisibleRename] = React.useState(false);
    const [visibleEditor, setVisibleEditor] = React.useState(false);
    const [confirmLoadingRename, setConfirmLoadingRename] = React.useState(false);
    const [formRename] = Form.useForm();

    const {
        api,
        openFolderOf,
        setSelectedFile,
        reloadFolders,
        reloadFiles,
        clipboard,
        entryChanged,
        setShowPreview,
        editTags,
        readOnly,
    } = useFileManager();
    const { open, remove, copy, cut, paste, extract } = useFileActions();
    const copyLink = useCopyLink();

    const onDownload = React.useCallback(() => {
        if (!row) return;
        console.debug("Downloading", row.id);
        api
            .withErrorHandling()
            .fmDownload(row.id);
    }, [row, api]);

    const onRename = React.useCallback(() => {
        if (!row) return;
        console.debug("Renaming", row.id);
        formRename.setFieldValue("name", row.title);
        setVisibleRename(true);
    }, [row, formRename]);

    const handleRename = React.useCallback((data) => {
        if (!row) return;
        const backendFunction = row.type === 'folder' ? 'fmRenameFolder' : 'fmRenameFile';
        setConfirmLoadingRename(true);
        api
            .withLoadingMessage({
                key: 'file-rename-loader',
                loadingContent: 'Renaming...',
                successContent: 'Renamed successfully',
            })
            [backendFunction](row.id, data.name)
            .then(res => {
                entryChanged(row.id, res.data);
                if (row.type === 'folder') {
                    reloadFolders();
                    reloadFiles();
                } else {
                    reloadFiles().then(() => setSelectedFile(res.data));
                }
                setVisibleRename(false);
            })
            .finally(() => {
                setConfirmLoadingRename(false);
            });
    }, [row, api, entryChanged, reloadFolders, reloadFiles, setSelectedFile]);

    // Build context menu options dynamically based on item type (file vs folder)
    const items = React.useMemo(() => {
        const pasteItem = {
            key: 'paste',
            label: 'Paste',
            icon: <SnippetsOutlined/>,
            extra: 'Ctrl+V',
            onClick: paste,
            disabled: !clipboard,
        };
        if (!row) return readOnly ? [] : [pasteItem];

        const out = [];

        // 1. Primary navigation action (Navigate into folder or open direct file URL)
        out.push({
            key: 'open',
            label: row.type === 'folder' ? 'Open folder' : 'Open file',
            icon: row.type === 'folder' ? <FolderOpenOutlined /> : <LinkOutlined />,
            onClick: () => open(row),
        });

        if (inResults && row.type !== 'folder') {
            out.push({
                key: 'folder',
                label: 'Open folder',
                icon: <FolderOpenOutlined />,
                onClick: () => openFolderOf(row),
            });
        }

        out.push({
            key: 'link',
            label: 'Copy link',
            icon: <ShareAltOutlined />,
            onClick: () => copyLink(row),
        });

        // 2. File-specific actions (Code Edit, Preview, Download, Clipboard)
        if (row.type !== 'folder') {
            if (!readOnly && row.type === 'code') {
                out.push({
                    key: 'edit',
                    label: 'Edit',
                    icon: <CodeOutlined />,
                    onClick: () => {
                        setVisibleEditor(true);
                        api.fmAddRecent(row.id).catch(() => {});
                    },
                });
            }

            out.push({
                key: 'preview',
                label: 'Preview',
                icon: <EyeOutlined />,
                onClick: () => {
                    setSelectedFile(row);
                    setShowPreview?.(true);
                }
            });

            out.push({
                key: 'download',
                label: 'Download',
                icon: <DownloadOutlined/>,
                extra: 'Ctrl+D',
                onClick: onDownload,
            });

            if (!readOnly && row.extension.toLowerCase() === 'zip') {
                out.push({
                    key: 'extract',
                    label: 'Extract',
                    icon: <FileZipOutlined />,
                    onClick: () => extract(row),
                });
            }

            if (!readOnly) {
                out.push({ type: 'divider' });

                out.push(
                    {
                        key: 'copy',
                        label: 'Copy',
                        icon: <CopyOutlined/>,
                        extra: 'Ctrl+C',
                        onClick: () => copy([row]),
                    },
                    {
                        key: 'cut',
                        label: 'Cut',
                        icon: <ScissorOutlined/>,
                        extra: 'Ctrl+X',
                        onClick: () => cut([row]),
                    },
                    !inResults && pasteItem,
                    { type: 'divider' }
                );
            }
        }

        // The names of the tags of a folder are nowhere else on a phone
        if (!readOnly || row.tags?.length > 0) {
            out.push({
                key: 'tags',
                label: 'Tags',
                icon: <TagsOutlined/>,
                onClick: () => editTags([row]),
            });
        }

        // 3. Common destructive and mutation actions (Rename, Delete)
        if (!readOnly) {
            out.push(
                {
                    key: 'rename',
                    label: 'Rename',
                    icon: <EditOutlined/>,
                    extra: 'Ctrl+R',
                    onClick: onRename,
                },
                {
                    key: 'delete',
                    label: 'Delete',
                    icon: <DeleteOutlined/>,
                    extra: 'Del / ←',
                    onClick: () => remove([row]),
                },
            );
        }
        return out.filter(Boolean);
    }, [api, row, clipboard, readOnly, inResults, open, openFolderOf, setSelectedFile, setShowPreview, editTags, onDownload, onRename, copyLink, copy, cut, paste, extract, remove]);

    if (items.length === 0) {
        return children ?? null;
    }

    return <>
        {/* Code Editor Modal (only for code files) */}
        {!readOnly && row?.type === 'code' && (
            <CodeEditorModal
                visible={visibleEditor}
                setVisible={setVisibleEditor}
                file={row}
            />
        )}

        {/* Rename Modal */}
        {!readOnly && (
            <Modal
                open={visibleRename}
                title={<span>Enter a new name</span>}
                onCancel={() => setVisibleRename(false)}
                destroyOnHidden
                okButtonProps={{ autoFocus: true, htmlType: 'submit' }}
                confirmLoading={confirmLoadingRename}
                modalRender={(dom) => (
                    <Form
                        form={formRename}
                        layout="vertical"
                        name="file_rename_modal"
                        clearOnDestroy={true}
                        onFinish={(data) => handleRename(data)}
                    >
                        {dom}
                    </Form>
                )}
            >
                <Form.Item name="name" rules={[{ required: true, message: 'Please input the name!' }]}>
                    <Input/>
                </Form.Item>
            </Modal>
        )}

        {/* Action Dropdown Menu */}
        <Dropdown
            menu={{ items }}
            trigger={trigger}
            destroyOnHidden
        >
            {children}
        </Dropdown>
    </>;
}
