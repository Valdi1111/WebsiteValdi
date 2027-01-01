import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * Backend API client shared by every game provider. One instance is created per provider
 * (see ProviderScope) with that provider's base URL, e.g. "/api/hoyoverse".
 * Endpoints a provider does not implement are simply never called by its UI.
 *
 * @typedef {Object} GamesAccountsAPI
 * @property {() => Promise<axios.AxiosResponse<any>>} get
 * @property {(data: Object) => Promise<axios.AxiosResponse<any>>} add
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} sync
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} delete
 * @property {(loginSessionId: string) => string} getCaptchaFrameUrl URL of the captcha page served for an iframe (Elementa Games, Tencent captcha)
 */

/**
 * @typedef {Object} GamesGameProfilesAPI
 * @property {() => Promise<axios.AxiosResponse<Array<{ provider: string, account: Object, profile: Object }>>>} getAll Active profiles of every provider, for the dashboard: only on the client of "/api"
 * @property {(accountId: string|number) => Promise<axios.AxiosResponse<any>>} get
 * @property {(accountId: string|number, gameProfileId: string|number) => Promise<axios.AxiosResponse<any>>} getId
 * @property {(gameProfileId: string|number, options?: { fresh?: boolean }) => Promise<axios.AxiosResponse<any>>} getStatus
 * @property {(accountId: string|number, gameProfileId: string|number, data: Object) => Promise<axios.AxiosResponse<any>>} updateSettings
 * @property {(accountId: string|number, gameProfileId: string|number) => Promise<axios.AxiosResponse<any>>} getDiaryMeta
 * @property {(accountId: string|number, gameProfileId: string|number, data: { period: string }) => Promise<axios.AxiosResponse<any>>} syncDiary
 * @property {(accountId: string|number, gameProfileId: string|number, params: { period: string, currency: string }) => Promise<axios.AxiosResponse<any>>} getDiarySummary
 * @property {(accountId: string|number, gameProfileId: string|number, params: { period: string, currency: string, page?: number, limit?: number, filter?: string, date?: string }) => Promise<axios.AxiosResponse<any>>} getDiaryEntries
 * @property {(accountId: string|number, gameProfileId: string|number, params: { currency: string }) => Promise<axios.AxiosResponse<any>>} getDiaryHistory
 * @property {(accountId: string|number, gameProfileId: string|number, bannerKey: string) => Promise<axios.AxiosResponse<any>>} getManualPullSuggestions
 * @property {(accountId: string|number, gameProfileId: string|number, data: { banner: string, anchor_id: number|null, name: string, item_id: string|number|null, item_type: string|null, pulled_at: string, pity: number, allow_duplicate: boolean }) => Promise<axios.AxiosResponse<any>>} createManualPull
 * @property {(accountId: string|number, gameProfileId: string|number, pullId: string|number, pity: number|null) => Promise<axios.AxiosResponse<any>>} declarePullPity
 * @property {(accountId: string|number, gameProfileId: string|number, pullId: string|number) => Promise<axios.AxiosResponse<any>>} deleteManualPull
 * @property {(accountId: string|number, gameProfileId: string|number) => Promise<axios.AxiosResponse<any>>} importSRankHistory
 * @property {(accountId: string|number, gameProfileId: string|number, params: { banner?: string, all?: boolean, player?: boolean }) => Promise<axios.AxiosResponse<Blob>>} getPullsCard
 * @property {(gameProfileId: string|number, bannerKey?: string) => string} getPullsExportUrl URL of the CSV file (download link)
 */

/**
 * Redeem codes of a profile with `has_codes`. The dates are ISO 8601.
 *
 * @typedef {{ code: string, rewards: string[], seen_at: string }} ActiveCode
 * @typedef {Object} ProfileCodes
 * @property {string|null} instructions Where the player redeems them, for a game whose codes the site does not redeem
 * @property {ActiveCode[]} to_redeem
 * @property {ActiveCode[]} older
 * @property {Array<{ code: string, rewards: string[], outcome: string, answer_code: number|null, date: string, can_undo: boolean }>} history
 */

