# Metadata of a Series

What a series is about (description, authors, genres, status...) comes from [MangaBaka](https://mangabaka.org). `CoreBundle` has what does not depend on the site that shows it. [`MangaBundle`](../../../../MangaBundle/README.md#7-metadata) uses it for its series, [`BooksBundle`](../../../../BooksBundle/README.md#412-the-series-of-a-shelf) for its shelves.

---

## 1. MangaBaka

**The source** (`MangaBakaClient`) is a public API without a key. Its data are under CC BY-NC-SA 4.0: personal use, with a visible credit. The ratings and some texts come from AniList, MyAnimeList and other sites, under their own terms. What is read of a series is in `MetadataSeries`. The texts are in English and in Markdown: the site keeps plain text (`MetadataText`). A genre that MangaBaka marks as a spoiler is left out. The content rating (`ContentRating`: safe, suggestive, erotica or pornographic) and whether the series is licensed in English are kept as they come, and a value that is not known is the same as none. Nothing is hidden because of them.

**The requests.** MangaBaka allows 180 a minute, and 30 searches. The ones of one process are a second apart, two after a search, so every site must use the same service. The worker tries a failed request again up to 3 times, and after a `429` it waits as long as `Retry-After` says (`retry_failed`). A request made for a page (a search, a match, the covers) is never tried again: at the first failure, or after 5 seconds without an answer, the page gets a `503` (`MetadataRequestTrait`). An admin waits for it, and it keeps one of the few PHP-FPM processes busy.

**How late it can be.** The CDN of MangaBaka keeps an answer for up to 7 days, so a text corrected there can take that long.

**The other sources** were tried on 2026-12-28, and none is complete down to the chapter:

| Source | What is missing |
| :--- | :--- |
| Kitsu | It names the chapters only "Chapter 1", "Chapter 2" |
| MangaDex | Titles for some chapters only, written by who uploads them (40 of 201 in one series), and few covers |
| MangaUpdates | It is already a source of MangaBaka. It counts fewer chapters (in 28 series of 33), has nothing on the volumes, and its covers are 400 px wide at most |

## 2. The row of a series

Each site has its own tables and its own update: `SeriesMetadata` for the series of the manga, `ShelfMetadata` for the shelves of the books and `ShelfPart` for their sub-folders. The parts below are common:

| Class | What it does |
| :--- | :--- |
| `Entity/SeriesMetadataTrait` | The columns of the entity of a site, what MangaBaka changes in them (`fill()`) and what an admin does (`edit()`). The entity adds the series it is about, and implements `SeriesMetadataInterface`, the type that the other classes know |
| `Entity/MetadataFieldsTrait` | The locks and the cover, also for a row that is about a part of a series |
| `MetadataMatcher` | Looks for the match of a series, among the novels or among the other types |
| `SeriesMetadataEditor` | Saves what an admin writes: `Model/Metadata/SeriesMetadataInput` is the body of the request |
| `Model/Metadata/SeriesMetadataView` | The match and the metadata as the API answers them |
| `Model/Metadata/MetadataFilter` | The filters of a list by the metadata of its series (below) |

**The automatic match** is set only when it is certain. One of the names of the series (its title, its folder) must be one of the titles of exactly one result, among the ones of a type the series can have (`MetadataMatcher`). Upper case, accents, punctuation and what is in brackets do not count (`MetadataTitle`). The books have two more ways: a shelf can be found by its entry on AniList, and a sub-folder is looked for among the series related to the one of its shelf (`ShelfMatcher`, §4.12 of their [guide](../../../../BooksBundle/README.md#412-the-series-of-a-shelf)).

**The locks.** Changing a field locks it, and `fill()` never changes a locked field. The fields that an admin cannot write (the type, the content rating, the licence, the rating, the totals) have no lock, so every refresh writes them. The title is in the row of the series: it follows MangaBaka only when it is not locked, and still is the name of the folder or the last title that was taken (`followsTitle()`). For the books that title is the one of RanobeDB, never the one of MangaBaka (§4.12 of their [guide](../../../../BooksBundle/README.md)).

**Two rows that become one**, when a file or a folder is relinked (`AbstractRelinkedMetadata`): what an admin corrected in the one that goes passes to the one that stays, with its stored cover. Where both were corrected, the one that stays counts.

**The filters of a list.** `MetadataFilter` is a second `#[MapQueryString]` argument of the action of a list, and adds its conditions to the query of the list (`apply()`):

| Parameter | What it filters |
| :--- | :--- |
| `genre` | One or more genres with a comma between them (`Comedy,Slice of Life`), at most 255 characters: a series must have all of them |
| `author` | One author. The artists do not count |
| `series_status` | A value of `MetadataStatus`. `status` is the reading status in the list of the books |
| `content_rating` | A value of `ContentRating` |
| `licensed` | `true` or `false`: licensed in English |

- A genre and an author must be written as in the metadata, also in upper and lower case, and a part of the name is not enough. The columns are JSON, so each one is a `LIKE` on the text of the list with the quotes around the name (`has()`), as a bound parameter. `contains()` is the pattern of a search, for a part of a name.
- A series without metadata, or without the one that is asked for, matches no filter. This is also why a filter by content rating or licence finds nothing before the first refresh.
- The choices of the pages are the values that the series of the library have (`values()`).

## 3. Covers

A cover that is not made from the files of the site is **stored**: an image of MangaBaka, or one an admin sent. What the automatic cover is depends on the site.

| Class | What a site gives it |
| :--- | :--- |
| `CoverStore`: the files, as `series/5/{version}` | Its folder below `var/share/<env>/`, which a deploy does not touch, and its filters of LiipImagine. Without the filters `clean()` would also remove the images of the other sites with the same path |
| `AbstractCoverManager`: the list of MangaBaka (kept for an hour), choose, upload, back to the automatic one | The covers of an owner in their order, its row read again after the download, its folder, and the filters to make at once |

The version in the path changes with the image, so the browser never shows its copy of the old one. A cover that an admin chose or sent is locked.

**An image from outside** is recognised by its content and made again as a JPEG at most 1200 px wide (`CoverImage`), so nothing else in the file is kept. An animation, or an image with more than 50 million pixels, is refused. A download takes only an `https` address of MangaBaka (`CoverAddress`), follows no redirect (its CDN never sends one, checked on 2026-12-28) and stops after 10 MB.

## 4. The pages

In `assets/components/metadata/`:

| Component | What it is |
| :--- | :--- |
| `LockableItem` | A field of a form with its lock. The form is an `EditDrawer` (`components/detail/`) with a `LocksItem`, and `onEdit={lockEdited(…)}` locks what the user changes |
| `MetadataFields`, `SourceFields` | The metadata of a series, and where its files come from |
| `ReplaceLockedCheckbox` | "Replace the locked fields too", in the question of a refresh |
| `metadataFilters.js` | The filters of the lists: which ones are in the address, their choices, their tags, and which shelves pass them (`matchesFilters()`: the index of the shelves is filtered in the browser, with the rules of the server) |
| `metadata.js` | The values of the form (`metadataValues()`) and what to save of it (`changedMetadata()`): a refresh can run while the drawer is open, so only what the user changed replaces what the server has now |

The ones that show a cover are in `BooksBundle`, in `assets/components/library/series/`, next to the cover of a card (`ItemCover`): `SeriesOverview` (the top of the page of a series), `MatchDrawer`, `CoverPicker` and `SeriesSearch` (the search of a series on another site, which the books also use for RanobeDB). A site gives them its requests as functions.

## 5. Tests

`tests/CoreBundle/MangaBakaTestTrait` gives a test the answers of MangaBaka, reduced from real ones.

| Test | Covers |
| :--- | :--- |
| `tests/CoreBundle/Service/Metadata/MangaBakaClientTest` | What is read from the answers and which ones are errors, the pause between two requests, when a request is tried again, the limits of a download |
| `tests/CoreBundle/Service/Metadata/MetadataMatcherTest` | When a match is certain |
| `tests/CoreBundle/Model/Metadata/*` | Which titles are the same, the plain text, what is read of a series, which images are refused; what a filter finds in a JSON column (quotes, accents, `%` and `_`), its conditions, the query string of the two lists |
| `tests/CoreBundle/assets/metadata.test.js` (`npm test`) | The address of a series on MangaBaka, the locks, what is saved after a form |
| `tests/CoreBundle/assets/metadataFilters.test.js` (`npm test`) | The filters of an address, their choices, how each one is removed, which shelves pass them |

The rest is covered by the tests of the two sites, mostly of the manga: the locks, what an admin writes and what the pages get (`MetadataUpdaterTest`, `MetadataViewTest`), the stored covers (`CoverManagerTest`, `CoverStoreTest`), two rows that become one (`SeriesRelinkerTest`).
