import BookLocation from "@BooksBundle/components/books/displays/BookLocation";
import BookChapter from "@BooksBundle/components/books/displays/BookChapter";
import BookJumpBack from "@BooksBundle/components/books/displays/BookJumpBack";
import BookNextVolume from "@BooksBundle/components/books/displays/BookNextVolume";
import BookSlider from "@BooksBundle/components/books/displays/BookSlider";
import BookTimeLeft from "@BooksBundle/components/books/displays/BookTimeLeft";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { DownOutlined, LeftOutlined, RightOutlined, UpOutlined } from "@ant-design/icons";
import { Button, Layout, theme as antdTheme } from "antd";
import React from "react";
import "./BookBars.css";
import "./BookFooter.css";

/**
 * The reader's footer: the page turns at the two ends, the page and percentage ("Go to page" on click), the slider, the
 * chapter and the reading time left. It follows the text above it: with two columns it is in two halves, the slider in
 * the left one and the chapter in the right one; with one column it is as wide as the text, and the slider takes the
 * room it finds. In the continuous scroll the arrows go up and down. On small screens the slider has a row of its own
 * and the chapter is hidden (BookFooter.css). Above it, when there is something to offer: "Back to page N" and, at the
 * end of the book, the next volume.
 */
export default function BookFooter() {
    const { token: { colorBgContainer, colorBorderSecondary } } = antdTheme.useToken();
    const { turnLeft, turnRight, turnPage, rtl, pageLayout, barsClass } = useBook();
    const [before, after] = pageLayout?.scrolled ? [
        { icon: <UpOutlined/>, label: "Up", onClick: () => turnPage(-1) },
        { icon: <DownOutlined/>, label: "Down", onClick: () => turnPage(1) },
    ] : [
        { icon: <LeftOutlined/>, label: rtl ? "Next page" : "Previous page", onClick: turnLeft },
        { icon: <RightOutlined/>, label: rtl ? "Previous page" : "Next page", onClick: turnRight },
    ];
    const button = ({ icon, label, onClick }) => <Button
        color="default"
        variant="filled"
        icon={icon}
        aria-label={label}
        onClick={onClick}
        // Without the focus after a click: the space bar would press it again, instead of turning the page
        onMouseDown={event => event.preventDefault()}
        style={{ flexShrink: 0 }}
    />;

    return <Layout.Footer
        id="book-footer"
        className={`${barsClass} ${pageLayout?.columns === 1 ? 'one-column' : ''}`}
        style={{
            background: colorBgContainer,
            borderTop: `1px solid ${colorBorderSecondary}`,
            '--book-text-width': `${pageLayout?.textWidth ?? 0}px`,
        }}
    >
        <div id="book-over-footer">
            <BookJumpBack/>
            <BookNextVolume/>
        </div>
        {button(before)}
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
            <BookTimeLeft/>
        </div>
        {button(after)}
    </Layout.Footer>;
}
