import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { Alert, App, Flex } from "antd";
import React from "react";

/**
 * The actions on one book, shared by the "⋮" menu of its card and the header of its detail drawer.
 *
 * - Recreate and Delete (admin) ask for a confirmation first, then show a loading message that becomes the success
 *   or the error toast. The library pages learn the change from Mercure (book:recreate, book:remove), not from here.
 * - Mark as read / unread set the user's progress to the end or the start (the saved position is cleared). Nothing
 *   is published for them: the caller updates its card with onDone.
 *
 * @returns {{
 *     confirmRecreate: (id: number, title: ?string, onDone?: () => void) => void,
 *     confirmDelete: (id: number, title: ?string, onDone?: () => void, warning?: React.ReactNode) => void,
 *     markRead: (id: number, onDone?: () => void) => void,
 *     markUnread: (id: number, onDone?: () => void) => void,
 * }} onDone runs after the action succeeded (not when it failed or was cancelled); warning: shown in the confirmation
 */
export default function useBookActions() {
    const { modal } = App.useApp();
    const api = useBackendApi();

    const confirmRecreate = React.useCallback((id, title, onDone = () => {}) => {
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: 'Are you sure you want to recreate the cache for this book?',
            content: title,
            onOk: () => api
                .withLoadingMessage({
                    key: 'book-recreate-loader',
                    loadingContent: 'Recreating book...',
                    successContent: 'Book recreated successfully',
                })
                .books()
                .recreate(id)
                .then(res => {
                    console.debug("Book", res.data.id, "metadata read again");
                    onDone();
                }),
        });
    }, [modal, api]);

    const confirmDelete = React.useCallback((id, title, onDone = () => {}, warning = null) => {
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: 'Are you sure you want to delete this book?',
            content: warning ? <Flex vertical gap={8}>
                <span>{title}</span>
                <Alert type="warning" showIcon title={warning}/>
            </Flex> : title,
            okButtonProps: { danger: true },
            onOk: () => api
                .withLoadingMessage({
                    key: 'book-delete-loader',
                    loadingContent: 'Deleting book...',
                    successContent: 'Book deleted successfully',
                })
                .books()
                .delete(id)
                .then(() => {
                    console.debug("Book", id, "Deleted successfully!");
                    onDone();
                }),
        });
    }, [modal, api]);

    const markRead = React.useCallback((id, onDone = () => {}) => {
        api
            .withLoadingMessage({
                key: 'book-read-toggle-loader',
                loadingContent: 'Marking book as read...',
                successContent: 'Book marked as read',
            })
            .books()
            .markRead(id)
            // The error toast is already shown
            .then(() => onDone(), () => {});
    }, [api]);

    const markUnread = React.useCallback((id, onDone = () => {}) => {
        api
            .withLoadingMessage({
                key: 'book-read-toggle-loader',
                loadingContent: 'Marking book as unread...',
                successContent: 'Book marked as unread',
            })
            .books()
            .markUnread(id)
            .then(() => onDone(), () => {});
    }, [api]);

    return { confirmRecreate, confirmDelete, markRead, markUnread };
}
