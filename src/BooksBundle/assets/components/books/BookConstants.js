// Settings constants
export const FORCE_TEXT_COLOR = 'force-text-color';
export const FONT = 'font';
export const FORCE_FONT = 'force-font';
export const SPACING = 'spacing';
/**
 * Used as gap between columns/pages in Foliate
 * @type {string}
 */
export const GAP = 'gap';
export const WIDTH = 'width';
export const FONT_SIZE = 'font-size';
export const FORCE_FONT_SIZE = 'force-font-size';
export const JUSTIFY = 'justify';
/**
 * The first letters of each word in bold (utils/bionicReading.js)
 * @type {string}
 */
export const BIONIC_READING = 'bionic-reading';
/**
 * How many of the letters, one of BIONIC_STRENGTHS
 * @type {string}
 */
export const BIONIC_STRENGTH = 'bionic-strength';
export const LAYOUT = 'layout';
export const UPDATE_LAST_READ = 'update-last-read';

/**
 * Default value of every reader setting. The type of the default (boolean, number, string) is the type the setting
 * has everywhere in the app: BookLayout parses what localStorage holds into it, so the components only see typed
 * values.
 */
export const SETTING_DEFAULTS = {
    [FORCE_TEXT_COLOR]: true,
    [FONT]: 'serif',
    [FONT_SIZE]: 19,
    [FORCE_FONT]: true,
    [FORCE_FONT_SIZE]: true,
    [SPACING]: 1.4,
    [GAP]: 4,
    [WIDTH]: 1700,
    [LAYOUT]: 'auto',
    [JUSTIFY]: true,
    [BIONIC_READING]: false,
    [BIONIC_STRENGTH]: 'medium',
    [UPDATE_LAST_READ]: true
};

/** Levels of bionic reading: how much of each word is bold */
export const BIONIC_STRENGTHS = {
    light: { name: 'Light', percent: 30 },
    medium: { name: 'Medium', percent: 50 },
    strong: { name: 'Strong', percent: 70 }
};

/** The settings whose stored value must be one of a list: any other one counts as the default */
export const SETTING_CHOICES = {
    [BIONIC_STRENGTH]: BIONIC_STRENGTHS
};

export const FONTS = {
    serif: 'Serif',
    sans_serif: 'Sans-serif',
    calibri: 'Calibri',
    monospace: 'Monospace',
    system_ui: 'System-ui'
};

export const FONT_SIZES = range(6, 30);

function range(start, end) {
    return Array.from({ length: end - start + 1 }, (_, i) => start + i);
}

export const LAYOUTS = {
    auto: {
        name: 'Automatic (1 or 2 cols)',
        settings: { flow: 'paginated', maxColumnCount: 2 }
    },
    single: {
        name: 'Single column',
        settings: { flow: 'paginated', maxColumnCount: 1 }
    },
    double: {
        name: 'Double column',
        settings: { flow: 'paginated', maxColumnCount: 2 }
    },
    scrolled: {
        name: 'Continuous scroll',
        settings: { flow: 'scrolled', maxColumnCount: 1 }
    }
};
