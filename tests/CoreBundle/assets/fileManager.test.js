import assert from "node:assert/strict";
import { test } from "node:test";
import { folderAddress, folderOfLink, parseAddress } from "../../../src/CoreBundle/assets/components/file-manager/address.js";
import { clipboardAfterPaste, describeRefused } from "../../../src/CoreBundle/assets/components/file-manager/files/clipboard.js";
import { isLoaded, loadThumbnail } from "../../../src/CoreBundle/assets/components/file-manager/files/thumbnailQueue.js";
import { hasUnknownTags, tagsChange, tagsInUse, tagsOf, withChangedTags } from "../../../src/CoreBundle/assets/components/file-manager/tags/fileTags.js";

test("the folder a link of the panel opens", () => {
    // As FilesOperationProgress writes them
    assert.equal(folderOfLink("/files", "/files/Films%20%282026%29"), "/Films (2026)/");
    assert.equal(folderOfLink("/files", "/files"), "/");
    assert.equal(folderOfLink("/files", "/files?path=/old.PHP/x%20y"), "/old.PHP/x y/");
    // Of another file manager, or of another page
    assert.equal(folderOfLink("/files/series", "/files/films/Suzume"), null);
    assert.equal(folderOfLink("/libraries/4/files", "/libraries/41/files/Saga"), null);
    assert.equal(folderOfLink("/files", "/filesystem"), null);

    for (const id of ["/", "/a%2Fb/", "/È #1? 100%/x+y/", "/a.php/"]) {
        const { pathname, search } = folderAddress("/files", id);
        assert.equal(folderOfLink("/files", pathname + search), id);
    }
});

test("only what was refused stays in the clipboard", () => {
    const clipboard = { action: "cut", from: "/", items: [{ id: "/a.mkv" }, { id: "/b.mkv" }] };

    assert.deepEqual(clipboardAfterPaste(clipboard, [{ id: "/b.mkv", reason: "Taken" }]), { action: "cut", from: "/", items: [{ id: "/b.mkv" }] });
    assert.equal(clipboardAfterPaste(clipboard, []), null);
});

test("why files were refused", () => {
    const refused = count => Array.from({ length: count }, (_, i) => ({ id: `/Trips/${i}.mkv`, reason: "Taken!" }));

    assert.equal(describeRefused(refused(1)), "0.mkv: Taken!");
    assert.equal(describeRefused(refused(5)), "0.mkv: Taken! 1.mkv: Taken! 2.mkv: Taken! and 2 more");
});

const LOADED = { loaded: true, retryAfter: 0 };
const NONE = { loaded: false, retryAfter: 0 };
const BUSY = { loaded: false, retryAfter: 1000 };
// Lets the promises that are over go on
const settle = () => new Promise(resolve => {
    setImmediate(resolve);
});

test("two thumbnails are asked for at a time", async () => {
    const asked = [];
    const answers = {};
    const load = url => new Promise(resolve => {
        asked.push(url);
        answers[url] = resolve;
    });
    const shown = [];
    const forget = ["a", "b", "c", "d"].map(url => loadThumbnail(url, load, () => shown.push(url)));

    assert.deepEqual(asked, ["a", "b"]);
    // Out of view before its turn
    forget[2]();
    answers.a(LOADED);
    answers.b(NONE);
    await settle();
    assert.deepEqual([asked, shown], [["a", "b", "d"], ["a"]]);
    assert.deepEqual(["a", "b"].map(isLoaded), [true, false]);
    answers.d(LOADED);
    await settle();
});

