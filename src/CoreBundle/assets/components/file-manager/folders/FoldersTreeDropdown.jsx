import { parentId } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import useCopyLink from "@CoreBundle/components/file-manager/useCopyLink";
import { DeleteOutlined, EditOutlined, ExclamationCircleFilled, ShareAltOutlined } from "@ant-design/icons";
import { App, Dropdown, Form, Input, Modal } from "antd";
import React from "react";

/**
 * Context menu dropdown triggered by right-clicking folders in the tree view: "Copy link" for every user, "Rename" and
 * "Delete" for who may write. The folder does not have to be the open one; when it is, or holds it, the address follows.
 */
export default function FoldersTreeDropdown({ children, node, posX, posY, open, onOpenChange }) {
    const [visibleRename, setVisibleRename] = React.useState(false);
    const [confirmLoadingRename, setConfirmLoadingRename] = React.useState(false);
    const [formRename] = Form.useForm();
    const { modal } = App.useApp();

    const { api, selectedFolder, reloadFolders, reloadFiles, entryChanged, readOnly } = useFileManager();
    const copyLink = useCopyLink();

    const items = [
        {
            key: 'link',
            label: 'Copy link',
            icon: <ShareAltOutlined/>,
            onClick: () => copyLink(node),
        },
        !readOnly && {
            key: 'rename',
            label: 'Rename',
            icon: <EditOutlined/>,
            extra: 'Ctrl+R',
            onClick: () => onRename(),
        },
        !readOnly && {
            key: 'delete',
            label: 'Delete',
            icon: <DeleteOutlined/>,
            extra: 'Del / ←',
            onClick: () => onDelete(),
        },
    ].filter(Boolean);

    // The table shows the folder when its parent is the open one
    const refresh = React.useCallback(() => {
        reloadFolders().catch(() => {});
        if (parentId(node.id) === selectedFolder.id) {
            reloadFiles();
        }
    }, [node?.id, selectedFolder.id, reloadFolders, reloadFiles]);

    const onRename = React.useCallback(() => {
        if (!node) return;
        console.debug("Renaming", node.id);
        formRename.setFieldValue("name", node.title);
        setVisibleRename(true);
    }, [node?.id, formRename]);

    const handleRename = React.useCallback(data => {
        if (!node) return;
        setConfirmLoadingRename(true);
        api
            .withLoadingMessage({
                key: 'folder-rename-loader',
                loadingContent: 'Renaming folder...',
                successContent: 'Folder renamed successfully',
            })
            .fmRenameFolder(node.id, data.name)
            .then(res => {
                entryChanged(node.id, res.data);
                refresh();
                setVisibleRename(false);
            })
            .finally(() => {
                setConfirmLoadingRename(false);
            });
    }, [node?.id, api, entryChanged, refresh]);

    const onDelete = React.useCallback(() => {
        if (!node) return;
        console.debug("Delete", node.id);
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: 'Are you sure you want to delete this folder?',
            content: <ul>
                <li>{node.title}</li>
            </ul>,
            onOk: () => api
                .withLoadingMessage({
                    key: 'folder-delete-loader',
                    loadingContent: 'Deleting folder...',
                    successContent: 'Folder deleted successfully',
                })
                .fmDeleteFolder(node.id)
                .then(() => {
                    entryChanged(node.id);
                    refresh();
                }),
        });
    }, [node, modal, api, entryChanged, refresh]);

    return (
        <>
            <Modal
                open={visibleRename}
                title={<span>Enter a new name</span>}
                onCancel={() => setVisibleRename(false)}
                destroyOnHidden
                okButtonProps={{
                    autoFocus: true,
                    htmlType: 'submit',
                }}
                confirmLoading={confirmLoadingRename}
                modalRender={(dom) => (
                    <Form
                        form={formRename}
                        layout="vertical"
                        name="folder_rename_modal"
                        clearOnDestroy={true}
                        onFinish={(data) => handleRename(data)}
                    >
                        {dom}
                    </Form>
                )}
            >
                <Form.Item
                    name="name"
                    rules={[
                        {
                            required: true,
                            message: 'Please input the folder name!',
                        },
                    ]}
                >
                    <Input/>
                </Form.Item>
            </Modal>

            {/* Positioned dropdown anchored at right-click coordinates */}
            <Dropdown
                styles={{
                    root: { left: `${posX}px`, top: `${posY}px` },
                }}
                open={open}
                onOpenChange={onOpenChange}
                menu={{ items }}
                trigger={['contextMenu']}
                destroyOnHidden
            >
                {children}
            </Dropdown>
        </>
    );
}