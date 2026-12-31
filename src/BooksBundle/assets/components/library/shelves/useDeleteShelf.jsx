import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { formatCount } from "@CoreBundle/format-utils";
import { Alert, App } from "antd";
import React from "react";

/**
 * "Delete" of a shelf (admin), from its page and from the shelves index: it asks first. The books of a shelf whose folder
 * is gone from the disk go with it, the ones of any other shelf stay.
 *
 * @returns {(shelf: {id: number, name: string, missing: boolean}, missingCount: number, onDone: () => void) => void}
 *          missingCount: its books whose file is gone
 */
export default function useDeleteShelf() {
    const api = useBackendApi();
    const { modal } = App.useApp();

    return React.useCallback((shelf, missingCount, onDone) => modal.confirm({
        icon: <ExclamationCircleFilled/>,
        title: 'Delete this shelf?',
        content: <>
            <div>{shelf.name}</div>
            {shelf.missing && missingCount > 0
                ? <Alert
                    type="warning"
                    showIcon
                    style={{ marginTop: 8 }}
                    title={`${formatCount(missingCount, 'book')} that ${missingCount === 1 ? 'is' : 'are'} not on the disk any more ${missingCount === 1 ? 'goes' : 'go'} with it, with the positions, the bookmarks and the notes of every user.`}
                />
                : <div style={{ marginTop: 8 }}>Its books stay in the library, in "Not in shelves"; the files are not touched.</div>}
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
