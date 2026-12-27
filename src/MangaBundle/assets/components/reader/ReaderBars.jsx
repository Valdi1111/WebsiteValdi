import BookFullscreen from "@BooksBundle/components/books/BookFullscreen";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import {
    ArrowLeftOutlined,
    DownOutlined,
    LeftOutlined,
    RightOutlined,
    StepBackwardOutlined,
    StepForwardOutlined,
    UpOutlined,
} from "@ant-design/icons";
import { Button, Flex, Slider, theme as antdTheme, Typography } from "antd";
import { useNavigate } from "react-router";
import React from "react";

// Without the focus after a click: the space bar would press the button again, instead of turning the page
const keepFocus = event => event.preventDefault();

const BarButton = ({ label, ...props }) => <Button title={label} aria-label={label} onMouseDown={keepFocus} {...props}/>;

/**
 * The bar over the top of the page: back to the series, the name of the part, the parts before and after it, the full
 * screen and the settings. It is there also while a part loads, so that the full screen stays from one to the next.
 *
 * @param {?Object} part PartDetail
 * @param {boolean} hidden
 * @param {React.ReactNode} settings
 */
export function ReaderHeader({ part, hidden, settings }) {
    const { token } = antdTheme.useToken();
    const navigate = useNavigate();
    const { paths } = useLibrary();

    const toPart = (other, name, icon) => <BarButton
        icon={icon}
        label={other ? `${name}: ${other.label}` : name}
        disabled={!other}
        // Back in the browser leads to the series, not through the parts that were read
        onClick={() => navigate(paths.part(other.id), { replace: true })}
    />;

    return <Flex
        component="header"
        align="center"
        gap={8}
        className={`manga-bar is-top${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer, borderBottom: `1px solid ${token.colorBorderSecondary}` }}
    >
        <BarButton
            type="text"
            icon={<ArrowLeftOutlined/>}
            label="Back to the series"
            onClick={() => navigate(part ? paths.series(part.series.id) : paths.library)}
        />
        <div style={{ flex: 1, minWidth: 0, lineHeight: 1.3 }}>
            <Typography.Text strong ellipsis style={{ display: 'block' }}>{part?.label}</Typography.Text>
            <Typography.Text type="secondary" ellipsis style={{ display: 'block', fontSize: 12 }}>{part?.series.title}</Typography.Text>
        </div>
        {toPart(part?.previous, 'Previous', <StepBackwardOutlined/>)}
        {toPart(part?.next, 'Next', <StepForwardOutlined/>)}
        <BookFullscreen/>
        {settings}
    </Flex>;
}

/**
 * The bar over the bottom of the page: the page and the slider, between the buttons that turn. The pages change when
 * the slider is released.
 *
 * @param {number[]} shown the pages on the screen
 * @param {number} count
 * @param {boolean} rtl the slider goes from right to left
 * @param {boolean} vertical the buttons go up and down
 * @param {boolean} hidden
 * @param {(action: string) => void} act see the views
 * @param {(page: number) => void} goTo
 */
export function ReaderFooter({ shown, count, rtl, vertical, hidden, act, goTo }) {
    const { token } = antdTheme.useToken();
    // The page under the finger
    const [dragged, setDragged] = React.useState(null);
    const page = dragged ?? shown[0];

    return <Flex
        component="footer"
        align="center"
        gap={8}
        className={`manga-bar is-bottom${hidden ? ' is-hidden' : ''}`}
        style={{ background: token.colorBgContainer, borderTop: `1px solid ${token.colorBorderSecondary}` }}
    >
        {vertical
            ? <BarButton icon={<UpOutlined/>} label="Up" onClick={() => act('previous')}/>
            : <BarButton icon={<LeftOutlined/>} label={rtl ? 'Next page' : 'Previous page'} onClick={() => act('left')}/>}
        <Slider
            min={1}
            max={count}
            value={page}
            onChange={setDragged}
            onChangeComplete={value => {
                setDragged(null);
                if (value !== shown[0]) {
                    goTo(value);
                }
            }}
            disabled={count < 2}
            // The arrows turn the pages, also with the focus on the handle
            keyboard={false}
            reverse={rtl}
            tooltip={{ open: dragged !== null }}
            ariaLabelForHandle="Page"
            style={{ flex: 1, margin: '0 10px' }}
        />
        <Typography.Text style={{ minWidth: `${String(count).length * 2 + 3}ch`, textAlign: 'center', fontVariantNumeric: 'tabular-nums' }}>
            {dragged ?? shown.join('-')} / {count}
        </Typography.Text>
        {vertical
            ? <BarButton icon={<DownOutlined/>} label="Down" onClick={() => act('next')}/>
            : <BarButton icon={<RightOutlined/>} label={rtl ? 'Previous page' : 'Next page'} onClick={() => act('right')}/>}
    </Flex>;
}
