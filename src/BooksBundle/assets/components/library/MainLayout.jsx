import { BookOutlined, FolderOpenOutlined, GroupOutlined, HighlightOutlined, HomeOutlined } from "@ant-design/icons";
import { LAST_LIBRARY_PATHS } from "@BooksBundle/components/libraries/libraryPaths";
import BookAddDrawer from "@BooksBundle/components/library/add/BookAddDrawer";
import { BookAddContext } from "@BooksBundle/components/library/BookAddContext";
import BookDetailProvider from "@BooksBundle/components/library/detail/BookDetailProvider";
import BooksLive from "@BooksBundle/components/live/BooksLive";
import DashboardLayout from "@CoreBundle/components/dashboard/DashboardLayout";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrarySelector from "@CoreBundle/components/libraries/LibrarySelector";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import { Link, useLocation } from "react-router";
import React from "react";

/**
 * @param {{all: string, shelves: string, notes: string, files: string}} paths
 */
const navbarItems = paths => [
    {
        key: 0,
        label: <Link to="/">Home</Link>,
        pathname_regex: /^\/$/,
        icon: <HomeOutlined/>
    },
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
 * On a phone the names fit side by side only without their icons, closer to each other, with Home as an icon and a
 * shorter "All books": 360 px also have the library selector and the operations of the admins.
 *
 * @param {{all: string, shelves: string, notes: string, files: string}} paths with a stable reference
 */
function useNavbarItems(paths) {
    const isMobile = useIsMobile();
    return React.useMemo(() => {
        const items = navbarItems(paths);
        if (!isMobile) {
            return items;
        }
        const [home, all, ...others] = items.map(({ icon, ...item }) => ({ ...item, style: { paddingInline: 5 } }));
        return [
            { ...home, label: <Link to="/" aria-label="Home"><HomeOutlined/></Link> },
            { ...all, label: <Link to={paths.all}>Books</Link> },
            ...others,
        ];
    }, [paths, isMobile]);
}

/**
 * Layout of the home page, which is in no library: the navbar leads to the library shown last.
 */
export function HomeLayout({ children }) {
    return <BooksLive><DashboardLayout navbarItems={useNavbarItems(LAST_LIBRARY_PATHS)}>{children}</DashboardLayout></BooksLive>;
}

/**
 * Layout of the pages of a library: the navbar (Home, All books, Shelves, Notes, Files) with the library selector, the book detail
 * drawer and the "Add books" drawer, which the pages open from their toolbar (useBookAdd).
 */
export default function MainLayout({ children }) {
    const { paths } = useLibrary();
    const items = useNavbarItems(paths);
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
    return <BooksLive>
        <BookAddContext value={bookAdd}>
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
        </BookAddContext>
    </BooksLive>;
}
