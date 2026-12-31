import { readable } from "./metadata.js";

/**
 * The filters of a list by the metadata of its series (MetadataFilter on the server), by their name in the address: its
 * label, where its values are in the answer of the manga, and the ones it can have when they are fixed, in their order.
 */
const FILTERS = {
    genre: { label: 'Genre', values: 'genres' },
    author: { label: 'Author', values: 'authors' },
    // "status" is the reading status in the books
    series_status: { label: 'Series status', values: 'statuses', choices: ['upcoming', 'releasing', 'hiatus', 'completed', 'cancelled', 'unknown'], nameOf: readable },
    content_rating: { label: 'Content rating', values: 'content_ratings', choices: ['safe', 'suggestive', 'erotica', 'pornographic'], nameOf: readable },
    licensed: { label: 'English licence', values: 'licensed', choices: ['true', 'false'], nameOf: value => (value === 'true' ? 'Licensed' : 'Not licensed') },
    type: { label: 'Type', values: 'types', nameOf: readable },
};

/** The ones of the manga */
export const SERIES_FILTERS = Object.keys(FILTERS);
/** The ones of the books: almost every shelf is a novel */
export const SHELF_FILTERS = SERIES_FILTERS.filter(name => name !== 'type');

const nameOf = (name, value) => FILTERS[name].nameOf?.(value) ?? value;

/**
 * The genres of the address, which has a comma between them.
 *
 * @param {string} text
 * @returns {string[]}
 */
export const splitNames = text => [...new Set(text.split(',').map(name => name.trim()).filter(Boolean))];

/**
 * The filters in the address of a page. A value that the server would refuse (a hand-edited address) is ignored.
 *
 * @param {string[]} names SERIES_FILTERS or SHELF_FILTERS
 * @param {URLSearchParams} searchParams
 * @returns {Object<string, string>} '' for the ones that are not in use
 */
export const readFilters = (names, searchParams) => Object.fromEntries(names.map(name => {
    const value = searchParams.get(name) ?? '';
    return [name, FILTERS[name].choices?.includes(value) === false ? '' : value];
}));

/**
 * The filters in use, for ActiveFilters: each genre is there on its own.
 *
 * @param {Object<string, string>} filters readFilters()
 * @returns {{key: string, label: string, left?: string}[]} `left`: what stays in the address without it
 */
export const filterTags = filters => Object.entries(filters).filter(([, value]) => value !== '').flatMap(([name, value]) => {
    const { label } = FILTERS[name];
    if (name === 'genre') {
        const genres = splitNames(value);
        return genres.map(genre => ({ key: name, label: `${label}: ${genre}`, left: genres.filter(other => other !== genre).join(',') }));
    }
    return [{ key: name, label: `${label}: ${nameOf(name, value)}` }];
});

/**
 * The values of some shelves, as the server lists the ones of the manga (`metadata_values`).
 *
 * @param {Object[]} shelves ShelfSummary
 * @returns {Object<string, (string|boolean|null)[]>}
 */
export const valuesOf = shelves => ({
    genres: shelves.flatMap(({ genres }) => genres),
    authors: shelves.flatMap(({ authors }) => authors),
    statuses: shelves.map(({ status }) => status),
    content_ratings: shelves.map(({ content_rating: rating }) => rating),
    licensed: shelves.map(({ licensed }) => licensed),
});

/**
 * The controls of the filters (MetadataFilters): the choices are the values that the library has, and the one in use. A
 * filter without any choice is left out.
 *
 * @param {Object<string, string>} filters readFilters()
 * @param {Object<string, (string|boolean|null)[]>} values valuesOf()
 * @returns {{name: string, label: string, value: string, options: {value: string, label: string}[]}[]}
 */
export const filterFields = (filters, values) => Object.entries(filters).map(([name, value]) => {
    const { label, values: list, choices } = FILTERS[name];
    const used = name === 'genre' ? splitNames(value) : [value].filter(Boolean);
    const found = new Set([...(values[list] ?? []).filter(item => item !== null).map(String), ...used]);
    const sorted = choices?.filter(choice => found.has(choice)) ?? [...found].sort((a, b) => a.localeCompare(b));
    return { name, label, value, options: sorted.map(choice => ({ value: choice, label: nameOf(name, choice) })) };
}).filter(({ options }) => options.length > 0);

/**
 * Whether a shelf passes the filters, as the server does it for the manga: it has every genre, and the names are exact.
 *
 * @param {Object} shelf ShelfSummary
 * @param {Object<string, string>} filters readFilters() of SHELF_FILTERS
 * @returns {boolean}
 */
export function matchesFilters(shelf, { genre, author, series_status: status, content_rating: rating, licensed }) {
    return splitNames(genre).every(name => shelf.genres.includes(name))
        && (author === '' || shelf.authors.includes(author))
        && (status === '' || shelf.status === status)
        && (rating === '' || shelf.content_rating === rating)
        && (licensed === '' || String(shelf.licensed) === licensed);
}
