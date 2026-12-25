import {
    FORCE_TEXT_COLOR,
    FONT,
    FONTS,
    FONT_SIZE,
    SPACING,
    FORCE_FONT,
    FORCE_FONT_SIZE,
    JUSTIFY,
    BIONIC_READING
} from "@BooksBundle/components/books/BookConstants";
import { BIONIC_TAG, BIONIC_TEXT_TAG } from "@BooksBundle/utils/bionicReading";
import { PICTURE_ATTRIBUTE, PICTURE_CSS } from "@BooksBundle/utils/bookPictures";

/**
 * Build raw CSS string for book theme to ensure clean overrides
 */
export function buildBookThemeCss(settings, tokens) {
    const { colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary } = tokens;

    const isForceText = settings[FORCE_TEXT_COLOR];
    const isForceFont = settings[FORCE_FONT];
    const isForceFontSize = settings[FORCE_FONT_SIZE];
    const isJustify = settings[JUSTIFY];

    const fontFamily = FONTS[settings[FONT]] || 'inherit';
    const fontSize = settings[FONT_SIZE];
    const spacing = settings[SPACING];
    const textAlign = isJustify ? 'justify' : 'left';

    let css = `
        html, body {
            background-color: ${colorBgElevated} !important;
            background: ${colorBgElevated} !important;
            color: ${colorText} ${isForceText ? '!important' : ''};
            font-family: ${fontFamily} ${isForceFont ? '!important' : ''};
            font-size: ${fontSize}px ${isForceFontSize ? '!important' : ''};
            line-height: ${spacing} !important;
        }
        /* Explicitly apply text-align and line-height to elements to override book styling */
        p, div, li, span, h1, h2, h3, h4, h5, h6 {
            line-height: ${spacing} !important;
        }
        /* Not to what holds only a picture: the book says where it goes */
        html, :is(body, p, div, li, span, h1, h2, h3, h4, h5, h6):where(:not([${PICTURE_ATTRIBUTE}])) {
            text-align: ${textAlign} !important;
        }
        ${PICTURE_CSS}
        a {
            color: ${colorLink} !important;
        }
        a:hover, a:active {
            color: ${colorLinkHover} !important;
        }
        /* The first letters of a word (bionic reading): like the text around them whatever the book's rules, but bolder.
           They stay in the page when the setting is switched off */
        ${BIONIC_TEXT_TAG}, ${BIONIC_TAG} {
            all: unset !important;
        }
        ${BIONIC_TAG} {
            font-weight: ${settings[BIONIC_READING] ? 'bolder' : 'inherit'} !important;
        }
        /* Visual hover feedback when user is in paragraph bookmark pick mode */
        body.bookmark-pick-mode p:hover,
        body.bookmark-pick-mode li:hover,
        body.bookmark-pick-mode h1:hover,
        body.bookmark-pick-mode h2:hover,
        body.bookmark-pick-mode h3:hover,
        body.bookmark-pick-mode blockquote:hover {
            outline: 2px dashed ${colorPrimary} !important;
            outline-offset: 2px !important;
            cursor: crosshair !important;
        }
    `;

    if (isForceText) {
        css += `
            p, span, div, li, h1, h2, h3, h4, h5, h6, blockquote, em, strong {
                color: ${colorText} !important;
            }
        `;
    }

    if (isForceFont) {
        css += `
            p, span, div, li, h1, h2, h3, h4, h5, h6, blockquote, em, strong {
                font-family: ${fontFamily} !important;
            }
        `;
    }

    if (isForceFontSize) {
        css += `
            p, span, div, li {
                font-size: ${fontSize}px !important;
            }
        `;
    }

    return css;
}

/**
 * Helper to inject or completely replace custom theme stylesheet in a chapter document
 */
export function injectStylesheetToDoc(doc, cssString, colorBgElevated, isPickMode = false) {
    if (!doc || !doc.head) return;
    let styleTag = doc.getElementById('epub-dynamic-theme');
    if (!styleTag) {
        styleTag = doc.createElement('style');
        styleTag.id = 'epub-dynamic-theme';
        styleTag.type = 'text/css';
        doc.head.appendChild(styleTag);
    } else {
        // Append to the end of head so that it always has highest cascade priority
        doc.head.appendChild(styleTag);
    }
    // Completely replace text content to wipe out previously active !important rules
    styleTag.textContent = cssString;

    // Clean any leftover inline overrides on body
    if (doc.body) {
        doc.body.style.backgroundColor = colorBgElevated;
        doc.body.style.color = '';
        doc.body.classList.toggle('bookmark-pick-mode', isPickMode);
    }
}
