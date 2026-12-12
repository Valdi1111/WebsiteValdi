/**
 * The MARC relator codes books use most for their creators and contributors (https://id.loc.gov/vocabulary/relators),
 * for the role fields of the metadata editor (README §6.12). Any other code can still be typed.
 */
export const MARC_RELATORS = [
    { value: "aut", label: "Author" },
    { value: "edt", label: "Editor" },
    { value: "ill", label: "Illustrator" },
    { value: "trl", label: "Translator" },
    { value: "art", label: "Artist" },
    { value: "cov", label: "Cover designer" },
    { value: "aui", label: "Author of introduction" },
    { value: "aft", label: "Author of afterword" },
    { value: "ann", label: "Annotator" },
    { value: "ctb", label: "Contributor" },
    { value: "com", label: "Compiler" },
    { value: "adp", label: "Adapter" },
    { value: "nrt", label: "Narrator" },
    { value: "pht", label: "Photographer" },
    { value: "clr", label: "Colorist" },
    { value: "dsr", label: "Designer" },
    { value: "pbl", label: "Publisher" },
    { value: "bkp", label: "Book producer" },
    { value: "mrk", label: "Markup editor" },
    { value: "red", label: "Redaktor" },
];

/**
 * Options of an AutoComplete: the code, with its name
 */
export const MARC_RELATOR_OPTIONS = MARC_RELATORS.map(({ value, label }) => ({ value, label: `${value} · ${label}` }));