test("a thumbnail the server is too busy for lets the others go on, and is asked for again while it is in view", async t => {
    t.mock.timers.enable({ apis: ["setTimeout"] });
    const asked = [];
    let answer = BUSY;
    const load = async url => {
        asked.push(url);
        return url.startsWith("ready") ? LOADED : answer;
    };
    const shown = [];
    const [, leave] = ["new", "left", "ready 1", "ready 2"].map(url => loadThumbnail(url, load, () => shown.push(url)));

    await settle();
    t.mock.timers.tick(999);
    await settle();
    assert.deepEqual(asked, ["new", "left"], "A busy server gets two requests a second");
    leave();
    t.mock.timers.tick(1);
    await settle();
    assert.deepEqual([asked, shown], [["new", "left", "ready 1", "ready 2", "new"], ["ready 1", "ready 2"]]);

    answer = LOADED;
    t.mock.timers.tick(1000);
    await settle();
    assert.deepEqual([asked.slice(5), shown], [["new"], ["ready 1", "ready 2", "new"]]);
});

test("a request that fails does not hold the others", async () => {
    const shown = [];
    ["x", "y"].forEach(url => loadThumbnail(url, () => Promise.reject(new Error("offline")), () => shown.push(url)));
    loadThumbnail("z", async () => LOADED, () => shown.push("z"));
    await settle();
    assert.deepEqual(shown, ["z"]);
});

test("a search for a text, for some tags or for both is in the address", () => {
    const searchOf = search => {
        const { query, tags, inFolder, fileName } = parseAddress("/files", { pathname: "/files/Saga", search });
        return [query, tags, inFolder, fileName];
    };

    assert.deepEqual(searchOf("?q=time%20loop"), ["time loop", [], false, null]);
    assert.deepEqual(searchOf("?tags=3,7&in=folder&file=a.txt"), [null, [3, 7], true, null]);
    assert.deepEqual(searchOf("?q=loop&tags=7,3,7,x,-1,,2.5"), ["loop", [7, 3], false, null]);
    // Nothing to search
    assert.deepEqual(searchOf("?tags=&in=folder&file=a.txt"), [null, [], false, "a.txt"]);

    for (const show of [{ query: "a&b", tags: [], inFolder: true }, { query: null, tags: [3, 7], inFolder: false }, { query: "x", tags: [1], inFolder: true }]) {
        const { folderId, fileName, ...shown } = parseAddress("/files", folderAddress("/files", "/Saga/", show));
        assert.deepEqual([folderId, fileName, shown], ["/Saga/", null, show]);
    }
    assert.equal(folderAddress("/files", "/", { tags: [], inFolder: true }).search, "");
});

const TAGS = [{ id: 7, name: "Dub", color: "blue", count: 2 }, { id: 3, name: "To watch", color: "red", count: 1 }];

test("the tags of an entry are in the order of the list", () => {
    assert.deepEqual(tagsOf(TAGS, [3, 7]).map(({ name }) => name), ["Dub", "To watch"]);
    assert.deepEqual(tagsOf(TAGS, [9]), []);
    assert.deepEqual(tagsOf(TAGS), []);

    assert.equal(hasUnknownTags(TAGS, [{ tags: [3] }, {}]), false);
    assert.equal(hasUnknownTags(TAGS, [{ tags: [3, 9] }]), true);
});

test("the entries get the tags that the server answers with", () => {
    const entries = [{ id: "/a/", key: "/a", tags: [] }, { id: "/b.txt", key: "/b.txt", tags: [3] }];

    assert.deepEqual(withChangedTags(entries, [{ key: "/a", tags: [7] }, { key: "/gone", tags: [7] }]), [{ id: "/a/", key: "/a", tags: [7] }, entries[1]]);
    assert.equal(withChangedTags(entries, [{ key: "/gone", tags: [7] }]), entries);
});

test("what changes in the field of an entry", () => {
    assert.deepEqual(tagsChange(TAGS, ["To watch", "New"]), { add: ["New"], remove: [7] });
    assert.deepEqual(tagsChange([], ["New"]), { add: ["New"], remove: [] });
});

test("the tags of several entries, with how many have each", () => {
    const inUse = tagsInUse(TAGS, [{ tags: [3] }, { tags: [3, 9] }, {}]);

    assert.deepEqual(inUse.map(({ id, on }) => [id, on]), [[3, 2]]);
});
