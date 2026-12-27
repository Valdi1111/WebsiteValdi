import { createProxy, withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import axios from "axios";

/**
 * The shape of every answer is in the README of the bundle (§4).
 *
 * @typedef {Object} MangaBundleAPI
 * @property {(params: {limit?: number, offset?: number, q?: string, sort?: string, order?: string}) => Promise<axios.AxiosResponse<any>>} getSeriesList
 *           {configured, series: Series[], series_count, total_count}
 * @property {(id: string|number) => Promise<axios.AxiosResponse<any>>} getSeries SeriesDetail
 * @property {(id: string|number, data: {title: string, reading_mode: string}) => Promise<axios.AxiosResponse<any>>} editSeries
 *           SeriesDetail (manga admins)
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
 * @property {() => Promise<axios.AxiosResponse<any>>} getUpcomingVolumes {upcoming_volumes: {title, date, series: {id, title}}[]}
 * @property {() => Promise<axios.AxiosResponse<any>>} getReleaseCheck {check: ?ReleaseCheck} (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} startReleaseCheck {check: ReleaseCheck} (manga admins)
 * @property {(tracker: string, params: Object) => Promise<axios.AxiosResponse<any>>} getListTable {rows, count, total_count}
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getListEntry ListEntryDetail
 * @property {(tracker: string, id: string|number) => Promise<axios.AxiosResponse<any>>} getLinkTargets
 *           {targets: {id, title, place: ?string}[]}: what the entry can be linked to (manga admins)
 * @property {(tracker: string, id: string|number, target: ?number) => Promise<axios.AxiosResponse<any>>} setListLink
 *           ListEntryDetail; null: the user owns none (manga admins)
 * @property {() => Promise<axios.AxiosResponse<any>>} findOwned {linked, added}: searches every entry by title (manga admins)
 * @property {(tracker: string) => Promise<axios.AxiosResponse<any>>} refreshList (manga admins)
 * @property {() => string} fmUrl
 */

/** @type {MangaBundleAPI} */
export default function (apiUrl, { message }) {

    const axiosInstance = axios.create({
        baseURL: apiUrl
    });

    const api = {};

    api.getSeriesList = (params) => axiosInstance.get(`/series`, { params });
    api.getSeries = (id) => axiosInstance.get(`/series/${id}`);
    api.editSeries = (id, data) => axiosInstance.put(`/series/${id}`, data);

    api.getPart = (id) => axiosInstance.get(`/parts/${id}`);
    api.pageUrl = (id, page, version, small) => axiosInstance.getUri({
        url: `/parts/${id}/pages/${page}`,
        params: { v: version, small: small ? 1 : undefined },
    });
    api.editPart = (id, data) => axiosInstance.put(`/parts/${id}`, data);
    api.saveProgress = (id, progress) => axiosInstance.put(`/parts/${id}/progress`, progress, {
        adapter: 'fetch',
        fetchOptions: { keepalive: true },
    });
    api.markRead = (ids) => axiosInstance.put(`/parts/mark-read`, { parts: ids });
    api.markUnread = (ids) => axiosInstance.put(`/parts/mark-unread`, { parts: ids });

    api.getScan = () => axiosInstance.get(`/scan`);
    api.startScan = () => axiosInstance.post(`/scan`);

    api.getUpcomingVolumes = () => axiosInstance.get(`/releases`);
    api.getReleaseCheck = () => axiosInstance.get(`/releases/check`);
    api.startReleaseCheck = () => axiosInstance.post(`/releases/check`);

    api.getListTable = (tracker, params) => axiosInstance.get(`/list/${tracker}/table`, { params });
    api.getListEntry = (tracker, id) => axiosInstance.get(`/list/${tracker}/${id}`);
    api.getLinkTargets = (tracker, id) => axiosInstance.get(`/list/${tracker}/${id}/targets`);
    api.setListLink = (tracker, id, target) => axiosInstance.put(`/list/${tracker}/${id}/link`, { target });
    api.findOwned = () => axiosInstance.post(`/list/link`);
    api.refreshList = (tracker) => axiosInstance.post(`/list/${tracker}/refresh`);

    api.fmUrl = () => axiosInstance.getUri({ url: `/files` });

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
