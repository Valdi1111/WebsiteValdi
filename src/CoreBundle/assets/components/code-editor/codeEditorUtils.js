/**
 * Map file extension or filename to a CodeMirror language-data name.
 *
 * @param {string} extension
 * @param {string} filename
 * @returns {string|null}
 */
export function getLanguageName(extension, filename = '') {
    // Dotfiles and special configuration files
    if (filename.startsWith('.env') || filename === '.plexmatch') {
        return 'ini';
    }

    const ext = extension?.toLowerCase();
    switch (ext) {
        case 'js':
        case 'jsx':
            return 'javascript';
        case 'ts':
        case 'tsx':
            return 'typescript';
        case 'json':
            return 'json';
        case 'html':
        case 'htm':
        // XHTML is edited as text with the HTML grammar (tag matching, auto-close, nested CSS): never parsed as HTML
        case 'xhtml':
            return 'html';
        case 'css':
            return 'css';
        case 'scss':
        case 'sass':
        case 'less':
            return 'css';
        case 'php':
            return 'php';
        case 'sh':
            return 'shell';
        case 'md':
            return 'markdown';
        case 'yml':
        case 'yaml':
            return 'yaml';
        case 'sql':
            return 'sql';
        case 'xml':
        // EPUB package document, NCX table of contents, SVG images, SMIL media overlays
        case 'opf':
        case 'ncx':
        case 'svg':
        case 'smil':
            return 'xml';
        default:
            return null; // Fallback to plain text without syntax highlighting
    }
}
