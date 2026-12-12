import { PictureOutlined } from "@ant-design/icons";
import { Flex, Grid, Slider, Tooltip } from "antd";
import React from "react";

const STORAGE_KEY = "books.cardSize";
export const CARD_SIZE_MIN = 90;
// The thumbnails are 300 px wide (books_thumb): wider cards would only blur them
export const CARD_SIZE_MAX = 240;
const DEFAULT_MOBILE = 105;
const DEFAULT_DESKTOP = 150;

/**
 * Smallest width of the book cards (px), as the size slider sets it. The grids fill the page width with as many
 * cards of at least that width as fit, so the cards grow a little to leave no gap at the right.
 *
 * Kept per browser (localStorage) once the slider has moved; until then a default for phones and one for larger
 * screens. Every grid of the page reads the same value: the hook listens to the changes made by the others.
 *
 * @returns {[number, (size: number) => void]}
 */
export function useCardSize() {
    const screens = Grid.useBreakpoint();
    const [stored, setStored] = React.useState(() => {
        const value = Number(localStorage.getItem(STORAGE_KEY));
        return value >= CARD_SIZE_MIN && value <= CARD_SIZE_MAX ? value : null;
    });

    React.useEffect(() => {
        const onChange = event => setStored(event.detail);
        window.addEventListener(STORAGE_KEY, onChange);
        return () => window.removeEventListener(STORAGE_KEY, onChange);
    }, []);

    const setSize = React.useCallback(size => {
        localStorage.setItem(STORAGE_KEY, String(size));
        window.dispatchEvent(new CustomEvent(STORAGE_KEY, { detail: size }));
    }, []);

    return [stored ?? (screens.sm === false ? DEFAULT_MOBILE : DEFAULT_DESKTOP), setSize];
}

/**
 * The cover size slider of the toolbars, like Plex's: it changes the width of the cards of every grid.
 *
 * @param {number} [width] width of the slider (px)
 */
export function CardSizeSlider({ width = 110 }) {
    const [size, setSize] = useCardSize();
    return <Tooltip title="Cover size" placement="bottom">
        <Flex align="center" gap={6} style={{ width }}>
            <PictureOutlined style={{ fontSize: 12, opacity: 0.65 }}/>
            <Slider
                style={{ flex: 1, margin: '0 4px' }}
                min={CARD_SIZE_MIN}
                max={CARD_SIZE_MAX}
                step={5}
                value={size}
                onChange={setSize}
                tooltip={{ open: false }}
                aria-label="Cover size"
            />
            <PictureOutlined style={{ fontSize: 16, opacity: 0.65 }}/>
        </Flex>
    </Tooltip>;
}
