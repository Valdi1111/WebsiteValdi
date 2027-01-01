// Theme constants
import { theme } from "antd";
export const THEME = 'theme';

export const THEMES = {
    light: {
        name: 'Light',
        antd: theme.defaultAlgorithm,
        // The background that antd gives to a tag without a color is the gray of the page, where it cannot be seen. A
        // transparent one is darker than what is behind it, on the page and on a card
        components: { Tag: { defaultBg: 'rgba(0, 0, 0, 0.08)' } },
    },
    dark: {
        name: 'Dark',
        antd: theme.darkAlgorithm,
    },
}
