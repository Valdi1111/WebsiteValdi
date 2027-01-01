import Hint from "@CoreBundle/components/Hint";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import {
    FIT_BOTH, FIT_HEIGHT, FIT_WIDTH, NO_LIMIT, PAGE_LIMIT, STRIP_WIDTH,
} from "@MangaBundle/components/reader/useReaderSettings";
import { BOTTOM, HIDDEN, LEFT, LIGHT, NORMAL, RIGHT } from "@MangaBundle/utils/pageBlocks";
import { DIRECTIONS, LEFT_TO_RIGHT, MODES, nameOf, PAGES, RIGHT_TO_LEFT, STRIP } from "@MangaBundle/utils/readingModes";
import { SettingOutlined } from "@ant-design/icons";
import { Button, Checkbox, Drawer, Flex, Segmented, Slider, Typography } from "antd";
import React from "react";

export const Field = ({ label, hint, children }) => <Flex vertical gap="small">
    <Typography.Text strong>{label}</Typography.Text>
    {children}
    {hint && <Typography.Text type="secondary" style={{ fontSize: 12 }}>{hint}</Typography.Text>}
</Flex>;

const SINGLE = 'single';
const DOUBLE = 'double';

/** A limit in pixels, on or off */
const LimitRow = ({ label, limit }) => <Flex align="center" gap={8}>
    <Checkbox checked={limit.on} onChange={event => limit.setOn(event.target.checked)} style={{ width: 108 }}>{label}</Checkbox>
    <Slider
        min={PAGE_LIMIT.min}
        max={PAGE_LIMIT.max}
        step={50}
        value={limit.pixels}
        onChange={limit.setPixels}
        disabled={!limit.on}
        tooltip={{ open: false }}
        ariaLabelForHandle={`${label} in pixels`}
        style={{ flex: 1, marginBlock: 0 }}
    />
    <Typography.Text type="secondary" style={{ width: '7ch', textAlign: 'right', fontVariantNumeric: 'tabular-nums' }}>{limit.pixels} px</Typography.Text>
</Flex>;

/**
 * The settings of the reader (useReaderSettings).
 *
 * @param {Object} props
 * @param {Object} props.settings
 * @param {boolean} [props.withBar] the progress bar of a desktop has its own
 */
export function SettingsFields({ settings, withBar = false }) {
    const { automatic, vertical, rtl, isChosen, twoPages, stripWidth, bar, setBar } = settings;

    const automaticName = [
        nameOf(MODES, automatic.vertical ? STRIP : PAGES),
        nameOf(DIRECTIONS, automatic.rtl ? RIGHT_TO_LEFT : LEFT_TO_RIGHT),
    ].join(', ');

    const onDisplay = value => {
        settings.setStrip(value === STRIP);
        if (value !== STRIP) {
            settings.setTwoPages(value === DOUBLE);
        }
    };

    return <Flex vertical gap="large">
        <Field label="Pages" hint={!vertical && twoPages ? 'The shift is for this volume or chapter only. Two pages need a wide window, else there is one.' : undefined}>
            <Segmented
                block
                options={[{ value: SINGLE, label: 'Single' }, { value: DOUBLE, label: 'Double' }, { value: STRIP, label: 'Long strip' }]}
                value={vertical ? STRIP : twoPages ? DOUBLE : SINGLE}
                onChange={onDisplay}
            />
            {!vertical && twoPages && <Checkbox checked={settings.shifted} onChange={event => settings.setShifted(event.target.checked)}>
                Shift the pairs by one page
            </Checkbox>}
        </Field>
        <Field label="Direction">
            <Segmented
                block
                options={DIRECTIONS}
                value={rtl ? RIGHT_TO_LEFT : LEFT_TO_RIGHT}
                onChange={value => settings.setRtl(value === RIGHT_TO_LEFT)}
            />
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>
                {isChosen
                    ? <>Chosen for this series, in this browser. <Typography.Link onClick={settings.reset}>Back to automatic ({automaticName})</Typography.Link></>
                    : 'Automatic for this series.'}
            </Typography.Text>
        </Field>
        {vertical
            ? <Field label="Width" hint={`${stripWidth} pixels, or the whole window when it is narrower.`}>
                <Slider
                    min={STRIP_WIDTH.min}
                    max={STRIP_WIDTH.max}
                    step={50}
                    value={stripWidth}
                    onChange={settings.setStripWidth}
                    tooltip={{ open: false }}
                    ariaLabelForHandle="Width"
                />
            </Field>
            : <Field label="Image fit">
                <Segmented
                    block
                    options={[
                        { value: NO_LIMIT, label: 'No limit' },
                        { value: FIT_HEIGHT, label: 'Fit height' },
                        { value: FIT_WIDTH, label: 'Fit width' },
                        { value: FIT_BOTH, label: 'Fit both' },
                    ]}
                    value={settings.fitTo}
                    onChange={settings.setFitTo}
                    // Room for the four of them in the panel
                    styles={{ label: { paddingInline: 4 } }}
                />
                <LimitRow label="Max width" limit={settings.widthLimit}/>
                <LimitRow label="Max height" limit={settings.heightLimit}/>
            </Field>}
        {withBar && <>
            <Field label="Progress bar">
                <Segmented
                    block
                    options={[{ value: NORMAL, label: 'Normal' }, { value: LIGHT, label: 'Lightbar' }, { value: HIDDEN, label: 'Hidden' }]}
                    value={bar.style}
                    onChange={setBar.style}
                />
                {bar.style === HIDDEN && <Checkbox checked={bar.withNumber} onChange={event => setBar.withNumber(event.target.checked)}>
                    Show the page number
                </Checkbox>}
            </Field>
            <Field label="Position of the bar">
                <Segmented
                    block
                    options={[{ value: LEFT, label: 'Left' }, { value: BOTTOM, label: 'Bottom' }, { value: RIGHT, label: 'Right' }]}
                    value={bar.position}
                    onChange={setBar.position}
                />
            </Field>
        </>}
    </Flex>;
}

/**
 * The button of the top bar that opens the settings in a drawer.
 *
 * @param {React.ReactNode} children SettingsFields
 */
export default function ReaderSettings({ children }) {
    const [open, setOpen] = React.useState(false);
    const isMobile = useIsMobile();

    return <>
        <Hint title={open ? null : "Settings"}>
            <Button
                icon={<SettingOutlined/>}
                aria-label="Settings"
                // Without the focus, which comes back when the drawer closes: the space bar would open it again
                onMouseDown={event => event.preventDefault()}
                onClick={() => setOpen(true)}
            />
        </Hint>
        <Drawer
            title="Settings"
            placement="right"
            size={isMobile ? "100%" : undefined}
            closable={{ placement: 'end' }}
            open={open}
            onClose={() => setOpen(false)}
        >
            {children}
        </Drawer>
    </>;
}
