import useStartOperation from "@BooksBundle/components/library/useStartOperation";
import { App } from "antd";
import React from "react";

/**
 * "Refresh metadata" (admin) of some books, of a shelf or of the library: it asks first, then queues the operation. The
 * pages of a grid call it once and give it to their cards: here every step of an operation renders again who uses it.
 *
 * @returns {(name: string, what: {books?: number[], shelf?: string}, onStarted?: () => void) => void} a stable function;
 *          name: of what is refreshed, in the question; what: see BooksAPI.refreshMetadata
 */
export default function useRefreshMetadata() {
    const { modal } = App.useApp();
    const start = useStartOperation();

    return React.useCallback((name, what, onStarted = () => {}) => {
        modal.confirm({
            title: `Refresh the metadata of ${name}?`,
            content: 'The metadata and the cover of each book are read again from its file. It goes on in the background.',
            okText: 'Refresh',
            onOk: () => start(api => api.books().refreshMetadata(what)).then(started => started && onStarted()),
        });
    }, [modal, start]);
}
