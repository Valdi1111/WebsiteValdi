import BookFullscreen from "@BooksBundle/components/books/BookFullscreen";
import BookContents from "@BooksBundle/components/books/contents/BookContents";
import BookTitle from "@BooksBundle/components/books/displays/BookTitle";
import BookSettings from "@BooksBundle/components/books/settings/BookSettings";
import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { EditOutlined } from "@ant-design/icons";
import { Button, Flex, Layout, Tooltip, theme as antdTheme } from "antd";
import React from "react";
import { useNavigate, useParams } from "react-router";
import "./BookBars.css";

/**
 * The reader's header: contents, title, full screen and settings; for the books admins also "Edit EPUB", which opens
 * the book in the EPUB editor.
 */
export default function BookHeader() {
    const { token: { colorBgContainer, colorBorderSecondary } } = antdTheme.useToken();
    const { bookId } = useParams();
    const { paths } = useLibrary();
    const navigate = useNavigate();
    const isAdmin = useIsBooksAdmin();
    const { barsClass } = useBook();

    return <Layout.Header id="book-header" className={barsClass} style={{
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: 8,
        padding: 10,
        height: 'auto',
        background: colorBgContainer,
        borderBottom: `1px solid ${colorBorderSecondary}`,
    }}>
        <BookContents/>
        <BookTitle/>
        <Flex gap={8} align="center">
            {isAdmin && <Tooltip title="Edit EPUB">
                <Button icon={<EditOutlined/>} aria-label="Edit EPUB" onClick={() => navigate(paths.bookEdit(bookId))}/>
            </Tooltip>}
            <BookFullscreen/>
            <BookSettings/>
        </Flex>
    </Layout.Header>;

}
