import React from "react";
import { Button, Flex, Input, Modal, Typography } from "antd";

/**
 * The label of a bookmark, from its ribbon in the page or from the list of the contents
 */
export default function BookmarkModal({ bookmarkModal, setBookmarkModal, onSave, onDelete }) {
    const handleClose = () => {
        setBookmarkModal(prev => ({ ...prev, open: false }));
    };

    return (
        <Modal
            title="Edit Bookmark"
            open={bookmarkModal.open}
            onCancel={handleClose}
            destroyOnHidden
            footer={[
                <Button key="delete" danger onClick={() => onDelete(bookmarkModal.id)}>
                    Delete
                </Button>,
                <Button key="cancel" onClick={handleClose}>
                    Cancel
                </Button>,
                <Button key="save" type="primary" onClick={onSave}>
                    Save
                </Button>
            ]}
        >
            <Flex align="center" gap="small">
                <Typography.Text strong style={{ flexShrink: 0 }}>Label:</Typography.Text>
                <Input
                    aria-label="Label"
                    maxLength={255}
                    value={bookmarkModal.label}
                    onChange={e => setBookmarkModal(prev => ({ ...prev, label: e.target.value }))}
                    onPressEnter={onSave}
                />
            </Flex>
        </Modal>
    );
}
