import useStartOperation from "@BooksBundle/components/library/useStartOperation";
import ReplaceLockedCheckbox from "@CoreBundle/components/metadata/ReplaceLockedCheckbox";
import { App, Flex } from "antd";
import React from "react";

/**
 * "Refresh metadata" (admin) of some books, of a shelf or of the library: it asks first, then queues the operation. For a
 * shelf and for the library the series of the shelves are read again too, in an operation of their own. The pages of a
 * grid call it once and give it to their cards: here every step of an operation renders again who uses it.
 *
 * @returns {(name: string, what: {books?: number[], shelf?: string}, onStarted?: () => void, list?: React.ReactNode) => void}
 *          a stable function; name: of what is refreshed, in the question; what: see BooksAPI.refreshMetadata; list: the
 *          NameList of several books
 */
export default function useRefreshMetadata() {
    const { modal } = App.useApp();
    const start = useStartOperation();

    return React.useCallback((name, what, onStarted = () => {}, list = null) => {
        const hasSeries = !what.books && what.shelf !== 'none';
        let replaceLocked = false;
        modal.confirm({
            title: `Refresh the metadata of ${name}?`,
            content: hasSeries
                ? <Flex vertical gap={12}>
                    The metadata and the cover of each book are read again from its file, and the data of the series from MangaBaka. It goes on in the background.
                    <ReplaceLockedCheckbox onChange={checked => {
                        replaceLocked = checked;
                    }}/>
                </Flex>
                : <Flex vertical gap={12}>
                    {list}
                    The metadata and the cover of each book are read again from its file. It goes on in the background.
                </Flex>,
            okText: 'Refresh',
            onOk: () => start(api => api.books().refreshMetadata(hasSeries ? { ...what, replace_locked: replaceLocked } : what))
                .then(started => started && onStarted()),
        });
    }, [modal, start]);
}
