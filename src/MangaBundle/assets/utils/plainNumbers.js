/** What a file named with a number only (012.cbz) is (PlainNumber on the server) */
export const PLAIN_NUMBERS = [
    { value: 'auto', label: 'Automatic' },
    { value: 'chapter', label: 'Chapters' },
    { value: 'volume', label: 'Volumes' },
];

/**
 * @param {string} value
 * @returns {string}
 */
export const plainNumberLabel = value => PLAIN_NUMBERS.find(option => option.value === value)?.label ?? value;