/**
 * Codes are uppercased and trimmed by the backend.
 * The history (Elementa Games) lists every code redeemed by the role, also outside this site; `redeemed_at` is ISO 8601
 * with the UTC+8 offset of the gift site, or null when its time cannot be read.
 *
 * @typedef {Object} GamesCodesAPI
 * @property {(gameProfileId: string|number) => Promise<axios.AxiosResponse<ProfileCodes>>} list
 * @property {(gameProfileId: string|number, code: string) => Promise<axios.AxiosResponse<ProfileCodes>>} confirm The player redeemed the code by hand
 * @property {(gameProfileId: string|number, code: string) => Promise<axios.AxiosResponse<ProfileCodes>>} undoConfirmation
 * @property {(accountId: string|number, gameProfileId: string|number, code: string) => Promise<axios.AxiosResponse<{ status: "redeemed"|"already_redeemed", code: string, message: string }>>} redeem
 * @property {(accountId: string|number, gameProfileId: string|number, page?: number) => Promise<axios.AxiosResponse<{ items: Array<{ id: string|number, code: string, redeemed_at: string|null }>, total: number, page: number, limit: number }>>} history
 */

/**
 * Events and banners of the games of the user: only on the client of "/api".
 *
 * @typedef {{ get: () => Promise<axios.AxiosResponse<import("./timeline/timeline").GameTimeline[]>> }} GamesTimelineAPI
 */

/**
 * Settings of the user for every game: only on the client of "/api". `linked` tells the accounts linked in the profile.
 *
 * @typedef {{ notification_platforms: string[], check_in_notification: "always"|"problems", linked: { discord: boolean, telegram: boolean } }} GamesSettings
 * @typedef {Object} GamesSettingsAPI
 * @property {() => Promise<axios.AxiosResponse<GamesSettings>>} get
 * @property {(data: { notification_platforms: string[], check_in_notification: "always"|"problems" }) => Promise<axios.AxiosResponse<GamesSettings>>} update
 */

/**
 * @typedef {Object} GamesBundleAPI
 * @property {() => GamesAccountsAPI} accounts
 * @property {() => GamesGameProfilesAPI} gameProfiles
 * @property {() => GamesCodesAPI} codes
 * @property {() => GamesTimelineAPI} timeline
 * @property {() => GamesSettingsAPI} settings
 * @property {() => GamesBundleAPI} withErrorHandling
 * @property {(messageData: any) => GamesBundleAPI} withLoadingMessage
 */

