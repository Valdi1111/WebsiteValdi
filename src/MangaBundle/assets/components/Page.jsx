import { useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import React from "react";

/**
 * The content of a page of the site: it scrolls inside the layout, below the navbar.
 *
 * @param {React.ReactNode} children
 * @param {React.ReactNode} [footer] stays under the content (the bar of a selection). It comes first in the document, so
 *        the keyboard reaches it before the content
 */
export default function Page({ children, footer }) {
    const isMobile = useIsMobile();
    return <div style={{ display: 'flex', flexDirection: 'column', width: '100%', minWidth: 0, overflow: 'hidden' }}>
        {footer && <div style={{ order: 1, flexShrink: 0, padding: isMobile ? '6px 10px' : '8px 24px' }}>{footer}</div>}
        <div style={{ flex: 1, minHeight: 0, overflowY: 'auto', padding: isMobile ? '12px 10px' : '16px 24px' }}>
            {children}
        </div>
    </div>;
}
