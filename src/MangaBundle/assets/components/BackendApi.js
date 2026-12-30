import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import { createLibrariesApi } from "@CoreBundle/components/libraries/librariesApi";
import axios from "axios";

/**
 * The libraries themselves.
 *
 * @typedef {import("@CoreBundle/components/libraries/librariesApi").LibrariesAPI & MangaLibrariesAPI} LibrariesAPI the
 *          libraries have series_count; add also starts the scan of the new library
 *
 * @typedef {Object} MangaLibrariesAPI
 * @property {(seriesId: string|number) => Promise<axios.AxiosResponse<any>>} ofSeries {library_id}
 * @property {(partId: string|number) => Promise<axios.AxiosResponse<any>>} ofPart {library_id}
 */

/**
 * The series, the parts, the files and the scan are the ones of a library. The releases are the same for every library.
 * The shape of every answer is in the README of the bundle (§4).
 *
 * @typedef {Object} MangaBundleAPI
 * @property {LibrariesAPI} libraries
 * @property {() => Promise<axios.AxiosResponse<any>>} getDashboard {continue, libraries: {id, name, items}[]}, over every
 *           library
 * @property {(params: {limit?: number, offset?: number, q?: string, filter?: string, group?: string, sort?: string, order?: string}) => Promise<axios.AxiosResponse<any>>} getSeriesList
 *           {series: Series[], series_count, total_count, missing_count, translation_groups}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getSeries SeriesDetail
 * @property {(id: string|number, data: {title: string, reading_mode: string, reading_direction: string, plain_number: ?string, original_url: ?string, translation_group: ?string}) => Promise<axios.AxiosResponse<any>>} editSeries
 *           SeriesDetail (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} getTranslationGroups {translation_groups: string[]}, of every library (manga admins)
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getPart PartDetail, for the reader
 * @property {(id: string|number, page: number, version: string, small: boolean) => string} pageUrl URL of the image of
 *           a page, from 1; version is the one of PartDetail, small asks for the page of a phone
 * @property {(id: string|number, data: {kind: string, number: ?number, fixed_position: ?number}) => Promise<axios.AxiosResponse<any>>} editPart
 *           SeriesDetail (manga admins)
 * @property {(id: string|number, progress: {page: number, offset: number, finished: boolean}) => Promise<axios.AxiosResponse<any>>} saveProgress
 *           it arrives also when the page is being closed
 * @property {(ids: number[]) => Promise<axios.AxiosResponse<any>>} markRead
 * @property {(ids: number[]) => Promise<axios.AxiosResponse<any>>} markUnread
 * @property {() => Promise<axios.AxiosResponse<any>>} getScan {scan: ?Scan} (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} startScan {scan: Scan} (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} getSettings {content, reading_mode, reading_direction, plain_number} of the library
 * @property {(data: Object) => Promise<axios.AxiosResponse<any>>} editSettings the same (this one and the rest up to getUpcomingVolumes: manga admins,
 *           but markSeriesRead and markSeriesUnread)
 * @property {(ids: number[], data: {reading_mode: ?string, reading_direction: ?string}) => Promise<axios.AxiosResponse<any>>} editSeveralSeries
 * @property {(ids: number[], data: {kind?: string, counted?: boolean}) => Promise<axios.AxiosResponse<any>>} editSeveralParts
 * @property {(ids: number[]) => Promise<axios.AxiosResponse<any>>} markSeriesRead
 * @property {(ids: number[]) => Promise<axios.AxiosResponse<any>>} markSeriesUnread
 * @property {(items: {series?: number[], parts?: number[]}) => Promise<axios.AxiosResponse<any>>} getRemoval {series, parts, missing, size, users}
 * @property {(items: {series?: number[], parts?: number[]}, files: boolean) => Promise<axios.AxiosResponse<any>>} remove files: also from the disk
 * @property {(items: {series?: number[], parts?: number[]}) => Promise<axios.AxiosResponse<any>>} ignore
 * @property {(seriesId?: ?number) => Promise<axios.AxiosResponse<any>>} getIgnored {items: {path, name, rule: ?string, file}[]}, of the library or of
 *           a series
 * @property {(paths: string[]) => Promise<axios.AxiosResponse<any>>} restore
 * @property {(id: number, target: number) => Promise<axios.AxiosResponse<any>>} relinkPart SeriesDetail
 * @property {(id: number) => Promise<axios.AxiosResponse<any>>} getRelinkCandidates
 * @property {(id: number, target: number) => Promise<axios.AxiosResponse<any>>} relinkSeries {library_id, id}
 * @property {() => Promise<axios.AxiosResponse<any>>} getConversion {conversion: ?Conversion}
 * @property {(ids: number[]) => Promise<axios.AxiosResponse<any>>} convert {conversion}
 * @property {(q: string) => Promise<axios.AxiosResponse<any>>} searchMetadata {results}
 * @property {(id: number, mangabakaId: ?number) => Promise<axios.AxiosResponse<any>>} matchSeries SeriesDetail
 * @property {(id: number, data: Object) => Promise<axios.AxiosResponse<any>>} editSeriesMetadata SeriesDetail
 * @property {(id: number) => Promise<axios.AxiosResponse<any>>} getPartMetadata
 * @property {(id: number, data: Object) => Promise<axios.AxiosResponse<any>>} editPartMetadata
 * @property {() => Promise<axios.AxiosResponse<any>>} getMetadataRefresh {refresh: ?MetadataRefresh}
 * @property {(data: {series?: number[], parts?: number[], replace_locked: boolean}) => Promise<axios.AxiosResponse<any>>} refreshMetadata {refresh}
 * @property {(kind: 'series'|'parts', id: number) => Promise<axios.AxiosResponse<any>>} getCovers {covers: {id, url, label}[]}
 * @property {(kind: 'series'|'parts', id: number, cover: string|number) => Promise<axios.AxiosResponse<any>>} chooseCover SeriesDetail
 * @property {(kind: 'series'|'parts', id: number, file: File) => Promise<axios.AxiosResponse<any>>} uploadCover SeriesDetail
 * @property {(kind: 'series'|'parts', id: number) => Promise<axios.AxiosResponse<any>>} resetCover SeriesDetail
 * @property {() => Promise<axios.AxiosResponse<any>>} getUpcomingVolumes
 *           {upcoming_volumes: {title, date, series: {id, title, library_id}}[]}
 * @property {() => Promise<axios.AxiosResponse<any>>} getReleaseCheck {check: ?ReleaseCheck} (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} getCoverProgress {covers: ?Covers}, of every library (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} startReleaseCheck {check: ReleaseCheck} (manga admins)
 * @property {() => string} fmUrl
 */

