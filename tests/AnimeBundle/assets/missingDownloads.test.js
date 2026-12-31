import assert from "node:assert/strict";
import { test } from "node:test";
import { countEpisodes, downloadMissing, hasWork } from "../../../src/AnimeBundle/assets/components/dashboard/missingDownloads.js";
import { stopsEveryItem } from "../../../src/CoreBundle/assets/components/selection/bulkResult.js";

const PAGE = "https://provider.test/play/show.abc/1";
const ID = 1;

const missingRow = (episodes, reason, downloadId = null, animeId = ID) => ({ episodes, reason, download_id: downloadId, anime_id: animeId });
const result = (episode, outcome = "created", message = null) => ({
    episode_url: `/${episode}`,
    provider_episode: episode,
    outcome,
    message,
    default_selected: ["created", "retried", "waiting_link"].includes(outcome),
});
const httpError = (status, detail) => Object.assign(new Error(detail), { response: { status, data: { detail } } });

/**
 * A server with these missing episodes, whose page has `onPage`. What is queued is in progress at the next reading, as
 * on the real one. `calls` are the requests that change something, or read the provider.
 */
function server({ rows, onPage = [], diskRead = true, search = {}, outcomes = {}, inTemp = [], retry = () => {}, add = () => {}, gone = () => [] }) {
    const calls = [];
    const inProgress = matches => {
        rows = rows.map(row => matches(row) ? { ...row, reason: "in_progress" } : row);
    };
    return {
        calls,
        seasonFolders: () => ({
            details: async () => ({ data: { missing: { disk_read: diskRead, rows } } }),
        }),
        downloads: () => ({
            retry: async id => {
                calls.push(["retry", id]);
                retry(id);
                inProgress(row => row.download_id === id);
            },
            add: async request => {
                calls.push([request.save ? "save" : "preview", request.episode_urls]);
                assert.deepEqual({ ...request, save: null, episode_urls: null }, { url: PAGE, all: false, filter: true, manual: true, save: null, episode_urls: null });
                add(request);
                if (request.save) {
                    inProgress(row => request.episode_urls.includes(`/${row.episodes}`));
                }
                const missing = gone(request);
                const results = request.episode_urls.filter(url => !missing.includes(url)).map(url => ({
                    ...result(url.slice(1), ...(outcomes[url.slice(1)] ?? [])),
                    no_season_folder: inTemp.includes(url.slice(1)),
                }));
                return { data: { missing, results } };
            },
        }),
        listAnime: () => ({
            searchMissing: async () => {
                calls.push(["search"]);
                const wanted = rows.filter(row => ["never_downloaded", "not_out"].includes(row.reason) && row.anime_id === ID);
                const found = search.status ? [] : wanted.filter(row => onPage.includes(row.episodes));
                return {
                    data: {
                        status: wanted.length === 0 ? "nothing_missing" : "ready",
                        page_url: PAGE,
                        episodes: found.map(row => ({ episode_url: `/${row.episodes}` })),
                        // Only a page that was read tells what it does not have
                        not_found: search.status ? "" : wanted.filter(row => row.reason === "never_downloaded" && !found.includes(row)).map(row => row.episodes).join(", "),
                        ...search,
                    },
                };
            },
        }),
    };
}

const download = (api, again = false, isStopped = () => false) => downloadMissing(api, "myanimelist", ID, {
    again,
    isStopped,
    notFoundText: ({ not_found: notFound }) => notFound ? `Not on the page: ${notFound}.` : null,
    outcomeText: ({ outcome, message }) => message ?? outcome,
});
const detailOf = async promise => {
    try {
        await promise;
    } catch (err) {
        assert.equal(stopsEveryItem(err), false);
        return err.response.data.detail;
    }
    return assert.fail("it should have been refused");
};

