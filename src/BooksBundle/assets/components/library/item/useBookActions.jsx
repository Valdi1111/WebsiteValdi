import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { App } from "antd";
import React from "react";

/**
 * The admin actions on one book, shared by the "…" menu of its card and the header of its detail drawer. Each asks
 * for a confirmation first, then shows a loading message that becomes the success or the error toast. The library
 * pages learn the change from Mercure (book:recreate, book:remove), not from here.
 *
 * @returns {{
 *     confirmRecreate: (id: number, title: ?string, onDone?: () => void) => void,
 *     confirmDelete: (id: number, title: ?string, onDone?: () => void) => void,
 * }} onDone runs after the action succeeded (not when it failed or was cancelled)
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

    const confirmDelete = React.useCallback((id, title, onDone = () => {}) => {
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: 'Are you sure you want to delete this book?',
            content: title,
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

    return { confirmRecreate, confirmDelete };
}
