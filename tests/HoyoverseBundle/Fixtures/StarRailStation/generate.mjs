// Generates the synthetic Star Rail Station backups used by the importer tests, with the real LZ-String library.
// Run from a directory where lz-string is installed (npm install --no-save lz-string@1.5.0):
//   node tests/HoyoverseBundle/Fixtures/StarRailStation/generate.mjs
import { writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const require = createRequire(join(process.cwd(), "package.json"));
const LZString = require("lz-string");
const here = dirname(fileURLToPath(import.meta.url));

const warp = (uid, itemId, iso, gachaType, gachaId, rarity, extra = {}) => ({
    uid,
    itemId,
    timestamp: Date.parse(iso),
    gachaType,
    gachaId,
    rarity,
    manual: false,
    pity4: 1,
    pity5: 1,
    pullNo: 1,
    result: 0,
    anchorItemId: "0",
    sort: 9999,
    ...extra,
});

// Shared by both profiles: the old profile is a copy of the account
const standard = warp("1700000000000000101", 20019, "2023-04-30T10:00:00.000Z", 1, 1001, 3);
const event = warp("1700000000000000201", 1004, "2023-05-01T10:00:00.000Z", 11, 2001, 5);

const backup = (version, stores, profiles, curAccountIdx) =>
    "srs" + LZString.compressToUTF16(JSON.stringify({
        version,
        profiles,
        storageActionIdx: 1,
        nextIdx: 3,
        data: { stores },
        curAccountIdx,
    }));

const twoProfiles = {
    "1": { id: "abc12345", name: "Default", key: "1" },
    "2": { id: "abc12345", name: "Main ✨🐱", key: "2" },
};

const twoProfileStores = {
    "1_warp-v2": { types: {}, banners: {}, identities: {}, items_1: [standard], items_11: [event] },
    "2_warp-v2": {
        types: {},
        banners: {},
        identities: {},
        items_1: [standard],
        items_2: [],
        items_11: [event, warp("1700000000000000202", 1506, "2026-07-15T10:00:05.000Z", 11, 2084, 5)],
        items_12: [warp("1700000000000000301", 20019, "2026-07-15T10:00:00.000Z", 12, 3084, 3)],
        items_21: [
            warp("1700000000000000501", 1014, "2025-08-01T12:00:00.000Z", 21, 5001, 5),
            warp("manual-0001", 1015, "2025-08-02T10:00:00.000Z", 21, 5001, 5, { manual: true }),
        ],
        items_22: [warp("1700000000000000601", 23050, "2025-08-01T12:05:00.000Z", 22, 6001, 4)],
    },
    "2_calculator": {},
    "2_warp-social": { name: "", icon: 0, presets: [], dupePresets: [] },
    profileDataNew: { curAccountId: 2, curAccountIdx: 3, accountStore: twoProfiles },
};

const files = {
    // Two profiles of the same account, emoji in a name, every warp type, a warp added by hand
    "backup-two-profiles.dat": backup(2, twoProfileStores, twoProfiles, "2"),
    // A single profile without the lists of the Collaboration Warps
    "backup-single-profile.dat": backup(2, {
        "1_warp-v2": { types: {}, banners: {}, identities: {}, items_1: [standard], items_11: [event] },
    }, { "1": { id: "def67890", name: "Default", key: "1" } }, "1"),
    "backup-version-3.dat": backup(3, twoProfileStores, twoProfiles, "2"),
    // gachaType of the warp does not match its list
    "backup-invalid-warp.dat": backup(2, {
        "1_warp-v2": { items_11: [warp("1700000000000000201", 1004, "2023-05-01T10:00:00.000Z", 12, 2001, 5)] },
    }, { "1": { id: "def67890", name: "Default", key: "1" } }, "1"),
    "backup-no-warps.dat": backup(2, {
        "1_warp-v2": { types: {}, items_1: [], items_11: [] },
    }, { "1": { id: "def67890", name: "Default", key: "1" } }, "1"),
};

for (const [name, content] of Object.entries(files)) {
    writeFileSync(join(here, name), content, "utf8");
}

// Reference output of the real library for the LzStringDecoder test (emoji and repeated text)
const sample = "Star Rail Station ✨🐱 backup ".repeat(20) + "€ end";
writeFileSync(join(here, "../../../GamesBundle/Service/Pull/Fixtures/lz-utf16-sample.json"), JSON.stringify({
    plain: sample,
    compressed: LZString.compressToUTF16(sample),
}, null, 2) + "\n", "utf8");
