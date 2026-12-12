import { useCardSize } from "@BooksBundle/components/library/list/useCardSize";
import { Button, Flex, Spin } from "antd";
import React from "react";

/**
 * Cards in a grid that fills its width: as many columns of at least the slider's width as fit (useCardSize).
 *
 * @param {React.ReactNode} children the cards
 * @param {number} [gap] space between the cards (px)
 */
export function CardGrid({ children, gap = 12 }) {
    const [size] = useCardSize();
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
 * A grid of cards with infinite scroll: when its end comes near the viewport (an IntersectionObserver on a marker
 * after the cards, which also sees the scroll of the page's own scrolling element), the next page is loaded. A
 * "Load more" button stays as a fallback below the grid.
 *
 * @param {React.ReactNode} children the cards
 * @param {boolean} hasMore
 * @param {boolean} loadingMore
 * @param {() => void} loadMore
 */
export default function BookGrid({ children, hasMore, loadingMore, loadMore }) {
    const marker = React.useRef(null);
    // The callback of the observer must see the latest state
    const latest = React.useRef({ hasMore, loadingMore, loadMore });
    latest.current = { hasMore, loadingMore, loadMore };

    React.useEffect(() => {
        if (!marker.current || typeof IntersectionObserver === 'undefined') {
            return;
        }
        const observer = new IntersectionObserver(entries => {
            const { hasMore, loadingMore, loadMore } = latest.current;
            if (entries.some(entry => entry.isIntersecting) && hasMore && !loadingMore) {
                loadMore();
            }
        }, { rootMargin: '600px 0px' });
        observer.observe(marker.current);
        return () => observer.disconnect();
    }, []);

    // A page that does not fill the screen leaves the marker in view: no new intersection comes, so check again
    React.useEffect(() => {
        if (!hasMore || loadingMore || !marker.current) {
            return;
        }
        const rect = marker.current.getBoundingClientRect();
        if (rect.top < window.innerHeight + 600) {
            loadMore();
        }
    }, [hasMore, loadingMore, loadMore, children]);

    return <>
        <CardGrid>{children}</CardGrid>
        <div ref={marker} style={{ height: 1 }}/>
        {(hasMore || loadingMore) && <Flex justify="center" style={{ padding: 16 }}>
            {loadingMore ? <Spin/> : <Button onClick={loadMore}>Load more</Button>}
        </Flex>}
    </>;
}