/** @type {GamesBundleAPI} */
export default function (apiUrl, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api._accounts = {};
    api._accounts.get = async () => axiosInstance.get(`/accounts`);
    api._accounts.add = async (data) => axiosInstance.post(`/accounts`, data);
    api._accounts.sync = async (id) => axiosInstance.post(`/accounts/${id}/sync`);
    api._accounts.delete = async (id) => axiosInstance.delete(`/accounts/${id}`);
    api._accounts.loginStart = async (data) => axiosInstance.post(`/accounts/login/start`, data);
    api._accounts.reloginStart = async (accountId, data) => axiosInstance.post(`/accounts/${accountId}/relogin/start`, data);
    api._accounts.tokenRelogin = async (accountId, data) => axiosInstance.post(`/accounts/${accountId}/token`, data);
    api._accounts.loginCaptcha = async (data) => axiosInstance.post(`/accounts/login/captcha`, data);
    api._accounts.loginVerifyEmail = async (data) => axiosInstance.post(`/accounts/login/verify-email`, data);
    api._accounts.loginResendEmail = async (data) => axiosInstance.post(`/accounts/login/resend-email`, data);
    api._accounts.getGeetestFrameUrl = (loginSessionId) => `${apiUrl}/accounts/login/geetest-frame?login_session_id=${encodeURIComponent(loginSessionId)}`;
    api._accounts.getCaptchaFrameUrl = (loginSessionId) => `${apiUrl}/accounts/login/captcha-frame?login_session_id=${encodeURIComponent(loginSessionId)}`;

    api._gameProfiles = {};
    api._gameProfiles.getAll = async () => axiosInstance.get(`/gameProfiles`);
    api._gameProfiles.get = async (id) => axiosInstance.get(`/accounts/${id}/gameProfiles`);
    api._gameProfiles.getId = async (accountId, gameProfileId) => axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}`);
    api._gameProfiles.updateSettings = async (accountId, gameProfileId, data) => axiosInstance.patch(`/accounts/${accountId}/gameProfiles/${gameProfileId}/settings`, data);
    // Live status, not nested under the account (the profile id is enough). fresh skips the backend
    // caches and is rate limited (429), so the param is sent only when asked for
    api._gameProfiles.getStatus = async (gameProfileId, { fresh = false } = {}) =>
        axiosInstance.get(`/gameProfiles/${gameProfileId}/status`, fresh ? { params: { fresh: 1 } } : undefined);

    // Diary routes
    api._gameProfiles.getDiaryMeta = async (accountId, gameProfileId) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/diary/meta`);
    api._gameProfiles.syncDiary = async (accountId, gameProfileId, data) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/diary/sync`, data);
    api._gameProfiles.getDiarySummary = async (accountId, gameProfileId, params) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/diary/summary`, { params });
    api._gameProfiles.getDiaryEntries = async (accountId, gameProfileId, params) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/diary/entries`, { params });
    api._gameProfiles.getDiaryHistory = async (accountId, gameProfileId, params) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/diary/history`, { params });

    // Pulls routes
    api._gameProfiles.syncPulls = async (accountId, gameProfileId) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/sync`);
    api._gameProfiles.importPowershellPulls = async (accountId, gameProfileId, data) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/import-powershell`, data);
    // Import from a pasted history link (Kuro Games convene history URL)
    api._gameProfiles.importPullsFromUrl = async (accountId, gameProfileId, data) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/import-url`, data);
    api._gameProfiles.getPowershellScriptUrl = (gameId) => {
        const url = new URL(`${apiUrl}/pulls/script/powershell`, window.location.origin);
        if (gameId !== undefined && gameId !== null) {
            url.searchParams.set("gameId", String(gameId));
        }
        return url.toString();
    };
    // Multi-file importers receive an array, sent as files[]; single-file ones keep the "file" field.
    // Importers with selectable sources (e.g. backup profiles) also send the chosen ones as sources[]
    api._gameProfiles.importBackupPulls = async (accountId, gameProfileId, importerKey, fileOrFiles, sources = null) => {
        const formData = new FormData();
        formData.append("importer", importerKey);
        if (Array.isArray(fileOrFiles)) {
            fileOrFiles.forEach((file) => formData.append("files[]", file));
        } else {
            formData.append("file", fileOrFiles);
        }
        (sources || []).forEach((source) => formData.append("sources[]", source));
        return axiosInstance.post(
            `/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/import-backup`,
            formData,
            { headers: { "Content-Type": "multipart/form-data" } }
        );
    };
    // Lists the sources of a backup file (e.g. the profiles of a Star Rail Station backup) before the import
    api._gameProfiles.getBackupPullSources = async (accountId, gameProfileId, importerKey, file) => {
        const formData = new FormData();
        formData.append("importer", importerKey);
        formData.append("file", file);
        return axiosInstance.post(
            `/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/import-backup/sources`,
            formData,
            { headers: { "Content-Type": "multipart/form-data" } }
        );
    };
    // Official S-rank history (e.g. HoYoLAB Signal Search): queued in the background, returns the tracked operation
    api._gameProfiles.importSRankHistory = async (accountId, gameProfileId) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/import-s-rank-history`);
    api._gameProfiles.getPullsOperationStatus = async (accountId, gameProfileId, operationId) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/operations/${encodeURIComponent(operationId)}`);
    api._gameProfiles.getPullsOverview = async (accountId, gameProfileId) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/overview`);
    api._gameProfiles.getPulls = async (accountId, gameProfileId, params) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls`, { params });
    // Shareable card of the pulls (PNG). Errors come back as a Blob too: their problem details are parsed back, so
    // that withErrorHandling() shows them like any other error
    api._gameProfiles.getPullsCard = async (accountId, gameProfileId, params) =>
        axiosInstance
            .get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/card`, { params, responseType: "blob" })
            .catch(async (err) => {
                const data = err.response?.data;
                if (data instanceof Blob) {
                    try {
                        err.response.data = JSON.parse(await data.text());
                    } catch {
                        // Not JSON: left as it is
                    }
                }
                throw err;
            });

    // Not nested under the account, like getStatus. Without a banner: all of them
    api._gameProfiles.getPullsExportUrl = (gameProfileId, bannerKey) =>
        `${apiUrl}/gameProfiles/${gameProfileId}/pulls/export${bannerKey ? `?banner=${encodeURIComponent(bannerKey)}` : ""}`;

    // Manual pulls (missing history): add an earlier S, declare the real pity of an S, delete a manual S
    api._gameProfiles.getManualPullSuggestions = async (accountId, gameProfileId, bannerKey) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/manual/suggestions`, {
            params: { banner: bannerKey },
        });
    api._gameProfiles.createManualPull = async (accountId, gameProfileId, data) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/manual`, data);
    // pity = null removes the correction
    api._gameProfiles.declarePullPity = async (accountId, gameProfileId, pullId, pity) =>
        axiosInstance.patch(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/${pullId}/declared-pity`, { pity });
    api._gameProfiles.deleteManualPull = async (accountId, gameProfileId, pullId) =>
        axiosInstance.delete(`/accounts/${accountId}/gameProfiles/${gameProfileId}/pulls/${pullId}`);

    // Redeem codes of a game profile: the list and its marks (has_codes), not nested under the account, like getStatus
    api._codes = {};
    api._codes.list = async (gameProfileId) => axiosInstance.get(`/gameProfiles/${gameProfileId}/codes`);
    api._codes.confirm = async (gameProfileId, code) =>
        axiosInstance.put(`/gameProfiles/${gameProfileId}/codes/${encodeURIComponent(code)}/confirmation`);
    api._codes.undoConfirmation = async (gameProfileId, code) =>
        axiosInstance.delete(`/gameProfiles/${gameProfileId}/codes/${encodeURIComponent(code)}/confirmation`);
    // Redeemed by the site (supports_code_redeem: HoYoverse, Elementa Games). The history only of Elementa Games
    api._codes.redeem = async (accountId, gameProfileId, code) =>
        axiosInstance.post(`/accounts/${accountId}/gameProfiles/${gameProfileId}/codes/redeem`, { code });
    api._codes.history = async (accountId, gameProfileId, page = 1) =>
        axiosInstance.get(`/accounts/${accountId}/gameProfiles/${gameProfileId}/codes/history`, { params: { page } });

    api._timeline = {};
    api._timeline.get = async () => axiosInstance.get(`/timeline`);

    api._settings = {};
    api._settings.get = async () => axiosInstance.get(`/settings`);
    api._settings.update = async (data) => axiosInstance.put(`/settings`, data);

    return {
        ...api,
        accounts: () => api._accounts,
        gameProfiles: () => api._gameProfiles,
        codes: () => api._codes,
        timeline: () => api._timeline,
        settings: () => api._settings,
        withErrorHandling: () => createProxy(
            api,
            (promiseFn) => withErrorHandling(promiseFn, message)
        ),
        withLoadingMessage: (messageData) => createProxy(
            api,
            (promiseFn) => withLoadingMessage(promiseFn, message, messageData)
        ),
    };
};
