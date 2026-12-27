import { errorDetail, settlePool } from "@CoreBundle/api-utils";
import createBackendApi from "@GamesBundle/components/BackendApi";
import { App as AntdApp } from "antd";
import React from "react";

// Each provider has its own queue, so that a slow one does not hold the profiles of the others
const STATUS_REQUESTS_AT_ONCE = 2;

// As the notes cache of the server (ms): sooner, the answers would be the same
const DATA_LIFETIME = 5 * 60 * 1000;

/**
 * A game profile of the dashboard.
 *
 * @typedef {Object} DashboardEntry
 * @property {string} key unique among the providers (profile ids are unique only within one)
 * @property {Object} provider descriptor of its provider
 * @property {Object} account
 * @property {Object} profile
 */

/**
 * Live status of an entry: `data` is the last answer, kept while a new one loads and when it fails.
 *
 * @typedef {{ loading: boolean, error: string|null, data: Object|null }} DashboardStatus
 */

/**
 * The active profiles of the user in every provider, then the live status of each one.
 *
 * @param {Object[]} providers granted provider descriptors
 * @returns {{
 *     entries: DashboardEntry[]|null,
 *     statuses: Object<string, DashboardStatus>,
 *     error: string|null,
 *     loading: boolean,
 *     load: (options?: { fresh?: boolean }) => Promise<void>,
 *     loadStatus: (entry: DashboardEntry, options?: { fresh?: boolean }) => Promise<void>,
 * }} entries is null until the first answer; error is about the list of profiles
 */
export default function useDashboard(providers) {
    const app = AntdApp.useApp();
    const { list, byProvider } = React.useMemo(() => ({
        list: createBackendApi("/api", app),
        byProvider: Object.fromEntries(providers.map(({ key }) => [key, createBackendApi(`/api/${key}`, app)])),
    }), [providers, app]);

    const [entries, setEntries] = React.useState(null);
    const [statuses, setStatuses] = React.useState({});
    const [error, setError] = React.useState(null);
    const [runningLoads, setRunningLoads] = React.useState(0);
    // Numbers of the last load() started and of the one whose profiles are shown. A load takes the place of the previous
    // one only when its profiles arrive: if they do not, the previous one still reads the profiles that wait in its queue
    const startedLoad = React.useRef(0);
    const shownLoad = React.useRef(0);
    const loadedAt = React.useRef(0);

    const patchStatus = React.useCallback((key, changes) => {
        setStatuses((current) => ({ ...current, [key]: { data: null, error: null, ...current[key], ...changes } }));
    }, []);

    const loadStatus = React.useCallback(({ key, provider, profile }, { fresh = false } = {}) => {
        patchStatus(key, { loading: true });

        return byProvider[provider.key]
            .gameProfiles()
            // Without live data there is no cache to skip, and the refreshes are counted
            .getStatus(profile.id, { fresh: fresh && profile.status_sections.length > 0 })
            .then(
                (res) => patchStatus(key, { loading: false, error: null, data: res.data }),
                (err) => patchStatus(key, { loading: false, error: errorDetail(err) }),
            );
    }, [byProvider, patchStatus]);

    const load = React.useCallback(async ({ fresh = false } = {}) => {
        const id = ++startedLoad.current;
        loadedAt.current = Date.now();
        setRunningLoads((count) => count + 1);

        try {
            const res = await list.gameProfiles().getAll();
            if (id < shownLoad.current) {
                return;
            }
            shownLoad.current = id;
            const loaded = res.data.map(({ provider, account, profile }) => ({
                key: `${provider}:${profile.id}`,
                provider: providers.find(({ key }) => key === provider),
                account,
                profile,
            }));
            setEntries(loaded);
            setError(null);
            loaded.forEach(({ key }) => patchStatus(key, { loading: true }));

            await Promise.all(providers.map((provider) => settlePool(
                loaded.filter((entry) => entry.provider === provider),
                STATUS_REQUESTS_AT_ONCE,
                (entry) => loadStatus(entry, { fresh }),
                { shouldContinue: () => id === shownLoad.current },
            )));
        } catch (err) {
            if (id > shownLoad.current) {
                setError(errorDetail(err));
                loadedAt.current = 0;
            }
        } finally {
            setRunningLoads((count) => count - 1);
        }
    }, [list, providers, loadStatus, patchStatus]);

    React.useEffect(() => {
        load();

        return () => {
            shownLoad.current = ++startedLoad.current;
        };
    }, [load]);

    // A page left open shows the data of its last load: a new day can have started since then
    React.useEffect(() => {
        const loadWhenOld = () => {
            if (document.visibilityState === "visible" && Date.now() - loadedAt.current > DATA_LIFETIME) {
                load();
            }
        };
        document.addEventListener("visibilitychange", loadWhenOld);

        return () => document.removeEventListener("visibilitychange", loadWhenOld);
    }, [load]);

    return { entries, statuses, error, loading: runningLoads > 0, load, loadStatus };
}
