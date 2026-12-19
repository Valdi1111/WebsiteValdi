/**
 * Reformat (README §6.14): the text of a file with its markup indented again, as Sigil's "Reformat". The formatters
 * are those the editor plan chose:
 * - XHTML and HTML pages: js-beautify's HTML printer, which keeps the syntax of each tag (self-closed tags stay XML,
 *   unlike Prettier's HTML printer);
 * - style sheets: js-beautify's CSS printer;
 * - the package document, the NCX, SVG, SMIL and other XML: xml-formatter.
 * They are loaded on demand, in a chunk of their own.
 *
 * A formatter must never change what a reader shows, so every result is checked before it is given back, and a
 * result that fails the check is refused with the reason:
 * - pages: the result must parse as the page did, with the same elements, attributes, comments and processing
 *   instructions, and the same text as a reader lays it out: white space collapsed and trimmed at the edges of each
 *   block, exact inside <pre>, <textarea>, <style>, <script>, xml:space="preserve" and the elements the book's own CSS
 *   gives a white space that is kept ("white-space: pre…", "break-spaces", "preserve…", "white-space-collapse") in its
 *   style sheets (and those they @import), <style> blocks and style attributes. An element is a block unless the
 *   book's CSS makes it inline ("display: inline…", "contents", "ruby…"); in the body, <script>, <style>, <link> and
 *   <meta> are not shown and count as inline. A rule whose selector cannot be checked here refuses the page. In SVG,
 *   only the text of <text> counts;
 * - XML files: the same elements, attributes, comments and processing instructions, and the same text, white space
 *   between elements aside (except under xml:space="preserve", and inside the <text> elements of SVG, where it is
 *   drawn);
 * - style sheets: the same text once each run of white space is one space and the spaces around { } ; , > ~ are gone.
 *
 * Only a file that is well-formed is reformatted (a page that is not should be mended first, README §6.9).
 */

const HTML_EXTENSIONS = new Set(["xhtml", "html", "htm"]);
const XML_EXTENSIONS = new Set(["opf", "ncx", "svg", "smil", "xml"]);

/** Elements laid out as blocks: white space at their edges and between them is not shown */
const BLOCKS = new Set([
    "html", "head", "body", "title", "meta", "link", "base", "style", "script", "noscript",
    "p", "div", "h1", "h2", "h3", "h4", "h5", "h6", "ul", "ol", "li", "dl", "dt", "dd", "menu",
    "table", "thead", "tbody", "tfoot", "tr", "td", "th", "caption", "colgroup", "col",
    "blockquote", "section", "article", "aside", "nav", "header", "footer", "main", "hgroup", "address",
    "figure", "figcaption", "details", "summary", "fieldset", "legend", "form", "hr", "br", "pre",
    "center", "dir", "frameset", "frame", "option", "optgroup", "select",
]);

/** Elements a reader does not show: in the body, white space around them is laid out as if they were not there */
const HIDDEN = new Set(["meta", "link", "base", "style", "script"]);

/** Elements whose text is kept as it is, whatever the CSS says */
const PREFORMATTED = new Set(["pre", "textarea", "listing", "xmp", "plaintext", "style", "script"]);

/** The text elements of SVG: the only ones whose text is drawn */
const SVG_TEXT = new Set(["text", "tspan", "textPath"]);

const SVG_NAMESPACE = "http://www.w3.org/2000/svg";

/** A CSS declaration that keeps white space (CSS Text 3 and 4) */
const PRE_WHITE_SPACE = /white-space(?:-collapse)?\s*:[^;}]*\b(?:pre|pre-wrap|pre-line|break-spaces|preserve|preserve-breaks|preserve-spaces)\b/i;

