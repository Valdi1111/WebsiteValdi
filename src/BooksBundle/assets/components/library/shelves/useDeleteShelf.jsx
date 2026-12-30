import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { App } from "antd";
import React from "react";

/**
 * "Delete" of a shelf (admin), from its page and from the shelves index: it asks first.
 *
 * @returns {(shelf: {id: number, name: string}, onDone: () => void) => void}
 */
export default function useDeleteShelf() {
    const api = useBackendApi();
    const { modal } = App.useApp();

    return React.useCallback((shelf, onDone) => modal.confirm({
        icon: <ExclamationCircleFilled/>,
        title: 'Delete this shelf?',
        content: <>
            <div>{shelf.name}</div>
            <div style={{ marginTop: 8 }}>Its books stay in the library, in "Not in shelves"; the files are not touched.</div>
        </>,
        okText: 'Delete',
        okButtonProps: { danger: true },
        onOk: () => api
            .withLoadingMessage({
                key: 'shelf-delete-loader',
                loadingContent: 'Deleting shelf...',
                successContent: 'Shelf deleted',
            })
            .shelves()
            .delete(shelf.id)
            .then(() => onDone()),
    }), [api, modal]);
}
