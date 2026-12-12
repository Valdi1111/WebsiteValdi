import { BookOutlined, FolderOpenOutlined, GroupOutlined, PlusOutlined } from "@ant-design/icons";
import BookAddDrawer from "@BooksBundle/components/library/BookAddDrawer";
import BookDetailProvider from "@BooksBundle/components/library/detail/BookDetailProvider";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { Link, useLocation } from "react-router";
import React from "react";

export default function MainLayout({ children }) {
    const [addOpen, setAddOpen] = React.useState(false);

    // The library routes all render MainLayout at the same place, so React keeps it from one page to the next: the
    // "Add book" drawer closes when the page changes (the browser's back and forward buttons)
    const { pathname } = useLocation();
    const shownPathname = React.useRef(pathname);
    React.useEffect(() => {
        if (shownPathname.current !== pathname) {
            shownPathname.current = pathname;
            setAddOpen(false);
        }
    }, [pathname]);

    // The book detail drawer wraps the page: the cards open it (BookDetailProvider)
    return <BookDetailProvider>
        <PageLayout
            navbarItems={[
                {
                    key: 1,
                    label: <Link to="/library/all">All books</Link>,
                    pathname_regex: /^\/library\/all$/,
                    icon: <BookOutlined/>
                },
                {
                    key: 2,
                    label: <Link to="/library/shelves">Shelves</Link>,
                    pathname_regex: /^\/library\/shelves(?:\/\d+)?$/,
                    icon: <GroupOutlined/>
                },
                {
                    key: 3,
                    label: <Link to="/library/not-in-shelves">Not in shelves</Link>,
                    pathname_regex: /^\/library\/not-in-shelves$/,
                    icon: <BookOutlined/>
                },
                {
                    key: 4,
                    label: <Link to="/files">Files</Link>,
                    pathname_regex: /^\/files$/,
                    icon: <FolderOpenOutlined/>
                },
            ]}
            dropdownItems={[
                {
                    key: 'addBook',
                    label: 'Add book',
                    icon: <PlusOutlined/>,
                    onClick: () => setAddOpen(true)
                },
            ]}
            childrenPre={<BookAddDrawer open={addOpen} setOpen={setAddOpen}/>}
            children={children}
        />
    </BookDetailProvider>;

}