test("the episodes whose file is gone count only when they are asked for", () => {
    const rows = [
        { reasons: [{ reason: "never_downloaded", count: 3 }, { reason: "file_missing", count: 12 }], not_out: 2 },
        { reasons: [{ reason: "failed", count: 1 }, { reason: "cancelled", count: 1 }], not_out: 0 },
        // Its page is not read, so the ones that may not be out are not looked for
        { reasons: [{ reason: "file_missing", count: 4 }], not_out: 5 },
    ];
    assert.deepEqual(countEpisodes(rows), { neverDownloaded: 3, retried: 2, gone: 16, notOut: 2 });
    assert.deepEqual(rows.map(row => hasWork(row, false)), [true, true, false]);
    assert.deepEqual(rows.map(row => hasWork(row, true)), [true, true, true]);
});

test("the never downloaded episodes are previewed, then saved", async () => {
    const api = server({ rows: [missingRow("3", "never_downloaded"), missingRow("4", "file_missing", 74), missingRow("5", "never_downloaded")], onPage: ["3", "5"] });

    await download(api);

    assert.deepEqual(api.calls, [["search"], ["preview", ["/3", "/5"]], ["save", ["/3", "/5"]]]);
});

test("a failed or cancelled download is retried, once for all its episodes, and one whose file is gone only when asked", async () => {
    const rows = [
        missingRow("1", "failed", 71),
        missingRow("2", "cancelled", 72),
        missingRow("3", "file_missing", 73),
        missingRow("5", "file_missing", 73),
        missingRow("6", "removed", 76),
        missingRow("7", "in_progress", 77),
        // Of the other anime of the folder
        missingRow("8", "failed", 78, 2),
    ];
    const without = server({ rows });
    await download(without);
    assert.deepEqual(without.calls, [["retry", 71], ["retry", 72]]);

    const withThem = server({ rows });
    await download(withThem, true);
    assert.deepEqual(withThem.calls, [["retry", 71], ["retry", 72], ["retry", 73]]);
});

test("only what the preview would tick is saved, and the rest is said", async () => {
    const api = server({
        rows: ["1", "2", "3", "4"].map(episode => missingRow(episode, "never_downloaded")),
        onPage: ["1", "2", "3", "4"],
        outcomes: { 2: ["redownload"], 3: ["already_downloaded"], 4: ["already_downloaded"] },
    });

    assert.equal(await detailOf(download(api)), "1 download queued. Episode 2: redownload. Episodes 3, 4: already_downloaded.");
    assert.deepEqual(api.calls.at(-1), ["save", ["/1"]]);
});

test("an episode that would go to the temp folder is not saved: its anime left the list of the main tracker", async () => {
    const api = server({ rows: [missingRow("1", "never_downloaded"), missingRow("2", "never_downloaded")], onPage: ["1", "2"], inTemp: ["2"] });

    assert.equal(await detailOf(download(api)), "1 download queued. Episode 2: Its file would go to the temp folder, because the anime is not in the list of this tracker.");
    assert.deepEqual(api.calls.at(-1), ["save", ["/1"]]);
});

test("an episode that leaves the page meanwhile is said", async () => {
    for (const save of [false, true]) {
        const api = server({
            rows: [missingRow("1", "never_downloaded"), missingRow("2", "never_downloaded")],
            onPage: ["1", "2"],
            gone: request => request.save === save ? ["/2"] : [],
        });

        assert.equal(await detailOf(download(api)), "1 download queued. 1 episode is no longer on the page.");
    }
});

test("Stop leaves out what was not sent yet", async () => {
    const rows = [missingRow("1", "failed", 71), missingRow("2", "failed", 72), missingRow("3", "never_downloaded")];
    const api = server({ rows, onPage: ["3"] });
    const stopped = () => api.calls.length > 0;

    assert.equal(await detailOf(download(api, false, stopped)), "1 download queued. Stopped before the end.");
    assert.deepEqual(api.calls, [["retry", 71]]);

    const episodes = Array.from({ length: 120 }, (_, index) => String(index + 1));
    const long = server({ rows: episodes.map(episode => missingRow(episode, "never_downloaded")), onPage: episodes });
    assert.equal(await detailOf(download(long, false, () => long.calls.length >= 3)), "50 downloads queued. Stopped before the end.");
    assert.deepEqual(long.calls.map(([call]) => call), ["search", "preview", "save"]);
});

