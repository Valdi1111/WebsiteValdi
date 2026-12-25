import BookLocation from "@BooksBundle/components/books/displays/BookLocation";
import BookChapter from "@BooksBundle/components/books/displays/BookChapter";
import BookJumpBack from "@BooksBundle/components/books/displays/BookJumpBack";
import BookSlider from "@BooksBundle/components/books/displays/BookSlider";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { LeftOutlined, RightOutlined } from "@ant-design/icons";
import { Button, Layout, theme as antdTheme } from "antd";
import React from "react";
import "./BookFooter.css";

/**
 * The reader's footer: the page turns at the two ends, the page and percentage ("Go to page" on click) with the slider
 * in the left half, the chapter in the right one. On small screens the slider has a row of its own and the chapter is
 * hidden (BookFooter.css).
 */
export default function BookFooter() {
    const { token: { colorBgContainer, colorBorderSecondary } } = antdTheme.useToken();
    const { turnLeft, turnRight } = useBook();

    return <Layout.Footer id="book-footer" style={{
        background: colorBgContainer,
        borderTop: `1px solid ${colorBorderSecondary}`,
    }}>
        <BookJumpBack/>
        <Button color="default" variant="filled" icon={<LeftOutlined/>} onClick={turnLeft} style={{ flexShrink: 0 }}/>
        <div id="book-footer-progress">
            <div id="book-footer-location">
                <BookLocation/>
            </div>
            <div id="book-footer-slider">
                <BookSlider/>
            </div>
        </div>
        <div id="book-footer-chapter">
            <BookChapter/>
        </div>
        <Button color="default" variant="filled" icon={<RightOutlined/>} onClick={turnRight} style={{ flexShrink: 0 }}/>
    </Layout.Footer>;

}
