/** Addresses of the pages */
export const paths = {
    library: '/',
    series: id => `/series/${id}`,
    /** The reader, on a volume or a chapter */
    part: id => `/parts/${id}`,
    list: '/list',
    files: '/files',
};
