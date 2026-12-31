// The server makes two thumbnails at a time and refuses the other requests: a third one of this page would only wait
const AT_ONCE = 2;

/**
 * How a request for a picture ended: `loaded`, or in how many ms to ask again (0: there is no picture)
 *
 * @typedef {{loaded: boolean, retryAfter: number}} Answer
 */

const loaded = new Set();
const waiting = new Set();
let running = 0;

async function run(job) {
    const answer = await job.load(job.url);
    if (answer.loaded) {
        loaded.add(job.url);
        job.onLoad();
    } else if (answer.retryAfter > 0) {
        // It keeps its turn meanwhile, so that a busy server does not get all the pictures of the page at once
        await new Promise(resolve => {
            setTimeout(resolve, answer.retryAfter);
        });
        // Then behind the others: the server gives the thumbnails it has already also while it is busy
        if (job.wanted) {
            waiting.add(job);
        }
    }
}

function next() {
    while (running < AT_ONCE && waiting.size > 0) {
        const [job] = waiting;
        waiting.delete(job);
        running++;
        run(job).catch(() => {}).finally(() => {
            running--;
            next();
        });
    }
}

export const isLoaded = url => loaded.has(url);

/**
 * Loads a picture in the cache of the browser, in its turn. One already asked to the server goes on to its end, which
 * would not stop there either.
 *
 * @param {string} url
 * @param {(url: string) => Promise<Answer>} load
 * @param {() => void} onLoad not called when there is no picture
 * @returns {() => void} gives up its turn, for a picture that is no longer in view
 */
export function loadThumbnail(url, load, onLoad) {
    const job = { url, load, onLoad, wanted: true };
    waiting.add(job);
    next();
    return () => {
        job.wanted = false;
        waiting.delete(job);
    };
}

/**
 * A thumbnail made by the server. fetch() and not an <img>, which cannot tell a server that is busy (503, with the time to
 * wait) from a file without a thumbnail (404). The <img> that shows it finds it in the cache of the browser.
 *
 * @param {string} url
 * @returns {Promise<Answer>}
 */
export async function fetchThumbnail(url) {
    const response = await fetch(url);
    // The browser keeps an answer only once it is read to its end
    await response.blob();
    return { loaded: response.ok, retryAfter: Number(response.headers.get("Retry-After")) * 1000 };
}

/**
 * A picture that the browser draws itself, as it is on the disk
 *
 * @param {string} url
 * @returns {Promise<Answer>}
 */
export function loadImage(url) {
    return new Promise(resolve => {
        const image = new Image();
        image.onload = () => resolve({ loaded: true, retryAfter: 0 });
        image.onerror = () => resolve({ loaded: false, retryAfter: 0 });
        image.src = url;
    });
}
