export const TRACKER_CATALOG = {
    myanimelist: {
        key: "myanimelist",
        label: "MyAnimeList",
        shortLabel: "MAL",
        animeUrlPattern: /^https:\/\/myanimelist\.net\/anime\/(\d+)(?:\/.*)?$/,
        animePlaceholder: "https://myanimelist.net/anime/xxxxx",
        buildAnimeUrl: (id) => `https://myanimelist.net/anime/${id}`,
    },
    anilist: {
        key: "anilist",
        label: "AniList",
        shortLabel: "AL",
        animeUrlPattern: /^https:\/\/anilist\.co\/anime\/(\d+)(?:\/.*)?$/,
        animePlaceholder: "https://anilist.co/anime/xxxxx",
        buildAnimeUrl: (id) => `https://anilist.co/anime/${id}`,
    },
};
