import useBookBulkActions from "@BooksBundle/components/library/item/useBookBulkActions";
import { useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import { formatCount } from "@CoreBundle/format-utils";
import { CheckSquareOutlined, FileExclamationOutlined } from "@ant-design/icons";
import { Alert, Button } from "antd";
import React from "react";

/**
 * The pieces of the selection shared by the pages with a grid of books (All books, a shelf). The selection itself is
 * a useSelection of the page, over the books it shows: one that leaves the page leaves the selection.
 */

/**
 * "Select" in the toolbar: the only way to begin on a phone, where the cards have no hover. On again, it ends the
 * selection.
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {boolean} [disabled] nothing to select
 */
export function SelectBooksButton({ selection, disabled = false }) {
    const isMobile = useIsMobile();
    return <Button
        icon={<CheckSquareOutlined/>}
        type={selection.selecting ? 'primary' : 'default'}
        disabled={disabled && !selection.selecting}
        onClick={selection.selecting ? selection.stop : selection.start}
        aria-label="Select books"
        aria-pressed={selection.selecting}
    >
        {isMobile ? null : 'Select'}
    </Button>;
}

/**
 * After a "Check files" that found some: how many books of the page have no file, with a button that selects them (and
 * nothing else), to delete them together.
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {Object[]} books the books of the page
 * @param {Set<number>} missingFiles see useFileCheck
 * @param {boolean} [hasMore] the page has books not loaded yet
 */
export function MissingBooksAlert({ selection, books, missingFiles, hasMore = false }) {
    const missing = missingFiles.size === 0 ? [] : books.filter(book => missingFiles.has(book.id)).map(book => book.id);
    if (missing.length === 0) {
        return null;
    }
    return <Alert
        type="warning"
        showIcon
        icon={<FileExclamationOutlined/>}
        style={{ marginBottom: 12 }}
        title={`${formatCount(missing.length, 'book')} without file${hasMore ? ' among the ones loaded' : ' here'}`}
        description={hasMore ? 'There may be others further down: only the books loaded so far can be selected.' : null}
        action={<Button size="small" onClick={() => selection.replace(missing)}>Select missing</Button>}
    />;
}

/**
 * The bar of the selected books, with their actions (useBookBulkActions)
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {Object[]} books the books loaded, which "Select all" selects
 * @param {?number} [total] how many there would be with every page loaded; the bar says it when they are more
 * @param {(action: Object) => void} run see useBulkAction
 * @param {() => void} reload
 * @param {(ids: number[]) => void} forgetMissing
 */
function BookSelectionBar({ selection, books, total = null, run, reload, forgetMissing }) {
    const isMobile = useIsMobile();
    const actions = useBookBulkActions({ selection, run, reload, forgetMissing });
    const partial = total !== null && total > books.length;

    return <SelectionBar
        label={`${selection.count.toLocaleString()} selected`}
        note={partial && `${books.length.toLocaleString()} loaded of ${total.toLocaleString()}`}
        actions={actions}
        onSelectAll={() => selection.add(books.map(book => book.id))}
        selectAllLabel={partial && !isMobile ? 'Select all the loaded ones' : 'Select all'}
        allSelected={books.length > 0 && books.every(book => selection.keys.has(book.id))}
        onClear={selection.clear}
        onCancel={selection.stop}
        compact={isMobile}
        autoFocus={selection.started}
        ariaLabel="Selected books"
    />;
}

/**
 * A page of books that scrolls inside the layout, with the bar of the selection under it while books are being
 * selected: nothing moves when it appears, and it stays in view. The bar comes first in the document, so the keyboard
 * reaches it before the cards. The other props are the ones of BookSelectionBar.
 */
export default function SelectableBooksPage({ children, ...props }) {
    const isMobile = useIsMobile();
    return <div style={{ display: 'flex', flexDirection: 'column', width: '100%', minWidth: 0, overflow: 'hidden' }}>
        {props.selection.selecting && <div style={{ order: 1, flexShrink: 0, padding: isMobile ? '6px 10px' : '8px 24px' }}>
            <BookSelectionBar {...props}/>
        </div>}
        <div style={{ flex: 1, minHeight: 0, overflowY: 'auto', padding: isMobile ? '12px 10px' : '16px 24px' }}>
            {children}
        </div>
    </div>;
}
