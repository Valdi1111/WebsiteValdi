import { blockAt, blockGap } from "@MangaBundle/utils/pageBlocks";
import useElementSize from "@MangaBundle/utils/useElementSize";
import { theme as antdTheme } from "antd";
import React from "react";

/**
 * The progress on a desktop: a line of blocks at the bottom of the pages, filled up to the one on the screen. Under the
 * pointer it grows, says which page each block is, and a click goes there. The keyboard has the selector of the panel.
 *
 * @param {number[][]} blocks the pages of each block
 * @param {number[]} shown the pages on the screen, one of the blocks
 * @param {number} count the pages of the part
 * @param {boolean} rtl the first page is on the right
 * @param {(page: number) => void} goTo
 */
export default function PageBlocks({ blocks, shown, count, rtl, goTo }) {
    const { token } = antdTheme.useToken();
    const bar = React.useRef(null);
    const size = useElementSize(bar);
    const [hovered, setHovered] = React.useState(null);

    const current = blocks.findIndex(([first]) => first === shown[0]);
    const indexOf = event => {
        const { left, width } = bar.current.getBoundingClientRect();
        return blockAt(event.clientX - left, width, blocks.length, rtl);
    };
    const direction = { flexDirection: rtl ? 'row-reverse' : 'row' };

    return <div
        ref={bar}
        className="manga-blocks"
        aria-hidden="true"
        onPointerMove={event => setHovered(indexOf(event))}
        onPointerLeave={() => setHovered(null)}
        onClick={event => goTo(blocks[indexOf(event)][0])}
    >
        {blocks[hovered] && <span
            className="manga-blocks-page"
            style={{
                [rtl ? 'right' : 'left']: `clamp(24px, ${(hovered + 0.5) / blocks.length * 100}%, calc(100% - 24px))`,
                transform: `translateX(${rtl ? 50 : -50}%)`,
                background: token.colorBgSpotlight,
                color: token.colorTextLightSolid,
            }}
        >
            {blocks[hovered].join('-')}
        </span>}
        <div className="manga-blocks-bar" style={{ background: token.colorBgContainer, color: token.colorText }}>
            <div className="manga-blocks-ends" style={direction}>
                <span>{shown.join('-')}</span>
                <span>{count}</span>
            </div>
            <div className="manga-blocks-line" style={{ ...direction, gap: size ? blockGap(size.width, blocks.length) : 0 }}>
                {blocks.map(([first], index) => <div
                    key={first}
                    style={{ background: index <= current ? token.colorPrimary : token.colorFill }}
                />)}
            </div>
        </div>
    </div>;
}
