import BookFullscreen from "@BooksBundle/components/books/BookFullscreen";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { BarButton, PartButton, StartButton, useOpenPart } from "@MangaBundle/components/reader/ReaderButtons";
import { Field } from "@MangaBundle/components/reader/ReaderSettings";
import useSeriesParts from "@MangaBundle/components/reader/useSeriesParts";
import partOptions from "@MangaBundle/utils/partOptions";
import {
    BookOutlined,
    CloseOutlined,
    DownOutlined,
    FileOutlined,
    LeftOutlined,
    PushpinFilled,
    PushpinOutlined,
    RightOutlined,
    StepBackwardOutlined,
    StepForwardOutlined,
    UpOutlined,
} from "@ant-design/icons";
import { Flex, Select, theme as antdTheme, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

/** Pixels, also taken from the pages when the panel is pinned */
export const PANEL_WIDTH = 320;

/** A selector keeps the focus after a choice or Escape, and with it the arrows and the space bar, which are for the pages */
const leaveSelector = () => document.activeElement?.blur();

const Selector = ({ onSelect, ...props }) => <Select
    showSearch={{ optionFilterProp: 'label' }}
    style={{ flex: 1, minWidth: 0 }}
    onSelect={value => {
        leaveSelector();
        onSelect(value);
    }}
    onKeyDown={event => event.key === 'Escape' && leaveSelector()}
    {...props}
/>;

/**
 * The page on the screen, between the buttons that turn: the left one goes to the page on the left. In the vertical
 * mode they go up and down.
 */
function PageSelector({ blocks, shown, count, rtl, vertical, act, goTo }) {
    const loading = count === 0;
    const [page] = shown;
    const [before, after] = vertical ? [
        { icon: <UpOutlined/>, label: 'Previous page', disabled: loading || page === 1, onClick: () => goTo(page - 1) },
        { icon: <DownOutlined/>, label: 'Next page', disabled: loading || page === count, onClick: () => goTo(page + 1) },
    ] : [
        { icon: <LeftOutlined/>, label: rtl ? 'Next page' : 'Previous page', disabled: loading, onClick: () => act('left') },
        { icon: <RightOutlined/>, label: rtl ? 'Previous page' : 'Next page', disabled: loading, onClick: () => act('right') },
    ];

    return <Flex gap={8}>
        <BarButton {...before}/>
        <Selector
            aria-label="Page"
            disabled={loading}
            value={loading ? null : page}
            options={blocks.map(block => ({ value: block[0], label: block.join('-') }))}
            labelRender={() => `${shown.join('-')} / ${count}`}
            onSelect={goTo}
        />
        <BarButton {...after}/>
    </Flex>;
}

/** The part being read, among the ones of its series, between the buttons for the ones before and after it */
function PartSelector({ part, partId, parts, loading, load, rtl }) {
    const openPart = useOpenPart();
    const options = React.useMemo(() => partOptions(parts ?? []), [parts]);
    const isOpen = part.id === partId;

    const previous = { other: isOpen ? part.previous : null, name: 'Previous' };
    const next = { other: isOpen ? part.next : null, name: 'Next' };
    const [left, right] = rtl ? [next, previous] : [previous, next];

    return <Flex gap={8}>
        <PartButton {...left} icon={<StepBackwardOutlined/>}/>
        <Selector
            aria-label="Volume or chapter"
            loading={loading}
            value={partId}
            options={options}
            // Before the list is there
            labelRender={({ label }) => label ?? (isOpen ? part.label : '')}
            notFoundContent={parts ? undefined : loading ? 'Loading...' : 'The list could not be loaded'}
            onOpenChange={open => open && load()}
            onSelect={openPart}
        />
        <PartButton {...right} icon={<StepForwardOutlined/>}/>
    </Flex>;
}

/**
 * The panel of a desktop, on the right: what is read, where, and the settings. It is over the pages, or next to them
 * when it is pinned.
 *
 * @param {Object} props
 * @param {?Object} props.part PartDetail; while another part loads, the one before it, so that the panel stays as it is
 * @param {number} props.partId the part of the address
 * @param {number[][]} props.blocks the pages shown together
 * @param {number[]} props.shown the pages on the screen
 * @param {number} props.count the pages of the part, 0 while it loads
 * @param {boolean} props.rtl the next page and the next part are on the left
 * @param {boolean} props.vertical
 * @param {boolean} props.hidden
 * @param {boolean} props.pinned
 * @param {(pinned: boolean) => void} props.onPin
 * @param {() => void} props.onClose
 * @param {boolean} props.atStart
 * @param {() => void} props.onStart back to the start of the part
 * @param {(action: string) => void} props.act see the views
 * @param {(page: number) => void} props.goTo
 * @param {React.ReactNode} props.settings SettingsFields
 */
export default function ReaderPanel({
    part, partId, blocks, shown, count, rtl, vertical, hidden, pinned, onPin, onClose, atStart, onStart, act, goTo, settings,
}) {
    const { token } = antdTheme.useToken();
    const { paths } = useLibrary();
    const panel = React.useRef(null);
    const { parts, loading, load } = useSeriesParts(part?.series.id ?? null, !hidden);

    // The focus a click leaves on a field takes the keys away from the pages. An open selector needs it
    const dropFocus = () => {
        const { activeElement } = document;
        if (panel.current?.contains(activeElement) && activeElement.getAttribute('aria-expanded') !== 'true') {
            activeElement.blur();
        }
    };

    return <aside
        ref={panel}
        aria-label="Reader"
        className={`manga-side${hidden ? ' is-hidden' : ''}`}
        style={{ width: PANEL_WIDTH, background: token.colorBgContainer, borderLeft: `1px solid ${token.colorBorderSecondary}` }}
        // After the click that follows: a label gives the focus to its field then. A slider may be released outside
        onPointerDown={() => window.addEventListener('pointerup', () => setTimeout(dropFocus), { once: true })}
    >
        {!atStart && <StartButton onClick={onStart}/>}
        <Flex vertical gap="large" className="manga-side-content">
            <Flex justify="space-between">
                <BarButton type="text" icon={<CloseOutlined/>} label="Close" onClick={onClose}/>
                <BarButton
                    type="text"
                    icon={pinned ? <PushpinFilled/> : <PushpinOutlined/>}
                    label={pinned ? 'Unpin' : 'Pin'}
                    onClick={() => onPin(!pinned)}
                />
            </Flex>
            {part && <>
                <Flex vertical gap={8}>
                    <Flex gap={10} align="baseline">
                        <BookOutlined/>
                        <Link to={paths.series(part.series.id)}>
                            <Typography.Title level={5} style={{ margin: 0, color: 'inherit' }}>{part.series.title}</Typography.Title>
                        </Link>
                    </Flex>
                    <Flex gap={10} align="baseline">
                        <FileOutlined/>
                        <Typography.Text>
                            {part.id === partId ? part.label : parts?.find(({ id }) => id === partId)?.label ?? '…'}
                        </Typography.Text>
                    </Flex>
                </Flex>
                <PageSelector blocks={blocks} shown={shown} count={count} rtl={rtl} vertical={vertical} act={act} goTo={goTo}/>
                <PartSelector part={part} partId={partId} parts={parts} loading={loading} load={load} rtl={rtl}/>
                {settings}
                {document.fullscreenEnabled && <Field label="Full screen">
                    <BookFullscreen/>
                </Field>}
            </>}
        </Flex>
    </aside>;
}
