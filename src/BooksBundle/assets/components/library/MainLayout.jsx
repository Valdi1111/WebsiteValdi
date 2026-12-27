import { BookOutlined, FolderOpenOutlined, GroupOutlined, HighlightOutlined } from "@ant-design/icons";
import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import LibrarySelector from "@BooksBundle/components/libraries/LibrarySelector";
import useManageLibrariesItem from "@BooksBundle/components/libraries/useManageLibrariesItem";
import BookAddDrawer from "@BooksBundle/components/library/add/BookAddDrawer";
import { BookAddContext } from "@BooksBundle/components/library/BookAddContext";
import BookDetailProvider from "@BooksBundle/components/library/detail/BookDetailProvider";
import { useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { Link, useLocation } from "react-router";
import React from "react";

/**
 * @param {import("@BooksBundle/components/libraries/libraryPaths").LibraryPaths} paths
 */
const navbarItems = paths => [
    {
        key: 1,
        label: <Link to={paths.all}>All books</Link>,
        pathname_regex: /^\/libraries\/\d+\/all$/,
        icon: <BookOutlined/>
    },
    {
        key: 2,
        label: <Link to={paths.shelves}>Shelves</Link>,
        // "Not in shelves" is a pseudo-shelf of the index
        pathname_regex: /^\/libraries\/\d+\/shelves(?:\/(?:\d+|none))?$/,
        icon: <GroupOutlined/>
    },
    {
        key: 3,
        label: <Link to={paths.notes}>Notes</Link>,
        pathname_regex: /^\/libraries\/\d+\/notes$/,
        icon: <HighlightOutlined/>
    },
    {
        key: 4,
        label: <Link to={paths.files}>Files</Link>,
        // With the open folder after it
        pathname_regex: /^\/libraries\/\d+\/files(\/|$)/,
        icon: <FolderOpenOutlined/>
    },
];

/**
 * Layout of the pages of a library: the navbar (All books, Shelves, Notes, Files) with the library selector, the book detail
 * drawer and the "Add books" drawer, which the pages open from their toolbar (useBookAdd).
 */
export default function MainLayout({ children }) {
    const { paths } = useLibrary();
    const isMobile = useIsMobile();
    // On a phone the names fit side by side only without their icons
    const items = React.useMemo(() => navbarItems(paths).map(({ icon, ...item }) => isMobile ? item : { ...item, icon }), [paths, isMobile]);
    const manageItem = useManageLibrariesItem();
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
                navbarItems={items}
                navbarExtra={<LibrarySelector/>}
                dropdownItems={manageItem}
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
