import BookFullscreen from "@BooksBundle/components/books/BookFullscreen";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { ThinBlocks } from "@MangaBundle/components/reader/PageBlocks";
import PartSelect from "@MangaBundle/components/reader/PartSelect";
import { BarButton, PartButton, StartButton } from "@MangaBundle/components/reader/ReaderButtons";
import useSeriesParts from "@MangaBundle/components/reader/useSeriesParts";
import { typedPage } from "@MangaBundle/utils/place";
import { StepBackwardOutlined, StepForwardOutlined, UnorderedListOutlined } from "@ant-design/icons";
import { Flex, Input, theme as antdTheme, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * The bar over the top of the page: the full screen, the name of the part and of its series, which leads to the series,
 * the list of the parts and the settings. It is there also while a part loads, so that the full screen stays from one to
 * the next.
 *
 * @param {?Object} part PartDetail
 * @param {number} partId the part of the address
 * @param {?{id: number}} series while another part loads, the one of the part before it
 * @param {boolean} hidden
 * @param {React.ReactNode} settings
 */
export function ReaderHeader({ part, partId, series, hidden, settings }) {
    const { token } = antdTheme.useToken();
    const { paths } = useLibrary();
    const list = useSeriesParts(series?.id ?? null, !hidden);
    const select = React.useRef(null);

    return <Flex
        component="header"
        align="center"
        gap={8}
        className={`manga-bar is-top${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer, borderBottom: `1px solid ${token.colorBorderSecondary}` }}
    >
        <BookFullscreen/>
        <div style={{ flex: 1, minWidth: 0, lineHeight: 1.3 }}>
            {/* As wide as the names: a tap on the empty part of the bar must not leave the reader */}
            {part && <Link to={paths.series(part.series.id)} style={{ display: 'block', width: 'fit-content', maxWidth: '100%' }}>
                <Typography.Text strong ellipsis style={{ display: 'block' }}>{part.label}</Typography.Text>
                <Typography.Text type="secondary" ellipsis style={{ display: 'block', fontSize: 12 }}>{part.series.title}</Typography.Text>
            </Link>}
        </div>
        <PartSelect
            // A turn of the page closes it
            key={String(hidden)}
            ref={select}
            className="manga-part-list"
            style={{ width: 32, height: 32 }}
            partId={partId}
            {...list}
            // Closed with its button it would keep the focus, and the keys are for the pages
            onOpenChange={open => (open ? list.load() : select.current?.blur())}
            disabled={!series}
            // The keyboard would cover the list
            showSearch={false}
            suffixIcon={<UnorderedListOutlined/>}
            // A long name is cut: a wider list would go out of the screen
            popupMatchSelectWidth={260}
            placement="bottomRight"
        />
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
 * The bar over the bottom of the page: the page, between the buttons for the parts before and after. The line of the
 * progress is on top of it, and stays when the bar hides.
 *
 * @param {Object} part PartDetail
 * @param {number[][]} blocks the pages shown together
 * @param {number[]} shown the pages on the screen
 * @param {number} count
 * @param {boolean} rtl the next part is on the left
 * @param {boolean} hidden
 * @param {boolean} atStart
 * @param {(page: number) => void} goTo
 * @param {() => void} onStart
 */
export function ReaderFooter({ part, blocks, shown, count, rtl, hidden, atStart, goTo, onStart }) {
    const { token } = antdTheme.useToken();

    const previous = { other: part.previous, name: 'Previous' };
    const next = { other: part.next, name: 'Next' };
    const [left, right] = rtl ? [next, previous] : [previous, next];

    return <Flex
        component="footer"
        align="center"
        justify="space-between"
        gap={8}
        className={`manga-bar is-bottom${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer }}
    >
        <ThinBlocks blocks={blocks} shown={shown} rtl={rtl}/>
        {!atStart && <StartButton onClick={onStart}/>}
        <PartButton {...left} icon={<StepBackwardOutlined/>}/>
        {/* A turn of the page closes the field */}
        <PageCounter key={String(hidden)} text={shown.join('-')} count={count} goTo={goTo}/>
        <PartButton {...right} icon={<StepForwardOutlined/>}/>
    </Flex>;
}
