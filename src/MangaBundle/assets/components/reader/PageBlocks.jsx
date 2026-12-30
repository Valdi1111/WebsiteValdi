import { BOTTOM, blockAt, blockGap, HIDDEN, isNearBar, LIGHT, lightOver } from "@MangaBundle/utils/pageBlocks";
import useElementSize from "@MangaBundle/utils/useElementSize";
import { theme as antdTheme } from "antd";
import React from "react";

/** Also seen over a white page */
const NOT_READ = 'rgb(128 128 128 / 45%)';

/** Filled up to the page on the screen, which is brighter */
const colorOfBlock = (index, current, { colorPrimary }) => {
    if (index === current) {
        return { background: colorPrimary };
    }
    return index < current ? { background: colorPrimary, opacity: 0.6 } : { background: NOT_READ };
};

const blockShown = (blocks, shown) => blocks.findIndex(([first]) => first === shown[0]);

/**
 * The progress on a phone: a very thin line with the same blocks, without numbers, only to be looked at. It is on top of
 * the bar at the bottom, and stays at the bottom of the screen when that bar hides (Reader.css).
 *
 * @param {Object} props the ones of PageBlocks
 */
export function ThinBlocks({ blocks, shown, rtl }) {
    const { token } = antdTheme.useToken();
    const line = React.useRef(null);
    const size = useElementSize(line);
    const current = blockShown(blocks, shown);
    // In pixels of the screen, which are smaller on a phone: many pages have a gap too
    const ratio = window.devicePixelRatio;

    return <div
        ref={line}
        className="manga-thin-blocks"
        style={{ flexDirection: rtl ? 'row-reverse' : 'row', gap: blockGap((size?.width ?? 0) * ratio, blocks.length) / ratio }}
        aria-hidden="true"
    >
        {blocks.map(([first], index) => <div key={first} style={colorOfBlock(index, current, token)}/>)}
    </div>;
}

/**
 * The progress on a desktop: a line of blocks at the bottom of the pages, or on a side, one for each page or for the two
 * side by side. The pointer near its side sees which page a block is, and a click on the line goes there. The keyboard has
 * the selector of the panel.
 *
 * - `normal`: filled up to the page on the screen, which is brighter. It grows when the pointer is near, with the page
 *   on the screen and the last one at its ends.
 * - `light`: filled up to the same page, thinner, over a shadow, and it never grows. A light with the numbers of the
 *   pages goes up from the block of the page on the screen, and from the one next to the pointer.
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
    // The block next to the pointer, null while the pointer is not near the bar
    const [pointed, setPointed] = React.useState(null);

    const onSide = position !== BOTTOM;
    const reversed = rtl && !onSide;
    const withLights = style === LIGHT;
    const open = pointed !== null && !withLights;
    const current = blockShown(blocks, shown);
    const length = (onSide ? size?.height : size?.width) ?? 0;

    const blockOf = ({ clientX, clientY }) => {
        const { left, top, width, height } = line.current.getBoundingClientRect();
        return onSide ? blockAt(clientY - top, height, blocks.length, false) : blockAt(clientX - left, width, blocks.length, reversed);
    };

    // The bar is hidden, or too thin to be reached: the pages tell where the pointer is
    const onMove = React.useRef(null);
    onMove.current = event => {
        const area = bar.current.parentElement.getBoundingClientRect();
        setPointed(isNearBar(event, area, position) ? blockOf(event) : null);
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

    const colorOf = index => (withLights && index !== current
        ? { background: index === pointed ? '#fff' : index < current ? token.colorPrimary : 'rgb(255 255 255 / 45%)' }
        : colorOfBlock(index, current, token));
    // The numbers have the same room for every page: the blocks do not move
    const digits = String(count).length;
    const numberStyle = { minWidth: `${blocks.some(block => block.length > 1) ? digits * 2 + 1 : digits}ch` };
    const place = `${(pointed + 0.5) / blocks.length * 100}%`;

    const lightOf = index => {
        const shortest = blocks[index].length * (onSide ? 18 : digits * 8 + 8);
        return { index, ...lightOver(index, length, blocks.length, shortest) };
    };
    const lights = [];
    if (withLights && length > 0) {
        if (blocks[pointed] && pointed !== current) {
            lights.push(lightOf(pointed));
        }
        // Thin blocks next to each other: the one under the pointer hides it
        const own = current < 0 ? null : lightOf(current);
        if (own && !lights.some(({ start, length: size }) => start < own.start + own.length - 1 && own.start < start + size - 1)) {
            lights.push(own);
        }
    }

    return <>
        <div
            ref={bar}
            className={['manga-blocks', `is-${position}`, reversed && 'is-reversed', open && 'is-open', withLights && 'is-light', withLights && pointed !== null && 'is-reached', style === HIDDEN && !open && 'is-hidden'].filter(Boolean).join(' ')}
            style={{ flexDirection: onSide ? 'column' : reversed ? 'row-reverse' : 'row', background: open ? token.colorBgContainer : undefined, color: token.colorText }}
            aria-hidden="true"
            onClick={event => goTo(blocks[blockOf(event)][0])}
        >
            {!withLights && <span className="manga-blocks-number" style={numberStyle}>{shown.join('-')}</span>}
            <div className="manga-blocks-track">
                <div
                    ref={line}
                    className="manga-blocks-line"
                    style={{ flexDirection: onSide ? 'column' : reversed ? 'row-reverse' : 'row', gap: blockGap(length, blocks.length) }}
                >
                    {blocks.map(([first], index) => <div key={first} style={colorOf(index)}/>)}
                </div>
                {lights.map(({ index, start, length: size }) => <span
                    key={index}
                    className="manga-blocks-light"
                    style={onSide ? { top: start, height: size, flexDirection: 'column' } : { [reversed ? 'right' : 'left']: start, width: size, flexDirection: reversed ? 'row-reverse' : 'row' }}
                >
                    {blocks[index].map(page => <span key={page}>{page}</span>)}
                </span>)}
                {open && blocks[pointed] && <span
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
            {!withLights && <span className="manga-blocks-number" style={numberStyle}>{count}</span>}
        </div>
        {style === HIDDEN && withNumber && <span className={`manga-page-number is-${position}`} style={{ visibility: open ? 'hidden' : undefined }}>
            {shown.join('-')} / {count}
        </span>}
    </>;
}
