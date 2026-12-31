import PageBody from "@CoreBundle/components/layout/PageBody";
import useBookBulkActions from "@BooksBundle/components/library/item/useBookBulkActions";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import { CheckSquareOutlined } from "@ant-design/icons";
import { Button } from "antd";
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
 * While an admin selects, a button that selects the books of the page that are gone from the disk (and nothing else), to
 * delete them together.
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {Object[]} books the books of the page
 */
export function SelectMissingButton({ selection, books }) {
    const isAdmin = useIsBooksAdmin();
    const missing = isAdmin && selection.selecting ? books.filter(book => book.missing).map(book => book.id) : [];
    if (missing.length === 0) {
        return null;
    }
    return <Button size="small" style={{ marginBottom: 12 }} onClick={() => selection.replace(missing)}>
        Select the missing ({missing.length.toLocaleString()})
    </Button>;
}

/**
 * The bar of the selected books, with their actions (useBookBulkActions)
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {Object[]} books the books loaded, which "Select all" selects
 * @param {?number} [total] how many there would be with every page loaded; the bar says it when they are more
 * @param {(action: Object) => void} run see useBulkAction
 * @param {() => void} reload
 */
function BookSelectionBar({ selection, books, total = null, run, reload }) {
    const isMobile = useIsMobile();
    const actions = useBookBulkActions({ selection, run, reload });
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
 * A page of books, with the bar of the selection under it while books are being selected: nothing moves when it
 * appears, and it stays in view. The other props are the ones of BookSelectionBar.
 */
export default function SelectableBooksPage({ children, ...props }) {
    return <PageBody padding="16px 24px" footer={props.selection.selecting && <BookSelectionBar {...props}/>}>
        {children}
    </PageBody>;
}
