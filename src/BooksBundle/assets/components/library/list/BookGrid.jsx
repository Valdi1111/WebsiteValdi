import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useCardSize } from "@BooksBundle/components/library/list/useCardSize";
import { Button, Flex, Spin } from "antd";
import React from "react";

/**
 * Cards in a grid that fills its width: as many columns of at least the slider's width as fit (useCardSize).
 *
 * @param {React.ReactNode} children the cards
 */
export function CardGrid({ children }) {
    const [size] = useCardSize();
    const gap = usePageGap(12);
    return <div
        style={{
            display: 'grid',
            gridTemplateColumns: `repeat(auto-fill, minmax(min(${size}px, 100%), 1fr))`,
            gap: `${gap + 4}px ${gap}px`,
        }}
    >
        {children}
    </div>;
}

/**
 * The nearest ancestor that scrolls vertically, or null (the viewport)
 * @param {?HTMLElement} element
 * @returns {?HTMLElement}
 */
function scrollParent(element) {
    for (let parent = element?.parentElement; parent; parent = parent.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(parent).overflowY)) {
            return parent;
        }
    }
    return null;
}

/**
 * A list with infinite scroll: when its end comes within 600 px of the visible area (an
 * IntersectionObserver on a marker after the items, rooted on the page's own scrolling element), the next page is
 * loaded. A
 * "Load more" button stays below the list; after a failed page it is the only way on (`stalled`), so an error does
 * not repeat by itself.
 *
 * @param {React.ReactNode} children the items
 * @param {number} itemCount how many items are shown
 * @param {boolean} hasMore
 * @param {boolean} loadingMore
 * @param {boolean} [stalled] the last page failed: no automatic loading
 * @param {() => void} loadMore
 */
export function InfiniteList({ children, itemCount, hasMore, loadingMore, stalled = false, loadMore }) {
    const marker = React.useRef(null);
    const autoLoad = hasMore && !stalled && !loadingMore;
    // The callback of the observer must see the latest state
    const latest = React.useRef({ autoLoad, loadMore });
    latest.current = { autoLoad, loadMore };

    React.useEffect(() => {
        if (!marker.current || typeof IntersectionObserver === 'undefined') {
            return;
        }
        // Rooted on the scrolling element: with the viewport as root, the margin would not reach inside its clip
        const observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting) && latest.current.autoLoad) {
                latest.current.loadMore();
            }
        }, { root: scrollParent(marker.current), rootMargin: '600px 0px' });
        observer.observe(marker.current);
        return () => observer.disconnect();
    }, []);

    // A page that does not fill the screen leaves the marker in view: no new intersection comes, so check again
    // once the cards of the last page are shown
    React.useEffect(() => {
        if (!autoLoad || !marker.current) {
            return;
        }
        const root = scrollParent(marker.current);
        const bottom = root ? root.getBoundingClientRect().bottom : window.innerHeight;
        if (marker.current.getBoundingClientRect().top < bottom + 600) {
            loadMore();
        }
    }, [autoLoad, itemCount, loadMore]);

    return <>
        {children}
        <div ref={marker} style={{ height: 1 }}/>
        {(hasMore || loadingMore) && <Flex justify="center" style={{ padding: 16 }}>
            {loadingMore ? <Spin/> : <Button onClick={loadMore}>{stalled ? 'Try again' : 'Load more'}</Button>}
        </Flex>}
    </>;
}

/**
 * A grid of cards with infinite scroll (InfiniteList, which has the other props).
 *
 * @param {React.ReactNode} children the cards
 */
export default function BookGrid({ children, ...list }) {
    return <InfiniteList {...list}>
        <CardGrid>{children}</CardGrid>
    </InfiniteList>;
}
