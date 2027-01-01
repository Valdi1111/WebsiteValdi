import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import useRefreshMetadata from "@BooksBundle/components/library/item/useRefreshMetadata";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { BOOK_REQUESTS_AT_ONCE } from "@BooksBundle/constants";
import NameList from "@CoreBundle/components/selection/NameList";
import { formatCount } from "@CoreBundle/format-utils";
import { CheckOutlined, DeleteOutlined, RedoOutlined, UndoOutlined } from "@ant-design/icons";
import { Alert, Typography } from "antd";
import React from "react";

const nameOf = book => book.book_metadata?.title || book.url;

/**
 * The actions on the selected books: mark as read and as unread, and for the admins Refresh metadata
 * (useRefreshMetadata), which leaves the selection once it is queued, and Delete.
 *
 * The other three send the request of the single book (useBookActions) once per book, a few at a time, in the dialog of
 * useBulkAction. The books done leave the selection, the others stay in it. At the end the list is loaded again once:
 * nothing is published for the reading status, and the page holds back the updates of Delete.
 *
 * @param {Object} options
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} options.selection
 * @param {(action: import("@CoreBundle/components/selection/useBulkAction").BulkAction) => void} options.run
 * @param {() => void} options.reload loads the list of the page again
 * @returns {import("@CoreBundle/components/selection/SelectionBar").BarAction[]}
 */
export default function useBookBulkActions({ selection, run, reload }) {
    const api = useBackendApi();
    const isAdmin = useIsBooksAdmin();
    const refreshMetadata = useRefreshMetadata();

    const { items } = selection;
    const count = formatCount(items.length, 'book');
    const them = items.length === 1 ? 'it' : 'them';

    const start = action => run({
        items,
        atOnce: BOOK_REQUESTS_AT_ONCE,
        noun: 'book',
        nameOf,
        ...action,
        onFinish: ({ done }) => {
            selection.finish(done.map(book => book.id));
            reload();
        },
    });

    const mark = (status, request, where) => start({
        task: book => request(book.id),
        past: `marked as ${status}`,
        doing: amount => `Marking ${formatCount(amount, 'book')} as ${status}`,
        confirm: {
            title: `Mark ${count} as ${status}?`,
            okText: `Mark as ${status}`,
            description: <Typography.Text type="secondary">
                Your progress in {them} goes to the {where} and your saved position is cleared. Your bookmarks and notes stay.
            </Typography.Text>,
        },
    });

    const remove = () => {
        const unsaved = items.filter(book => book.edit_dirty).length;
        start({
            task: book => api.books().delete(book.id),
            past: 'deleted',
            doing: amount => `Deleting ${formatCount(amount, 'book')}`,
            confirm: {
                title: `Delete ${count}?`,
                okText: 'Delete',
                danger: true,
                description: <Alert
                    type="warning"
                    showIcon
                    title={items.length === 1
                        ? 'Only the record is deleted: the .epub file stays on disk'
                        : 'Only the records are deleted: the .epub files stay on disk'}
                    description={<>
                        The reading position, the bookmarks and the notes of every reader in {items.length === 1 ? 'this book' : 'these books'} are
                        lost for good: adding the file again does not bring them back.
                        {unsaved > 0 && ` So are the changes of ${formatCount(unsaved, 'book')} not saved in the EPUB editor.`}
                    </>}
                />,
            },
        });
    };

    const nothing = items.length === 0 ? 'Select a book first' : null;
    const actions = [
        { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, onClick: () => mark('read', api.books().markRead, 'end') },
        { key: 'markUnread', label: 'Mark as unread', icon: <UndoOutlined/>, onClick: () => mark('unread', api.books().markUnread, 'start') },
    ];
    if (isAdmin) {
        actions.push(
            {
                key: 'refresh',
                label: 'Refresh metadata',
                icon: <RedoOutlined/>,
                onClick: () => refreshMetadata(
                    count,
                    { books: items.map(book => book.id) },
                    selection.stop,
                    <NameList items={items} nameOf={nameOf}/>,
                ),
            },
            { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: remove },
        );
    }
    return actions.map(action => ({ ...action, disabledReason: nothing }));
}