/**
 * @param {string} apiUrl
 * @param {?number} libraryId null outside the pages of a library
 * @param {{message: Object}} app
 * @returns {MangaBundleAPI}
 */
export default function (apiUrl, libraryId, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.libraries = {
        ...createLibrariesApi(axiosInstance),
        ofSeries: (id) => axiosInstance.get(`/series/${id}/library`),
        ofPart: (id) => axiosInstance.get(`/parts/${id}/library`),
    };

    api.getDashboard = () => axiosInstance.get('/dashboard');

    api.getSeriesList = (params) => axiosInstance.get(`/libraries/${libraryId}/series`, { params });
    api.getTranslationGroups = () => axiosInstance.get('/translation-groups');
    api.getSeries = (id) => axiosInstance.get(`/libraries/${libraryId}/series/${id}`);
    api.editSeries = (id, data) => axiosInstance.put(`/libraries/${libraryId}/series/${id}`, data);

    api.getPart = (id) => axiosInstance.get(`/libraries/${libraryId}/parts/${id}`);
    api.pageUrl = (id, page, version, small) => axiosInstance.getUri({
        url: `/libraries/${libraryId}/parts/${id}/pages/${page}`,
        params: { v: version, small: small ? 1 : undefined },
    });
    api.editPart = (id, data) => axiosInstance.put(`/libraries/${libraryId}/parts/${id}`, data);
    api.saveProgress = (id, progress) => axiosInstance.put(`/libraries/${libraryId}/parts/${id}/progress`, progress, {
        adapter: 'fetch',
        fetchOptions: { keepalive: true },
    });
    api.markRead = (ids) => axiosInstance.put(`/libraries/${libraryId}/parts/mark-read`, { parts: ids });
    api.markUnread = (ids) => axiosInstance.put(`/libraries/${libraryId}/parts/mark-unread`, { parts: ids });

    api.getScan = () => axiosInstance.get(`/libraries/${libraryId}/scan`);
    api.startScan = () => axiosInstance.post(`/libraries/${libraryId}/scan`);

    api.getSettings = () => axiosInstance.get(`/libraries/${libraryId}/settings`);
    api.editSettings = (data) => axiosInstance.put(`/libraries/${libraryId}/settings`, data);
    api.editSeveralSeries = (ids, data) => axiosInstance.put(`/libraries/${libraryId}/series`, { series: ids, ...data });
    api.editSeveralParts = (ids, data) => axiosInstance.put(`/libraries/${libraryId}/parts`, { parts: ids, ...data });
    api.markSeriesRead = (ids) => axiosInstance.put(`/libraries/${libraryId}/series/mark-read`, { series: ids });
    api.markSeriesUnread = (ids) => axiosInstance.put(`/libraries/${libraryId}/series/mark-unread`, { series: ids });

    api.getRemoval = (items) => axiosInstance.post(`/libraries/${libraryId}/removal`, items);
    api.remove = (items, files) => axiosInstance.post(`/libraries/${libraryId}/remove`, { ...items, files });
    api.ignore = (items) => axiosInstance.post(`/libraries/${libraryId}/ignore`, items);
    api.getIgnored = (seriesId = null) => axiosInstance.get(seriesId === null ? `/libraries/${libraryId}/ignored` : `/libraries/${libraryId}/series/${seriesId}/ignored`);
    api.restore = (paths) => axiosInstance.post(`/libraries/${libraryId}/restore`, { paths });
    api.relinkPart = (id, target) => axiosInstance.post(`/libraries/${libraryId}/parts/${id}/relink`, { target });
    api.getRelinkCandidates = (id) => axiosInstance.get(`/libraries/${libraryId}/series/${id}/relink`);
    api.relinkSeries = (id, target) => axiosInstance.post(`/libraries/${libraryId}/series/${id}/relink`, { target });
    api.getConversion = () => axiosInstance.get(`/libraries/${libraryId}/convert`);
    api.convert = (ids) => axiosInstance.post(`/libraries/${libraryId}/convert`, { parts: ids });

    api.searchMetadata = (q) => axiosInstance.get(`/metadata/search`, { params: { q } });
    api.matchSeries = (id, mangabakaId) => axiosInstance.put(`/libraries/${libraryId}/series/${id}/match`, { mangabaka_id: mangabakaId });
    api.editSeriesMetadata = (id, data) => axiosInstance.put(`/libraries/${libraryId}/series/${id}/metadata`, data);
    api.getPartMetadata = (id) => axiosInstance.get(`/libraries/${libraryId}/parts/${id}/metadata`);
    api.editPartMetadata = (id, data) => axiosInstance.put(`/libraries/${libraryId}/parts/${id}/metadata`, data);
    api.getMetadataRefresh = () => axiosInstance.get(`/libraries/${libraryId}/metadata/refresh`);
    api.refreshMetadata = (data) => axiosInstance.post(`/libraries/${libraryId}/metadata/refresh`, data);
    api.getCovers = (kind, id) => axiosInstance.get(`/libraries/${libraryId}/${kind}/${id}/covers`);
    api.chooseCover = (kind, id, cover) => axiosInstance.put(`/libraries/${libraryId}/${kind}/${id}/cover`, { cover });
    api.uploadCover = (kind, id, file) => axiosInstance.postForm(`/libraries/${libraryId}/${kind}/${id}/cover`, { file });
    api.resetCover = (kind, id) => axiosInstance.delete(`/libraries/${libraryId}/${kind}/${id}/cover`);

    api.getUpcomingVolumes = () => axiosInstance.get(`/releases`);
    api.getReleaseCheck = () => axiosInstance.get(`/releases/check`);
    api.getCoverProgress = () => axiosInstance.get(`/covers`);
    api.startReleaseCheck = () => axiosInstance.post(`/releases/check`);

    api.fmUrl = () => axiosInstance.getUri({ url: `/libraries/${libraryId}/files` });

    return {
        ...api,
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
