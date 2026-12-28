import { BOTTOM, blockAt, blockGap, HIDDEN, isAtBar, LIGHT } from "@MangaBundle/utils/pageBlocks";
import useElementSize from "@MangaBundle/utils/useElementSize";
import { theme as antdTheme } from "antd";
import React from "react";

/** Also seen over a white page */
const NOT_READ = 'rgb(128 128 128 / 45%)';

/**
 * The progress on a desktop: a line of blocks at the bottom of the pages, or on a side, one for each page or for the two
 * side by side. The pointer at the line sees which page a block is, and a click goes there. The keyboard has the selector
 * of the panel.
 *
 * - `normal`: filled up to the page on the screen, which is brighter. It grows under the pointer, with the page on the
 *   screen and the last one at its ends.
 * - `light`: only the block of the page on the screen, and it never grows.
 * - `hidden`: the normal one, there only while the pointer is near its side.
 *
 * @param {Object} props
 * @param {number[][]} props.blocks the pages of each block
 * @param {number[]} props.shown the pages on the screen, one of the blocks
 * @param {number} props.count the pages of the part
 * @param {boolean} props.rtl at the bottom, the first page is on the right
 * @param {string} props.style
 * @param {string} props.position
 * @param {boolean} props.withNumber "12 / 153" while the bar is hidden
 * @param {(page: number) => void} props.goTo
 */
export default function PageBlocks({ blocks, shown, count, rtl, style, position, withNumber, goTo }) {
    const { token } = antdTheme.useToken();
    const bar = React.useRef(null);
    const line = React.useRef(null);
    const size = useElementSize(line);
    // The block next to the pointer, null while the pointer is not at the bar
    const [pointed, setPointed] = React.useState(null);

    const onSide = position !== BOTTOM;
    const reversed = rtl && !onSide;
    const open = pointed !== null && style !== LIGHT;
    const current = blocks.findIndex(([first]) => first === shown[0]);
    const length = (onSide ? size?.height : size?.width) ?? 0;

    const blockOf = ({ clientX, clientY }) => {
        const { left, top, width, height } = line.current.getBoundingClientRect();
        return onSide ? blockAt(clientY - top, height, blocks.length, false) : blockAt(clientX - left, width, blocks.length, reversed);
    };

    // The bar is hidden, or too thin to be reached: the pages tell where the pointer is
    const onMove = React.useRef(null);
    onMove.current = event => {
        const area = bar.current.parentElement.getBoundingClientRect();
        const reached = isAtBar(event, area, position, style, pointed !== null);
        setPointed(reached ? blockOf(event) : null);
    };
    React.useEffect(() => {
        const pages = bar.current.parentElement;
        const move = event => onMove.current(event);
        const leave = () => setPointed(null);
        pages.addEventListener('pointermove', move);
        pages.addEventListener('pointerleave', leave);
        return () => {
            pages.removeEventListener('pointermove', move);
            pages.removeEventListener('pointerleave', leave);
        };
    }, []);

    const colorOf = index => {
        if (index === current) {
            return { background: token.colorPrimary };
        }
        if (style === LIGHT) {
            return { background: index === pointed ? token.colorPrimaryHover : NOT_READ };
        }
        return index < current ? { background: token.colorPrimary, opacity: 0.6 } : { background: NOT_READ };
    };
    // The numbers have the same room for every page: the blocks do not move
    const digits = String(count).length;
    const numberStyle = { minWidth: `${blocks.some(block => block.length > 1) ? digits * 2 + 1 : digits}ch` };
    const place = `${(pointed + 0.5) / blocks.length * 100}%`;

    return <>
        <div
            ref={bar}
            className={['manga-blocks', `is-${position}`, reversed && 'is-reversed', open && 'is-open', style === HIDDEN && !open && 'is-hidden'].filter(Boolean).join(' ')}
            style={{ flexDirection: onSide ? 'column' : reversed ? 'row-reverse' : 'row', background: open ? token.colorBgContainer : undefined, color: token.colorText }}
            aria-hidden="true"
            onClick={event => goTo(blocks[blockOf(event)][0])}
        >
            <span className="manga-blocks-number" style={numberStyle}>{shown.join('-')}</span>
            <div className="manga-blocks-track">
                <div
                    ref={line}
                    className="manga-blocks-line"
                    style={{ flexDirection: onSide ? 'column' : reversed ? 'row-reverse' : 'row', gap: blockGap(length, blocks.length) }}
                >
                    {blocks.map(([first], index) => <div key={first} style={colorOf(index)}/>)}
                </div>
                {blocks[pointed] && <span
                    className="manga-blocks-page"
                    style={{
                        [onSide ? 'top' : reversed ? 'right' : 'left']: place,
                        background: token.colorBgSpotlight,
                        color: token.colorTextLightSolid,
                    }}
                >
                    {blocks[pointed].join('-')}
                </span>}
            </div>
            <span className="manga-blocks-number" style={numberStyle}>{count}</span>
        </div>
        {style === HIDDEN && withNumber && !open && <span className={`manga-page-number is-${position}`}>{shown.join('-')} / {count}</span>}
    </>;
}
