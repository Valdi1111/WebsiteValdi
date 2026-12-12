import BookDetail from "@BooksBundle/components/library/detail/BookDetail";
import { BookDetailContext } from "@BooksBundle/components/library/detail/BookDetailContext";
import DetailDrawer from "@CoreBundle/components/detail/DetailDrawer";
import React from "react";
import { useLocation } from "react-router";

/**
 * The one book detail drawer of a library page, mounted by MainLayout around the page: every card opens it with
 * openBookDetail(id) instead of a modal of its own (a page lists hundreds of cards).
 *
 * - One book at a time: opening another book replaces the shown one. There is no stack, so no "Back".
 * - The content is keyed by each opening: it starts from scratch and loads the book again.
 * - It closes when the page changes (pathname): the library routes all render MainLayout at the same place, so
 *   React keeps this provider from one page to the next (the browser's back and forward buttons can change the page
 *   while the drawer is open).
 */
export default function BookDetailProvider({ children }) {
    // The shown book: {key, id}; kept while the drawer closes, so the content does not vanish during the animation
    const [target, setTarget] = React.useState(null);
    const [open, setOpen] = React.useState(false);
    // Read by afterOpenChange, which must see the latest value (not the one of its render)
    const openRef = React.useRef(false);
    const sequence = React.useRef(0);

    const openBookDetail = React.useCallback(id => {
        setTarget({ key: ++sequence.current, id: Number(id) });
        openRef.current = true;
        setOpen(true);
    }, []);

    const close = React.useCallback(() => {
        openRef.current = false;
        setOpen(false);
    }, []);

    const afterOpenChange = React.useCallback(opened => {
        // Not when another book was opened while the drawer was closing
        if (!opened && !openRef.current) {
            setTarget(null);
        }
    }, []);

    const value = React.useMemo(() => ({ openBookDetail }), [openBookDetail]);

    // The drawer belongs to the page it was opened from
    const { pathname } = useLocation();
    const shownPathname = React.useRef(pathname);
    React.useEffect(() => {
        if (shownPathname.current !== pathname) {
            shownPathname.current = pathname;
            close();
        }
    }, [pathname, close]);

    return (
        <BookDetailContext value={value}>
            {children}
            <DetailDrawer open={open} onClose={close} afterOpenChange={afterOpenChange}>
                {target && <BookDetail key={target.key} id={target.id} onClose={close} />}
            </DetailDrawer>
        </BookDetailContext>
    );
}
