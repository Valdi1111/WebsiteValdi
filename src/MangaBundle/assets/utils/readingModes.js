/** How the pages of a series show (ReadingMode on the server), and also what the user can choose in the reader */
export const PAGES = 'pages';
export const STRIP = 'strip';
/** Where the next page is (ReadingDirection on the server) */
export const RIGHT_TO_LEFT = 'rtl';
export const LEFT_TO_RIGHT = 'ltr';

export const MODES = [{ value: PAGES, label: 'Pages' }, { value: STRIP, label: 'Long strip' }];
export const DIRECTIONS = [{ value: LEFT_TO_RIGHT, label: 'Left to right' }, { value: RIGHT_TO_LEFT, label: 'Right to left' }];

/** Of a library: chosen for each part. Of a series: the one of its library */
export const AUTOMATIC = 'auto';
export const AS_AUTOMATIC = { value: AUTOMATIC, label: 'Automatic' };
export const AS_LIBRARY = { value: AUTOMATIC, label: 'As the library' };

/**
 * @param {{value: string, label: string}[]} options MODES or DIRECTIONS
 * @param {string} value
 * @returns {string} for the middle of a sentence
 */
export const nameOf = (options, value) => [AS_AUTOMATIC, ...options].find(option => option.value === value).label.toLowerCase();
