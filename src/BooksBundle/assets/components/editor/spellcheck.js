import { syntaxTree } from "@codemirror/language";
import { closeHoverTooltips, Decoration, EditorView, hoverTooltip, StateEffect, ViewPlugin } from "@uiw/react-codemirror";

/**
 * Spell check of the pages in the code editor (README §6.15). The browser's own spell check does not work inside
 * CodeMirror (tried in Chrome with spellcheck="true" on its content: nothing is ever underlined), so the editor checks
 * the words itself:
 * - nspell (MIT) with the English Hunspell dictionary of dictionary-en (MIT and BSD), loaded on demand in a chunk of
 *   their own; the Italian dictionaries are GPL and cannot be shipped, so English only;
 * - only the text of the page: the Text nodes of the syntax tree (never tag names, attributes, comments, entities,
 *   <style> or <script>), and only the lines CodeMirror draws (the visible ones), again after each change and scroll;
 * - a word is a run of letters, with the apostrophes inside it (’ is read as '); a word of one letter is not checked;
 * - the words "ignored in this book" (character and place names) are kept by the browser for each book.
 * Misspelled words are underlined; hovering one shows the dictionary's suggestions (a click replaces the word) and
 * "Ignore in this book".
 */

const WORD = /[\p{L}\p{M}]+(?:['’][\p{L}\p{M}]+)*/gu;

/** Asks the spell check plugins to look at the text again (switched on, dictionary loaded, a word ignored) */
export const refreshSpellcheck = StateEffect.define();

let speller = null;
let loading = null;
// When the last load failed: the next one waits a while, rather than being tried at each keystroke
let failedAt = 0;
const RETRY_AFTER = 30000;

/** The English speller, loaded once (a failed load is tried again next time) */
export function loadSpeller() {
    loading ??= Promise.all([
        import(/* webpackChunkName: "editor-spellcheck" */ "nspell"),
        fetch(new URL("@dictionary-en/index.aff", import.meta.url)).then(res => res.text()),
        fetch(new URL("@dictionary-en/index.dic", import.meta.url)).then(res => res.text()),
    ]).then(([module, aff, dic]) => {
        const create = module.default ?? module;
        speller = create(aff, dic);
        return speller;
    }, error => {
        loading = null;
        throw error;
    });
    return loading;
}

/** The ignored words of a book, as the browser keeps them (lower case) */
function ignoredKey(bookId) {
    return `books.editor.spellIgnore.${bookId}`;
}

export function readIgnoredWords(bookId) {
    try {
        const list = JSON.parse(localStorage.getItem(ignoredKey(bookId)) ?? "[]");
        return new Set(Array.isArray(list) ? list.filter(word => typeof word === "string") : []);
    } catch {
        return new Set();
    }
}

export function writeIgnoredWords(bookId, words) {
    try {
        localStorage.setItem(ignoredKey(bookId), JSON.stringify([...words].sort()));
    } catch {
        // Not remembered: it still applies until the page is left
    }
}

/** Whether a language tag (dc:language) is English */
export function isEnglish(language) {
    return /^en(-|_|$)/i.test((language ?? "").trim());
}

/**
 * The words of the text nodes in a range of the document, with their positions
 *
 * @returns {Array<{from: number, to: number, word: string}>}
 */
function wordsIn(state, from, to) {
    const words = [];
    syntaxTree(state).iterate({
        from,
        to,
        enter: node => {
            if (node.name !== "Text") {
                return undefined;
            }
            // The whole node, so that a word at the edge of the range is read whole
            const text = state.sliceDoc(node.from, node.to);
            for (const match of text.matchAll(WORD)) {
                const start = node.from + match.index;
                if (match[0].length > 1 && start < to && start + match[0].length > from) {
                    words.push({ from: start, to: start + match[0].length, word: match[0] });
                }
            }
            return false;
        },
    });
    return words;
}

const misspelledMark = Decoration.mark({ class: "cm-spell-misspelled" });

/** The look of the misspelled words and of the tooltip, in the light and the dark theme of the editor */
const spellTheme = EditorView.baseTheme({
    ".cm-spell-misspelled": {
        textDecoration: "underline wavy #e5484d",
        textDecorationSkipInk: "none",
        textUnderlineOffset: "3px",
    },
    ".cm-spell-tooltip": {
        display: "flex",
        flexDirection: "column",
        gap: "2px",
        padding: "6px",
        minWidth: "160px",
        fontFamily: "system-ui, sans-serif",
        fontSize: "13px",
    },
    ".cm-spell-tooltip-title": {
        opacity: "0.65",
        padding: "0 6px 2px",
    },
    ".cm-spell-tooltip button": {
        border: "0",
        borderRadius: "4px",
        background: "transparent",
        color: "inherit",
        font: "inherit",
        textAlign: "left",
        padding: "3px 6px",
        cursor: "pointer",
    },
    ".cm-spell-tooltip button:hover, .cm-spell-tooltip button:focus-visible": {
        background: "rgba(127, 127, 127, 0.2)",
    },
    ".cm-spell-tooltip .cm-spell-suggestion": {
        fontWeight: "600",
    },
    ".cm-spell-tooltip .cm-spell-ignore": {
        marginTop: "4px",
        borderTop: "1px solid rgba(127, 127, 127, 0.3)",
        borderRadius: "0 0 4px 4px",
        opacity: "0.85",
    },
});

/**
 * The spell check of one editor.
 *
 * @param {{enabled: () => boolean, ignored: () => Set<string>, ignore: (word: string) => void}} options read at each
 *   check: whether it is on (switch on, English book), the words ignored in this book, and how to ignore one more
 * @returns {Array} CodeMirror extensions (made once per editor)
 */
export function spellcheckExtension(options) {
    // Words already checked, in their own spelling: true when correct
    const known = new Map();
    const isCorrect = word => {
        const normal = word.replace(/’/g, "'");
        if (options.ignored().has(normal.toLowerCase())) {
            return true;
        }
        if (!known.has(normal)) {
            known.set(normal, speller.correct(normal));
        }
        return known.get(normal);
    };

    const plugin = ViewPlugin.fromClass(class {
        constructor(view) {
            this.view = view;
            this.destroyed = false;
            this.decorations = Decoration.none;
            this.check();
        }

        update(update) {
            // Again after a change, a scroll, a new syntax tree (the grammar arrives after the editor, and the parser
            // works in the background) or when asked
            if (update.docChanged || update.viewportChanged
                || syntaxTree(update.startState) !== syntaxTree(update.state)
                || update.transactions.some(tr => tr.effects.some(effect => effect.is(refreshSpellcheck)))) {
                this.check();
            }
        }

        check() {
            if (!options.enabled()) {
                this.decorations = Decoration.none;
                return;
            }
            if (!speller) {
                this.decorations = Decoration.none;
                // One load at a time per editor, and none for a while after a failure
                if (!this.waiting && Date.now() - failedAt > RETRY_AFTER) {
                    this.waiting = true;
                    loadSpeller().then(() => {
                        if (!this.destroyed) {
                            this.view.dispatch({ effects: refreshSpellcheck.of(null) });
                        }
                    }, error => {
                        failedAt = Date.now();
                        console.error("The spell check dictionary could not be loaded", error);
                    }).finally(() => {
                        this.waiting = false;
                    });
                }
                return;
            }
            const marks = [];
            for (const { from, to } of this.view.visibleRanges) {
                for (const word of wordsIn(this.view.state, from, to)) {
                    if (!isCorrect(word.word)) {
                        marks.push(misspelledMark.range(word.from, word.to));
                    }
                }
            }
            // Visible ranges do not overlap, but a word at the edge of two could be listed twice
            this.decorations = Decoration.set(marks.filter((mark, index) => index === 0 || mark.from !== marks[index - 1].from), true);
        }

        destroy() {
            this.destroyed = true;
        }
    }, { decorations: value => value.decorations });

    const tooltip = hoverTooltip((view, pos, side) => {
        if (!options.enabled() || !speller) {
            return null;
        }
        const around = wordsIn(view.state, Math.max(0, pos - 1), Math.min(view.state.doc.length, pos + 1));
        const word = around.find(item => (side < 0 ? item.from < pos && item.to >= pos : item.from <= pos && item.to > pos));
        if (!word || isCorrect(word.word)) {
            return null;
        }
        return {
            pos: word.from,
            end: word.to,
            above: true,
            create: () => {
                const dom = document.createElement("div");
                dom.className = "cm-spell-tooltip";
                const curly = word.word.includes("’");
                const suggestions = speller.suggest(word.word.replace(/’/g, "'")).slice(0, 6)
                    .map(suggestion => curly ? suggestion.replace(/'/g, "’") : suggestion);
                const title = document.createElement("div");
                title.className = "cm-spell-tooltip-title";
                title.textContent = suggestions.length > 0 ? "Did you mean" : "No suggestion";
                dom.appendChild(title);
                for (const suggestion of suggestions) {
                    const button = document.createElement("button");
                    button.type = "button";
                    button.className = "cm-spell-suggestion";
                    button.textContent = suggestion;
                    button.onclick = () => {
                        // Only when the word is still the one hovered
                        if (view.state.sliceDoc(word.from, word.to) === word.word) {
                            view.dispatch({ changes: { from: word.from, to: word.to, insert: suggestion }, effects: closeHoverTooltips });
                        }
                    };
                    dom.appendChild(button);
                }
                const ignore = document.createElement("button");
                ignore.type = "button";
                ignore.className = "cm-spell-ignore";
                ignore.textContent = `Ignore "${word.word}" in this book`;
                ignore.onclick = () => {
                    options.ignore(word.word.replace(/’/g, "'").toLowerCase());
                    view.dispatch({ effects: closeHoverTooltips });
                };
                dom.appendChild(ignore);
                return { dom };
            },
        };
    }, { hoverTime: 400 });

    return [plugin, tooltip, spellTheme];
}
