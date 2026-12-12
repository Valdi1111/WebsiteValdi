import { BookOutlined, FolderOpenOutlined, GroupOutlined } from "@ant-design/icons";
import BookAddDrawer from "@BooksBundle/components/library/add/BookAddDrawer";
import { BookAddContext } from "@BooksBundle/components/library/BookAddContext";
import BookDetailProvider from "@BooksBundle/components/library/detail/BookDetailProvider";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { Link, useLocation } from "react-router";
import React from "react";

const NAVBAR_ITEMS = [
    {
        key: 1,
        label: <Link to="/library/all">All books</Link>,
        pathname_regex: /^\/library\/all$/,
        icon: <BookOutlined/>
    },
    {
        key: 2,
        label: <Link to="/library/shelves">Shelves</Link>,
        // "Not in shelves" is a pseudo-shelf of the index
        pathname_regex: /^\/library\/shelves(?:\/(?:\d+|none))?$/,
        icon: <GroupOutlined/>
    },
    {
        key: 4,
        label: <Link to="/files">Files</Link>,
        pathname_regex: /^\/files$/,
        icon: <FolderOpenOutlined/>
    },
];

/**
 * Layout of the library pages: the navbar (All books, Shelves, Files), the book detail drawer and the "Add books"
 * drawer, which the pages open from their toolbar (useBookAdd).
 */
export default function MainLayout({ children }) {
    // {folder} while the "Add books" drawer is open (folder null for the whole library), null when closed
    const [addTarget, setAddTarget] = React.useState(null);

    // The library routes all render MainLayout at the same place, so React keeps it from one page to the next: the
    // "Add books" drawer closes when the page changes (the browser's back and forward buttons)
    const { pathname } = useLocation();
    const shownPathname = React.useRef(pathname);
    React.useEffect(() => {
        if (shownPathname.current !== pathname) {
            shownPathname.current = pathname;
            setAddTarget(null);
        }
    }, [pathname]);

    const bookAdd = React.useMemo(() => ({
        openBookAdd: (folder = null) => setAddTarget({ folder: folder || null }),
    }), []);

    // The book detail drawer wraps the page: the cards open it (BookDetailProvider)
    return <BookAddContext value={bookAdd}>
        <BookDetailProvider>
            <PageLayout
                navbarItems={NAVBAR_ITEMS}
                childrenPre={<BookAddDrawer
                    open={addTarget !== null}
                    folder={addTarget?.folder ?? null}
                    onClose={() => setAddTarget(null)}
                />}
                children={children}
            />
        </BookDetailProvider>
    </BookAddContext>;
}
