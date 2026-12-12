import { linter, lintGutter } from "@codemirror/lint";

/** Extensions of the files read as XHTML (an .html file in an EPUB is XHTML too) */
const XHTML_EXTENSIONS = ["xhtml", "html", "htm"];

/** Extensions of the other XML-based files: package document, NCX, SVG, SMIL, any .xml */
const XML_EXTENSIONS = ["opf", "ncx", "svg", "smil", "xml"];

/** Pause in the typing after which the text is checked again */
const LINT_DELAY = 500;

function extensionOf(path) {
    const name = String(path ?? "").split("/").pop();
    return name.includes(".") ? name.split(".").pop().toLowerCase() : "";
}

/**
 * Whether a file is XHTML, from its name (the files Mend repairs)
 */
export function isXhtmlPath(path) {
    return XHTML_EXTENSIONS.includes(extensionOf(path));
}

/**
 * Whether a file is XML-based, from its name (the files checked for well-formedness)
 */
export function isXmlPath(path) {
    return isXhtmlPath(path) || XML_EXTENSIONS.includes(extensionOf(path));
}

/**
 * The errors of the browser's XML parser, from the text of its <parsererror> element. The browsers word it
 * differently:
 * - Chrome and Safari (libxml): "error on line 3 at column 7: Opening and ending tag mismatch: …", one per error,
 *   "warning on line …" for a warning; the column is where the parser stopped, after the faulty markup;
 * - Firefox (expat): "XML Parsing Error: mismatched tag. Expected: </p>." then "Line Number 3, Column 7:", the
 *   column at the start of the faulty markup.
 * Anything else: the first line of the text, on line 1.
 *
 * @param {string} text
 * @returns {Array<{line: number, column: number, severity: "error"|"warning", message: string}>}
 */
export function readParserError(text) {
    const errors = [...text.matchAll(/(error|warning) on line (\d+) at column (\d+):\s*([^\n]*)/gi)].map(match => ({
        line: Number(match[2]),
        column: Number(match[3]),
        severity: match[1].toLowerCase() === "warning" ? "warning" : "error",
        message: match[4].trim(),
    }));
    if (errors.length > 0) {
        return errors;
    }
    const position = text.match(/Line Number (\d+), Column (\d+)/i);
    const message = text.match(/XML Parsing Error:\s*([^\n]*)/i)?.[1]
        ?? text.split("\n").map(line => line.trim()).find(line => line !== "")
        ?? "The file is not well-formed XML.";
    return [{
        line: position ? Number(position[1]) : 1,
        column: position ? Number(position[2]) : 1,
        severity: "error",
        message: message.trim(),
    }];
}

/**
 * The well-formedness errors of a CodeMirror document, as the browser's XML parser finds them (DOMParser), as
 * CodeMirror diagnostics. The line and column are clamped to the document: the end of the file is reported past
 * its last line. The character at the column is marked (the one before at the end of a line).
 *
 * @param {import("@codemirror/state").Text} doc
 * @param {"application/xhtml+xml"|"application/xml"} mimeType
 * @returns {Array<import("@codemirror/lint").Diagnostic>}
 */
export function xmlDiagnostics(doc, mimeType) {
    const parsed = new DOMParser().parseFromString(doc.toString(), mimeType);
    const parserError = parsed.getElementsByTagNameNS("*", "parsererror")[0];
    if (!parserError) {
        return [];
    }
    return readParserError(parserError.textContent ?? "").map(error => {
        const line = doc.line(Math.min(Math.max(error.line, 1), doc.lines));
        let from = Math.min(line.from + Math.max(error.column - 1, 0), line.to);
        let to = Math.min(from + 1, line.to);
        if (from === to && from > line.from) {
            from -= 1;
        }
        return { from, to, severity: error.severity, message: error.message, source: "XML" };
    });
}

/**
 * Lint for one kind of file: the browser's XML parser after each pause in the typing, and the gutter markers
 */
function xmlLint(mimeType) {
    return [
        linter(view => xmlDiagnostics(view.state.doc, mimeType), { delay: LINT_DELAY }),
        lintGutter(),
    ];
}

/** One array per kind of file, for every editor and render: CodeMirror is not reconfigured each time */
const XHTML_LINT = xmlLint("application/xhtml+xml");
const XML_LINT = xmlLint("application/xml");

/**
 * The CodeMirror extensions that check a file's well-formedness as it is typed (README §6.9): XHTML with the
 * browser's XHTML parser, the other XML-based files with its XML parser; undefined for the other files.
 *
 * @param {string} path
 * @returns {Array|undefined} the same array for every file of a kind
 */
export function xmlLintExtensions(path) {
    if (isXhtmlPath(path)) {
        return XHTML_LINT;
    }
    return isXmlPath(path) ? XML_LINT : undefined;
}
