import { rowEnds, scrollTarget } from "@CoreBundle/components/dashboard/rowScroll";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { LeftOutlined, RightOutlined } from "@ant-design/icons";
import { Button, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * A row of cards as wide as the page, which scrolls sideways: with the finger, or with the two arrows at its top right,
 * which a phone does not have.
 *
 * @param {string} title
 * @param {string} [to] address the title leads to
 * @param {number} itemWidth width of a card (px)
 * @param {React.ReactNode} children the cards, each with its key
 */
export default function DashboardRow({ title, to, itemWidth, children }) {
    const isMobile = useIsMobile();
    const gap = usePageGap(12);
    const scroller = React.useRef(null);
    const [{ start, end }, setEnds] = React.useState({ start: true, end: true });

    const update = React.useCallback(() => {
        const ends = rowEnds(scroller.current);
        setEnds(previous => (previous.start === ends.start && previous.end === ends.end ? previous : ends));
    }, []);
    // After every render: the cards may be others, or have another width
    React.useLayoutEffect(update);
    React.useEffect(() => {
        const observer = new ResizeObserver(update);
        observer.observe(scroller.current);
        return () => observer.disconnect();
    }, [update]);

    const move = direction => scroller.current.scrollTo({
        left: scrollTarget(scroller.current, itemWidth, gap, direction),
        behavior: 'smooth',
    });

    return <section style={{ minWidth: 0 }}>
        <Flex align="center" justify="space-between" gap={8} style={{ marginBottom: 8 }}>
            <Typography.Title level={5} ellipsis style={{ margin: 0, minWidth: 0 }}>
                {to ? <Link to={to} style={{ color: 'inherit' }}>{title}</Link> : title}
            </Typography.Title>
            {!isMobile && <Flex gap={4} style={{ flexShrink: 0 }}>
                <Button type="text" size="small" icon={<LeftOutlined/>} disabled={start} onClick={() => move(-1)} aria-label={`${title}: scroll left`}/>
                <Button type="text" size="small" icon={<RightOutlined/>} disabled={end} onClick={() => move(1)} aria-label={`${title}: scroll right`}/>
            </Flex>}
        </Flex>
        <div
            ref={scroller}
            onScroll={update}
            style={{
                display: 'flex',
                gap,
                overflowX: 'auto',
                scrollbarWidth: 'none',
                // At its ends a swipe does not become the "back" of the browser
                overscrollBehaviorX: 'contain',
            }}
        >
            {React.Children.map(children, card => <div style={{ flex: `0 0 ${itemWidth}px`, minWidth: 0 }}>{card}</div>)}
        </div>
    </section>;
}
