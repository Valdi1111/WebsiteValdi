// The server makes two thumbnails at a time and keeps the other requests waiting: with one for each picture of a folder,
// they would take all its processes, and the rest of the site would wait too
const AT_ONCE = 3;

const loaded = new Set();
const waiting = new Set();
let running = 0;

function next() {
    while (running < AT_ONCE && waiting.size > 0) {
        const [job] = waiting;
        waiting.delete(job);
        running++;
        const image = new Image();
        const end = () => {
            running--;
            next();
        };
        image.onload = () => {
            loaded.add(job.url);
            job.onLoad();
            end();
        };
        image.onerror = end;
        image.src = job.url;
    }
}

export const isLoaded = url => loaded.has(url);

/**
 * Loads a picture in the cache of the browser, in its turn. One already asked to the server goes on to its end, which
 * would not stop there either.
 *
 * @param {string} url
 * @param {() => void} onLoad not called when there is no picture
 * @returns {() => void} gives up its turn, for a picture that is no longer in view
 */
export function loadThumbnail(url, onLoad) {
    const job = { url, onLoad };
    waiting.add(job);
    next();
    return () => waiting.delete(job);
}
