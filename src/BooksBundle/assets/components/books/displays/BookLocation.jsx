import BookPercentage from "@BooksBundle/components/books/displays/BookPercentage";
import { useBook } from "@BooksBundle/components/books/BookContext";
import Hint from "@CoreBundle/components/Hint";
import { Button, InputNumber, Popover, Space, Typography } from "antd";
import React from "react";

/**
 * "12 of 345 · 3%": the page and the percentage. A click opens "Go to page", which takes the same numbers.
 */
export default function BookLocation() {
    const { location, ready, seekToPage } = useBook();
    const [open, setOpen] = React.useState(false);
    const page = (location.current ?? 0) + 1;
    // The number typed: InputNumber corrects it (1 to the last page) right before Enter or the click on "Go"
    const typedRef = React.useRef(page);

    // A click on the book moves the focus into its iframe, and the popover would not see it
    React.useEffect(() => {
        if (!open) {
            return;
        }
        const close = () => setOpen(false);
        window.addEventListener('blur', close);
        return () => window.removeEventListener('blur', close);
    }, [open]);

    const go = () => {
        setOpen(false);
        if (typedRef.current) {
            seekToPage(typedRef.current);
        }
    };

    return <Hint title={open ? null : "Go to page"}><Popover
        open={open}
        onOpenChange={opened => {
            typedRef.current = page;
            setOpen(opened);
        }}
        trigger="click"
        title="Go to page"
        destroyOnHidden
        content={<Space.Compact>
            <InputNumber
                autoFocus
                min={1}
                max={location.total}
                precision={0}
                controls={false}
                inputMode="numeric"
                defaultValue={page}
                onFocus={event => event.target.select()}
                onChange={value => {
                    typedRef.current = value;
                }}
                onPressEnter={go}
                onKeyDown={event => {
                    if (event.key === 'Escape') {
                        setOpen(false);
                    }
                }}
                aria-label={`Page, from 1 to ${location.total}`}
                style={{ width: 90 }}
            />
            <Space.Addon>of {location.total}</Space.Addon>
            <Button type="primary" onClick={go}>Go</Button>
        </Space.Compact>}
    >
        <Button type="text" size="small" disabled={!ready} style={{ maxWidth: '100%' }}>
            <Typography.Text
                id="book-location"
                ellipsis
                disabled={!ready}
                // As wide as the last page ("345 of 345 · 100%"), so that the slider next to it does not move
                style={{ minWidth: `${String(location.total).length * 2 + 10}ch`, fontVariantNumeric: 'tabular-nums' }}
            >
                {page} of {location.total} · <BookPercentage/>
            </Typography.Text>
        </Button>
    </Popover></Hint>;
}
