import BookFullscreen from "@BooksBundle/components/books/BookFullscreen";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { BarButton, PartButton, StartButton } from "@MangaBundle/components/reader/ReaderButtons";
import { typedPage } from "@MangaBundle/utils/place";
import { ArrowLeftOutlined, StepBackwardOutlined, StepForwardOutlined } from "@ant-design/icons";
import { Flex, Input, Slider, theme as antdTheme, Typography } from "antd";
import { useNavigate } from "react-router";
import React from "react";

/**
 * The bar over the top of the page: back to the series, the name of the part, the parts before and after it, the full
 * screen and the settings. It is there also while a part loads, so that the full screen stays from one to the next.
 *
 * @param {?Object} part PartDetail
 * @param {boolean} hidden
 * @param {React.ReactNode} settings
 */
export function ReaderHeader({ part, hidden, settings }) {
    const { token } = antdTheme.useToken();
    const navigate = useNavigate();
    const { paths } = useLibrary();

    return <Flex
        component="header"
        align="center"
        gap={8}
        className={`manga-bar is-top${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer, borderBottom: `1px solid ${token.colorBorderSecondary}` }}
    >
        <BarButton
            type="text"
            icon={<ArrowLeftOutlined/>}
            label="Back to the series"
            onClick={() => navigate(part ? paths.series(part.series.id) : paths.library)}
        />
        <div style={{ flex: 1, minWidth: 0, lineHeight: 1.3 }}>
            <Typography.Text strong ellipsis style={{ display: 'block' }}>{part?.label}</Typography.Text>
            <Typography.Text type="secondary" ellipsis style={{ display: 'block', fontSize: 12 }}>{part?.series.title}</Typography.Text>
        </div>
        <PartButton other={part?.previous} name="Previous" icon={<StepBackwardOutlined/>}/>
        <PartButton other={part?.next} name="Next" icon={<StepForwardOutlined/>}/>
        <BookFullscreen/>
        {settings}
    </Flex>;
}

/**
 * "12 / 153". A tap opens a field to type a page in its place: Enter goes there, and so does leaving the field, because
 * the keyboard of an iPhone for numbers has no Enter.
 *
 * @param {string} text the pages on the screen
 * @param {number} count
 * @param {(page: number) => void} goTo
 */
function PageCounter({ text, count, goTo }) {
    const [typing, setTyping] = React.useState(false);

    if (!typing) {
        return <BarButton type="text" onClick={() => setTyping(true)} style={{ fontVariantNumeric: 'tabular-nums' }}>
            {text} / {count}
        </BarButton>;
    }
    return <Input
        autoFocus
        inputMode="numeric"
        enterKeyHint="go"
        placeholder={text}
        aria-label={`Page, from 1 to ${count}`}
        // Safari zooms in on a field with a smaller text
        style={{ width: 100, fontSize: 16, textAlign: 'center' }}
        onKeyDown={event => {
            if (event.key === 'Enter') {
                event.currentTarget.blur();
            } else if (event.key === 'Escape') {
                setTyping(false);
            }
        }}
        onBlur={event => {
            const page = typedPage(event.target.value, count);
            setTyping(false);
            if (page !== null) {
                goTo(page);
            }
        }}
    />;
}

/**
 * The bar over the bottom of the page: the slider, whose page is shown when it is released, and below it the page
 * between the parts before and after.
 *
 * @param {Object} part PartDetail
 * @param {number[]} shown the pages on the screen
 * @param {number} count
 * @param {boolean} rtl the slider goes from right to left, and the next part is on the left
 * @param {boolean} hidden
 * @param {boolean} atStart
 * @param {(page: number) => void} goTo
 * @param {() => void} onStart
 */
export function ReaderFooter({ part, shown, count, rtl, hidden, atStart, goTo, onStart }) {
    const { token } = antdTheme.useToken();
    // The page under the finger
    const [dragged, setDragged] = React.useState(null);

    const previous = { other: part.previous, name: 'Previous' };
    const next = { other: part.next, name: 'Next' };
    const [left, right] = rtl ? [next, previous] : [previous, next];

    return <Flex
        component="footer"
        vertical
        gap={8}
        className={`manga-bar is-bottom${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer, borderTop: `1px solid ${token.colorBorderSecondary}` }}
    >
        {!atStart && <StartButton onClick={onStart}/>}
        <Slider
            min={1}
            max={count}
            value={dragged ?? shown[0]}
            onChange={setDragged}
            onChangeComplete={value => {
                setDragged(null);
                if (value !== shown[0]) {
                    goTo(value);
                }
            }}
            disabled={count < 2}
            // The arrows turn the pages, also with the focus on the handle
            keyboard={false}
            reverse={rtl}
            tooltip={{ open: dragged !== null }}
            ariaLabelForHandle="Page"
            style={{ margin: '4px 10px' }}
        />
        <Flex align="center" justify="space-between" gap={8}>
            <PartButton {...left} icon={<StepBackwardOutlined/>}>{left.name}</PartButton>
            {/* A turn of the page closes the field */}
            <PageCounter key={String(hidden)} text={String(dragged ?? shown.join('-'))} count={count} goTo={goTo}/>
            <PartButton {...right} icon={<StepForwardOutlined/>} iconPlacement="end">{right.name}</PartButton>
        </Flex>
    </Flex>;
}
