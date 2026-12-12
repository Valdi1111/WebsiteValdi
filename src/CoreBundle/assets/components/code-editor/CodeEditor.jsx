import { getLanguageName } from "@CoreBundle/components/code-editor/codeEditorUtils";
import { useThemes } from "@CoreBundle/components/theme/ThemeContext";
import { languages } from "@codemirror/language-data";
import { oneDark } from "@codemirror/theme-one-dark";
import CodeMirror, { EditorView, keymap, Prec } from "@uiw/react-codemirror";
import React from "react";

/** No extra extension: one array for every render, so CodeMirror is not reconfigured each time */
const NO_EXTENSIONS = [];

/** Grammars already loaded, by language-data name: each one is a separate chunk, loaded once */
const loadedLanguages = new Map();

/**
 * The grammar of a file, loaded on demand from @codemirror/language-data (null for plain text).
 *
 * @param {?string} name a language-data name (see getLanguageName)
 * @returns {Promise<?import("@codemirror/language").LanguageSupport>}
 */
function loadLanguage(name) {
    if (!name) {
        return Promise.resolve(null);
    }
    const key = name.toLowerCase();
    if (!loadedLanguages.has(key)) {
        const description = languages.find(language => language.name.toLowerCase() === key);
        loadedLanguages.set(key, description ? description.load() : Promise.resolve(null));
    }
    return loadedLanguages.get(key);
}

/**
 * The code editor of the site (CodeMirror 6), shared by the file manager and the EPUB editor:
 * - the grammar comes from the file's extension and name (getLanguageName), loaded on demand;
 * - the theme follows the site's (One Dark in dark mode);
 * - line numbers, bracket and tag matching, auto-close, folding, completion, search (Ctrl+F, with regular
 *   expressions) and per-editor undo history (CodeMirror's basic setup);
 * - Ctrl+S / Cmd+S calls onSave instead of the browser's "save page".
 *
 * @param {string} value
 * @param {(value: string) => void} [onChange]
 * @param {string} [fileName] name of the file, for its grammar ("chapter1.xhtml", ".env")
 * @param {boolean} [readOnly]
 * @param {() => void} [onSave]
 * @param {string} [height] CSS height ("100%" to fill a flex panel)
 * @param {boolean} [lineWrapping] wrap long lines (the paragraphs of a book are one line each)
 * @param {Array} [extensions] more CodeMirror extensions
 * @param {(view: EditorView) => void} [onCreateEditor] gives the editor view (cursor, scroll)
 */
export default function CodeEditor({
    value,
    onChange,
    fileName = "",
    readOnly = false,
    onSave,
    height = "100%",
    lineWrapping = false,
    extensions = NO_EXTENSIONS,
    onCreateEditor,
}) {
    const [theme] = useThemes();
    const [language, setLanguage] = React.useState(null);
    // The latest onSave, read by the key binding (which is created once)
    const onSaveRef = React.useRef(onSave);
    onSaveRef.current = onSave;

    React.useEffect(() => {
        let active = true;
        const extension = fileName.includes(".") ? fileName.split(".").pop() : "";
        const baseName = fileName.split("/").pop();
        loadLanguage(getLanguageName(extension, baseName)).then(support => {
            if (active) {
                setLanguage(support);
            }
        });
        return () => {
            active = false;
        };
    }, [fileName]);

    const saveKeymap = React.useMemo(() => Prec.highest(keymap.of([{
        key: "Mod-s",
        preventDefault: true,
        run: () => {
            onSaveRef.current?.();
            return true;
        },
    }])), []);

    const allExtensions = React.useMemo(() => [
        saveKeymap,
        ...(lineWrapping ? [EditorView.lineWrapping] : []),
        ...(language ? [language] : []),
        ...extensions,
    ], [saveKeymap, lineWrapping, language, extensions]);

    return (
        <CodeMirror
            value={value}
            height={height}
            style={{ height }}
            theme={theme === "dark" ? oneDark : "light"}
            readOnly={readOnly}
            editable={!readOnly}
            extensions={allExtensions}
            onChange={onChange}
            onCreateEditor={onCreateEditor}
            basicSetup={{
                lineNumbers: true,
                highlightActiveLineGutter: true,
                bracketMatching: true,
                closeBrackets: true,
                autocompletion: true,
                foldGutter: true,
                searchKeymap: true,
            }}
        />
    );
}
