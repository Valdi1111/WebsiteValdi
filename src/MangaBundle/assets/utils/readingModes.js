/** The reading modes of a series (ReadingMode on the server) */
export const AUTOMATIC = 'auto';
export const RIGHT_TO_LEFT = 'rtl';
export const LEFT_TO_RIGHT = 'ltr';
export const VERTICAL = 'vertical';

export const READING_MODE_LABELS = {
    [AUTOMATIC]: 'Automatic',
    [RIGHT_TO_LEFT]: 'Right to left',
    [LEFT_TO_RIGHT]: 'Left to right',
    [VERTICAL]: 'Vertical',
};

/** How a series shows its pages, when the user chose it in the reader */
export const PAGES = 'pages';
export const STRIP = 'strip';

/**
 * How the reader shows a series: by its mode, except for what the user chose for it.
 *
 * @param {string} mode RIGHT_TO_LEFT, LEFT_TO_RIGHT or VERTICAL
 * @param {?string} display PAGES or STRIP
 * @param {?string} direction RIGHT_TO_LEFT or LEFT_TO_RIGHT. In the strip it is only the one of the progress bar and of
 *        the buttons for the parts
 * @returns {{vertical: boolean, rtl: boolean}}
 */
export function layoutOf(mode, display, direction) {
    return {
        vertical: display === null ? mode === VERTICAL : display === STRIP,
        rtl: (direction ?? mode) === RIGHT_TO_LEFT,
    };
}
