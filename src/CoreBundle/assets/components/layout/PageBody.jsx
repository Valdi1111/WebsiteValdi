import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import React from "react";

/**
 * The content of a page: it scrolls below the navbar, or below the fixed header of the page. On a phone it leaves only a
 * thin edge around the cards, the same on every page (usePageGap gives the same space between the cards).
 *
 * @param {React.ReactNode} children
 * @param {React.ReactNode} [footer] stays under the content (the bar of a selection). It comes first in the document, so
 *        the keyboard reaches it before the content. A page that shows it only at times passes `false` meanwhile: without
 *        the prop the content would mount again when the footer appears
 * @param {number|string} [padding] on the wider screens
 * @param {React.Ref<HTMLDivElement>} [ref] the scrolling element
 */
export default function PageBody({ children, footer, padding = 24, ref }) {
    const isMobile = useIsMobile();
    const gap = usePageGap(padding);
    const body = <div
        ref={ref}
        style={{
            flex: 1,
            width: '100%',
            minWidth: 0,
            minHeight: 0,
            boxSizing: 'border-box',
            // What is placed out of the flow in the content scrolls with it: else the document would be as long as the
            // content, with a scrollbar of its own next to this one
            position: 'relative',
            overflowY: 'auto',
            padding: gap,
        }}
    >
        {children}
    </div>;
    if (footer === undefined) {
        return body;
    }
    return <div style={{ display: 'flex', flexDirection: 'column', width: '100%', minWidth: 0, overflow: 'hidden' }}>
        {footer && <div style={{ order: 1, flexShrink: 0, padding: isMobile ? '6px 8px' : '8px 24px' }}>{footer}</div>}
        {body}
    </div>;
}
