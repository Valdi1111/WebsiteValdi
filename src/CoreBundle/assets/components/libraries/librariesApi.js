/**
 * The calls on the libraries themselves, the same on every site that has them.
 *
 * @typedef {Object} LibrariesAPI
 * @property {() => Promise<import("axios").AxiosResponse<any>>} getAll [{id, name, base_path?, …}], by name, with the counts of
 *           the site; base_path only for the admins of the libraries
 * @property {() => Promise<import("axios").AxiosResponse<any>>} manage {libraries, unavailable, roots, ignored_roots, folders}
 *           (admins, like the four below)
 * @property {(folder: string) => Promise<import("axios").AxiosResponse<any>>} folders {folders: [{path, contains_library}]}: the
 *           folders of the server right inside one, for a new library
 * @property {(name: string, folder: string) => Promise<import("axios").AxiosResponse<any>>} add {id}
 * @property {(id: string|number, name: string) => Promise<import("axios").AxiosResponse<any>>} rename
 * @property {(id: string|number) => Promise<import("axios").AxiosResponse<any>>} delete
 */

/**
 * @param {import("axios").AxiosInstance} axiosInstance the one of the API client of the site
 * @returns {LibrariesAPI}
 */
export function createLibrariesApi(axiosInstance) {
    return {
        getAll: async () => axiosInstance.get('/libraries'),
        manage: async () => axiosInstance.get('/libraries/manage'),
        folders: async (folder) => axiosInstance.get('/libraries/folders', { params: { folder } }),
        add: async (name, folder) => axiosInstance.post('/libraries', { name, folder }),
        rename: async (id, name) => axiosInstance.put(`/libraries/${id}`, { name }),
        delete: async (id) => axiosInstance.delete(`/libraries/${id}`),
    };
}