test("nothing is saved when the preview would tick nothing", async () => {
    const api = server({ rows: [missingRow("1", "never_downloaded")], onPage: ["1"], outcomes: { 1: ["rejected_provider", "The series follows another provider."] } });

    assert.equal(await detailOf(download(api)), "Episode 1: The series follows another provider.");
    assert.deepEqual(api.calls.map(([call]) => call), ["search", "preview"]);
});

test("the episodes that are not on the page are said, after what was queued", async () => {
    const api = server({ rows: [missingRow("1", "failed", 71), missingRow("2", "never_downloaded"), missingRow("3", "never_downloaded")], onPage: ["2"] });

    assert.equal(await detailOf(download(api)), "2 downloads queued. Not on the page: 3. Open its row to look on another page.");
});

test("a page that cannot be used is said, and the others go on", async () => {
    const rows = [missingRow("1", "never_downloaded")];
    assert.equal(await detailOf(download(server({ rows, search: { status: "no_page", message: "No page." } }))), "No page. Open its row to look on another page.");
    assert.equal(
        await detailOf(download(server({ rows, search: { status: "unreadable", message: "HTTP 404" } }))),
        "The provider page could not be read: HTTP 404. Open its row to look on another page.",
    );
});

test("a refused request does not hide what was queued before it", async () => {
    const api = server({
        rows: [missingRow("1", "failed", 71), missingRow("2", "failed", 72), missingRow("3", "never_downloaded")],
        onPage: ["3"],
        retry: id => {
            if (id === 71) {
                throw httpError(409, "The episode is being downloaded right now.");
            }
        },
        add: () => {
            throw httpError(400, "Not in your list.");
        },
    });

    assert.equal(await detailOf(download(api)), "1 download queued. Episode 1: The episode is being downloaded right now. Not in your list.");
});

test("Try again does not send again what the first run queued", async () => {
    let refused = true;
    const api = server({
        rows: [missingRow("1", "failed", 71), missingRow("2", "never_downloaded"), missingRow("3", "failed", 73)],
        onPage: ["2"],
        retry: id => {
            if (id === 73 && refused) {
                throw httpError(409, "Busy.");
            }
        },
    });
    await assert.rejects(download(api));
    refused = false;
    api.calls.length = 0;

    await download(api);

    assert.deepEqual(api.calls, [["retry", 73]]);
});

test("a library that cannot be read stops the other anime too", async () => {
    for (const options of [{ diskRead: false }, { search: { status: "library_unreachable", message: "Try again later." } }]) {
        const api = server({ rows: [missingRow("1", "never_downloaded")], ...options });
        await assert.rejects(download(api), stopsEveryItem);
        assert.equal(api.calls.some(([call]) => call === "preview"), false);
    }
});

test("an error that every anime would get stops at once", async () => {
    const api = server({
        rows: [missingRow("1", "failed", 71), missingRow("2", "never_downloaded")],
        retry: () => {
            throw httpError(401, "Log in again.");
        },
    });

    await assert.rejects(download(api), stopsEveryItem);
    assert.deepEqual(api.calls, [["retry", 71]]);
});

test("a long series is asked for in parts", async () => {
    const episodes = Array.from({ length: 120 }, (_, index) => String(index + 1));
    const api = server({ rows: episodes.map(episode => missingRow(episode, "never_downloaded")), onPage: episodes });

    await download(api);

    assert.deepEqual(api.calls.filter(([call]) => call === "save").map(([, urls]) => urls.length), [50, 50, 20]);
});
