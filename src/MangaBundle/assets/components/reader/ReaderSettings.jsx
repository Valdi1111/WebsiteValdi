import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { AUTOMATIC, READING_MODE_LABELS, VERTICAL } from "@MangaBundle/utils/readingModes";
import { SettingOutlined } from "@ant-design/icons";
import { Button, Drawer, Flex, Radio, Segmented, Slider, Switch, Typography } from "antd";
import React from "react";

export const VERTICAL_WIDTH = { min: 400, max: 2000, default: 800 };

const Field = ({ label, hint, children }) => <Flex vertical gap="small">
    <Typography.Text strong>{label}</Typography.Text>
    {children}
    {hint && <Typography.Text type="secondary" style={{ fontSize: 12 }}>{hint}</Typography.Text>}
</Flex>;

/**
 * The settings of the reader, kept in this browser: the reading mode for each series, the others for all of them.
 *
 * @param {Object} props
 * @param {string} props.choice the mode the user has chosen for this series, or `auto`
 * @param {string} props.mode the one used now
 * @param {string} props.automaticMode the one used without a choice
 * @param {(mode: ?string) => void} props.setChoice null for `auto`
 * @param {boolean} props.fitWidth
 * @param {(fitWidth: boolean) => void} props.setFitWidth
 * @param {boolean} props.twoPages
 * @param {(twoPages: boolean) => void} props.setTwoPages
 * @param {number} props.verticalWidth
 * @param {(width: number) => void} props.setVerticalWidth
 */
export default function ReaderSettings({
    choice, mode, automaticMode, setChoice, fitWidth, setFitWidth, twoPages, setTwoPages, verticalWidth, setVerticalWidth,
}) {
    const [open, setOpen] = React.useState(false);
    const isMobile = useIsMobile();

    return <>
        <Button
            icon={<SettingOutlined/>}
            title="Settings"
            aria-label="Settings"
            // Without the focus, which comes back when the drawer closes: the space bar would open it again
            onMouseDown={event => event.preventDefault()}
            onClick={() => setOpen(true)}
        />
        <Drawer
            title="Settings"
            placement="right"
            size={isMobile ? "100%" : undefined}
            closable={{ placement: 'end' }}
            open={open}
            onClose={() => setOpen(false)}
        >
            <Flex vertical gap="large">
                <Field label="Reading mode" hint="For this series, in this browser.">
                    <Radio.Group
                        vertical
                        value={choice}
                        onChange={event => setChoice(event.target.value === AUTOMATIC ? null : event.target.value)}
                        options={Object.entries(READING_MODE_LABELS).map(([value, label]) => ({
                            value,
                            label: value === AUTOMATIC ? `${label} (${READING_MODE_LABELS[automaticMode].toLowerCase()})` : label,
                        }))}
                    />
                </Field>
                {mode === VERTICAL
                    ? <Field label="Width" hint={`${verticalWidth} pixels, or the whole window when it is narrower.`}>
                        <Slider
                            min={VERTICAL_WIDTH.min}
                            max={VERTICAL_WIDTH.max}
                            step={50}
                            value={verticalWidth}
                            onChange={setVerticalWidth}
                            tooltip={{ open: false }}
                            ariaLabelForHandle="Width"
                        />
                    </Field>
                    : <>
                        <Field label="Fit the page to">
                            <Segmented
                                block
                                options={[{ value: false, label: 'Height' }, { value: true, label: 'Width' }]}
                                value={fitWidth}
                                onChange={setFitWidth}
                            />
                        </Field>
                        <Field label="Two pages side by side" hint="Only in a wide window.">
                            <Switch checked={twoPages} onChange={setTwoPages} style={{ alignSelf: 'flex-start' }} aria-label="Two pages side by side"/>
                        </Field>
                    </>}
            </Flex>
        </Drawer>
    </>;
}