/** A CSS declaration that lays an element out inline: white space at its edges is shown */
const INLINE_DISPLAY = /(?:^|[\s;{])display\s*:\s*(?:inline|contents|ruby|run-in)\b/i;

/**
 * How a file is reformatted: "html", "css", "xml", or null for a file no formatter takes
 *
 * @param {?string} path
 * @returns {?string}
 */
export function reformatKind(path) {
    const extension = (path ?? "").split("/").pop().split(".").pop().toLowerCase();
    if (HTML_EXTENSIONS.has(extension)) {
        return "html";
    }
    if (extension === "css") {
        return "css";
    }
    return XML_EXTENSIONS.has(extension) ? "xml" : null;
}

let libraries = null;

/** The formatters, loaded once (a failed load is tried again next time) */
function loadLibraries() {
    libraries ??= Promise.all([
        import(/* webpackChunkName: "editor-reformat" */ "js-beautify/js/lib/beautify-html.js"),
        import(/* webpackChunkName: "editor-reformat" */ "js-beautify/js/lib/beautify-css.js"),
        import(/* webpackChunkName: "editor-reformat" */ "xml-formatter"),
    ]).then(([html, css, xml]) => ({
        html: html.html_beautify ?? html.default.html_beautify,
        css: css.css_beautify ?? css.default.css_beautify,
        xml: typeof xml.default === "function" ? xml.default : xml.default.default,
    }), error => {
        libraries = null;
        throw error;
    });
    return libraries;
}

/**
 * The indentation the file already uses: a tab when most indented lines start with one, else the smallest number of
 * spaces of an indented line (2 when nothing is indented)
 */
function indentationOf(text) {
    let tabs = 0;
    let spaces = 0;
    let smallest = Infinity;
    for (const line of text.split("\n")) {
        const indent = /^([ \t]+)\S/.exec(line)?.[1];
        if (!indent) {
            continue;
        }
        if (indent[0] === "\t") {
            tabs++;
        } else {
            spaces++;
            smallest = Math.min(smallest, indent.length);
        }
    }
    if (tabs > spaces) {
        return { char: "\t", size: 1 };
    }
    return { char: " ", size: smallest === Infinity ? 2 : Math.min(smallest, 8) };
}

/** The document a text parses to, or null when it is not well-formed */
function parse(text, mimeType) {
    const doc = new DOMParser().parseFromString(text, mimeType);
    return doc.getElementsByTagName("parsererror").length > 0 ? null : doc;
}

function attributesOf(element) {
    return Array.from(element.attributes, attribute => `${attribute.name}="${attribute.value}"`).sort().join(" ");
}

/** The selectors of a selector list, split at its commas outside parentheses, brackets and strings */
function splitSelectorList(list) {
    const selectors = [];
    let depth = 0;
    let quote = null;
    let start = 0;
    for (let index = 0; index < list.length; index++) {
        const char = list[index];
        if (quote) {
            if (char === "\\") {
                index++;
            } else if (char === quote) {
                quote = null;
            }
        } else if (char === "\"" || char === "'") {
            quote = char;
        } else if (char === "(" || char === "[") {
            depth++;
        } else if (char === ")" || char === "]") {
            depth--;
        } else if (char === "," && depth === 0) {
            selectors.push(list.slice(start, index).trim());
            start = index + 1;
        }
    }
    selectors.push(list.slice(start).trim());
    return selectors.filter(selector => selector !== "");
}

/**
 * The selectors whose declarations match a pattern, read from the texts of the book's style sheets with the comments
 * left out (the rules inside @media and other blocks included: a rule that may apply counts)
 */
function selectorsWith(cssTexts, declaration) {
    const selectors = [];
    for (const css of cssTexts) {
        const text = css.replace(/\/\*[\s\S]*?\*\//g, "");
        for (const [, list, declarations] of text.matchAll(/([^{}@;]+)\{([^{}]*)\}/g)) {
            if (declaration.test(declarations)) {
                selectors.push(...splitSelectorList(list));
            }
        }
    }
    return selectors;
}

/**
 * Whether one of these selectors matches the element. A selector with a pseudo-element counts for its element; one the
 * browser cannot check here (a namespace prefix, a syntax of another level) refuses the page: the check must not pass
 * because it could not look.
 */
function matchesAny(element, selectors) {
    return selectors.some(selector => {
        try {
            return element.matches(selector);
        } catch {
            try {
                return element.matches(selector.replace(/::?(?:before|after|first-line|first-letter|marker|placeholder|selection)\b.*$/i, "") || "*");
            } catch {
                throw new Error(`The book's CSS has a rule this check cannot read ("${selector}"): the page is left as it is.`);
            }
        }
    });
}

/** Whether the book's CSS keeps the white space of this element (one of its selectors, or its style attribute) */
function keepsWhiteSpace(element, css) {
    return PRE_WHITE_SPACE.test(element.getAttribute("style") ?? "") || matchesAny(element, css.pre);
}

/** Whether the book's CSS lays this element out inline (one of its selectors, or its style attribute) */
function isMadeInline(element, css) {
    return INLINE_DISPLAY.test(element.getAttribute("style") ?? "") || matchesAny(element, css.inline);
}

/**
 * A run of inline content (text, and the inline tags as markers \u0001…\u0002) without the white space a reader does
 * not show at the edges of its block: the spaces before the first and after the last visible character
 */
function trimRun(run) {
    const parts = run.match(/\u0001[^\u0002]*\u0002|[^\u0001]/g) ?? [];
    const visible = part => part.length === 1 && part !== " ";
    const first = parts.findIndex(visible);
    if (first < 0) {
        return parts.filter(part => part !== " ").join("");
    }
    let last = parts.length - 1;
    while (!visible(parts[last])) {
        last--;
    }
    const kept = parts.filter((part, index) => part !== " " || (index > first && index < last));
    return kept.join("");
}

/**
 * The page as a reader lays it out: one line per run of inline content between blocks, with the elements, their
 * attributes, the comments and the processing instructions, and the text with its white space as a reader shows it
 */
function pageSignature(doc, css) {
    const lines = [];
    let run = "";
    const endRun = () => {
        // Runs of spaces are one space, outside the markers only: the text kept as it is and the tags stay exact
        const text = trimRun(run.split(/(\u0001[^\u0002]*\u0002)/).map(part => part.startsWith("\u0001") ? part : part.replace(/ {2,}/g, " ")).join(""));
        if (text !== "") {
            lines.push(text);
        }
        run = "";
    };
    const walk = (node, context) => {
        for (let child = node.firstChild; child; child = child.nextSibling) {
            if (child.nodeType === Node.TEXT_NODE || child.nodeType === Node.CDATA_SECTION_NODE) {
                if (context.pre) {
                    // A marker of its own: neither collapsed nor trimmed
                    run += `\u0001#${JSON.stringify(child.data)}\u0002`;
                } else if (context.svg && !context.svgText) {
                    // Not drawn: only text that is not white space counts
                    if (child.data.trim() !== "") {
                        run += ` ${child.data.trim().replace(/\s+/g, " ")} `;
                    }
                } else {
                    run += child.data.replace(/[ \t\n\r\f]+/g, " ").replace(/\u0001|\u0002/g, "");
                }
            } else if (child.nodeType === Node.COMMENT_NODE) {
                run += `\u0001!--${child.data.trim().replace(/\s+/g, " ")}\u0002`;
            } else if (child.nodeType === Node.PROCESSING_INSTRUCTION_NODE) {
                run += `\u0001?${child.target} ${child.data.trim()}\u0002`;
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                const name = child.localName;
                const svg = context.svg || name === "svg";
                const lower = name.toLowerCase();
                const inner = {
                    svg,
                    svgText: context.svgText || (svg && SVG_TEXT.has(name)),
                    pre: context.pre || PREFORMATTED.has(lower)
                        || child.getAttribute("xml:space") === "preserve"
                        || keepsWhiteSpace(child, css),
                    body: context.body || lower === "body",
                };
                const tag = `${child.nodeName}${child.attributes.length ? ` ${attributesOf(child)}` : ""}`;
                const block = !context.svg && BLOCKS.has(lower)
                    && !(context.body && HIDDEN.has(lower))
                    && !isMadeInline(child, css);
                if (block) {
                    endRun();
                    lines.push(`<${tag}>`);
                    walk(child, inner);
                    endRun();
                    lines.push(`</${child.nodeName}>`);
                } else {
                    run += `\u0001${tag}\u0002`;
                    walk(child, inner);
                    run += `\u0001/${child.nodeName}\u0002`;
                }
            }
        }
    };
    walk(doc, { svg: false, svgText: false, pre: false, body: false });
    endRun();
    return lines.join("\n");
}

/** An XML file as its reader takes it: the white space between elements aside (but in the text SVG draws) */
function xmlSignature(doc) {
    const out = [];
    const walk = (node, preserve) => {
        for (let child = node.firstChild; child; child = child.nextSibling) {
            switch (child.nodeType) {
                case Node.TEXT_NODE:
                case Node.CDATA_SECTION_NODE:
                    if (preserve || child.data.trim() !== "") {
                        out.push(`text:${child.data}`);
                    }
                    break;
                case Node.COMMENT_NODE:
                    out.push(`comment:${child.data.trim().replace(/\s+/g, " ")}`);
                    break;
                case Node.PROCESSING_INSTRUCTION_NODE:
                    out.push(`pi:${child.target} ${child.data.trim()}`);
                    break;
                case Node.DOCUMENT_TYPE_NODE:
                    out.push(`doctype:${child.name} ${child.publicId} ${child.systemId}`);
                    break;
                case Node.ELEMENT_NODE: {
                    const space = child.getAttribute("xml:space");
                    const svgText = child.namespaceURI === SVG_NAMESPACE && SVG_TEXT.has(child.localName);
                    out.push(`<${child.nodeName} ${attributesOf(child)}>`);
                    walk(child, svgText || space === "preserve" || (space !== "default" && preserve));
                    out.push(`</${child.nodeName}>`);
                    break;
                }
                default:
                    break;
            }
        }
    };
    walk(doc, false);
    return out.join("\n");
}

/**
 * A style sheet with the white space a parser ignores taken out: around { } ; , > ~, and around the colon of each
 * declaration (inside a block of declarations, not in a selector, where "a :hover" and "a:hover" differ)
 */
function cssSignature(text) {
    return text.replace(/\s+/g, " ")
        .replace(/ ?([{};,>~]) ?/g, "$1")
        .replace(/\{([^{}]*)\}/g, (block, declarations) => `{${declarations.replace(/ ?: ?/g, ":")}}`)
        .trim();
}

/**
 * The text of a file reformatted, checked against the original (see above).
 *
 * @param {string} text the text as the editor shows it ("\n" line breaks)
 * @param {string} path the file's path in the book, for its kind
 * @param {{cssTexts?: () => Promise<string[]>}} [context] for a page: the texts of the style sheets it links to
 *   (its <style> blocks are read from the page itself)
 * @returns {Promise<string>} the new text (the same text when there is nothing to change)
 * @throws {Error} with the reason when the file cannot be reformatted
 */
export async function reformatText(text, path, context = {}) {
    const kind = reformatKind(path);
    if (!kind) {
        throw new Error("Only pages, style sheets and XML files can be reformatted.");
    }
    const formatters = await loadLibraries();
    const indentation = indentationOf(text);
    const finalNewline = text.endsWith("\n");

    if (kind === "css") {
        const result = formatters.css(text, {
            indent_size: indentation.size,
            indent_char: indentation.char,
            end_with_newline: finalNewline,
            preserve_newlines: true,
            max_preserve_newlines: 2,
        });
        if (cssSignature(result) !== cssSignature(text)) {
            throw new Error("Reformatting would change this style sheet beyond its white space: it is left as it is.");
        }
        return result;
    }

    const mimeType = kind === "html" ? "application/xhtml+xml" : "application/xml";
    const before = parse(text, mimeType);
    if (!before) {
        throw new Error(kind === "html"
            ? "This page is not well-formed: mend it first (Tools → Mend), then reformat it."
            : "This file is not well-formed XML: fix it first, then reformat it.");
    }

    if (kind === "xml") {
        let result = formatters.xml(text, {
            indentation: indentation.char.repeat(indentation.size),
            collapseContent: true,
            lineSeparator: "\n",
            whiteSpaceAtEndOfSelfclosingTag: /\s\/>/.test(text),
            throwOnFailure: true,
        });
        if (finalNewline && !result.endsWith("\n")) {
            result += "\n";
        }
        const after = parse(result, mimeType);
        if (!after || xmlSignature(after) !== xmlSignature(before)) {
            throw new Error("Reformatting would change the content of this file beyond the white space between its elements: it is left as it is.");
        }
        return result;
    }

    let result = formatters.html(text, {
        indent_size: indentation.size,
        indent_char: indentation.char,
        indent_with_tabs: indentation.char === "\t",
        wrap_line_length: 0,
        preserve_newlines: true,
        max_preserve_newlines: 1,
        indent_inner_html: false,
        end_with_newline: finalNewline,
        unformatted: [],
        content_unformatted: ["pre", "textarea", "script", "style"],
        extra_liners: [],
        indent_scripts: "keep",
        templating: ["none"],
    });
    // js-beautify writes "<br />": the file's own "<br/>" is kept when it never has the space
    if (!/\s\/>/.test(text) && /\/>/.test(text)) {
        result = result.replace(/ \/>/g, "/>");
    }
    const after = parse(result, mimeType);
    if (!after) {
        throw new Error("Reformatting would make this page not well-formed: it is left as it is.");
    }
    const cssTexts = [
        ...Array.from(before.getElementsByTagName("style"), style => style.textContent),
        ...(context.cssTexts ? await context.cssTexts(before) : []),
    ];
    const css = { pre: selectorsWith(cssTexts, PRE_WHITE_SPACE), inline: selectorsWith(cssTexts, INLINE_DISPLAY) };
    if (pageSignature(after, css) !== pageSignature(before, css)) {
        throw new Error("Reformatting would change the text a reader shows (white space that the page or its CSS keeps): the page is left as it is.");
    }
    return result;
}

/**
 * The style sheets a page links to (<link rel="stylesheet" href>), as paths of the book: resolved against the page's
 * folder, without fragment or query
 *
 * @param {Document} doc the page
 * @param {string} pagePath
 * @returns {string[]}
 */
export function linkedStyleSheets(doc, pagePath) {
    const paths = [];
    for (const link of doc.getElementsByTagName("link")) {
        const rel = (link.getAttribute("rel") ?? "").toLowerCase().split(/\s+/);
        const href = link.getAttribute("href");
        if (rel.includes("stylesheet") && href) {
            paths.push(bookPath(href, pagePath));
        }
    }
    return paths.filter(Boolean);
}

/**
 * The style sheets a style sheet (or a <style> block of a page) imports with @import, as paths of the book
 *
 * @param {string} cssText
 * @param {string} fromPath the path of the style sheet, or of the page for a <style> block
 * @returns {string[]}
 */
export function importedStyleSheets(cssText, fromPath) {
    const text = cssText.replace(/\/\*[\s\S]*?\*\//g, "");
    const paths = [];
    for (const [, , urlHref, , stringHref] of text.matchAll(/@import\s+(?:url\(\s*(["']?)([^"')]*)\1\s*\)|(["'])([^"']*)\3)/gi)) {
        paths.push(bookPath(urlHref ?? stringHref, fromPath));
    }
    return paths.filter(Boolean);
}

/** An href of a file as a path of the book, resolved against the file's folder, without fragment or query */
function bookPath(href, fromPath) {
    try {
        const url = new URL(href, `book:/${fromPath.split("/").map(encodeURIComponent).join("/")}`);
        return url.protocol === "book:" ? decodeURIComponent(url.pathname.slice(1)) : null;
    } catch {
        // Not a URL: no style sheet
        return null;
    }
}
