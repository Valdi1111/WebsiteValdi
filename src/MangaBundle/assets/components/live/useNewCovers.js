import { OPENED, useLive } from "@CoreBundle/components/live/LiveProvider";

/**
 * Loads a page again when covers it is waiting for were made: until then they have no address (CoverUrlGenerator).
 *
 * @param {number[]} waiting the ids of the series of the page with a cover that is not there
 * @param {() => void} reload
 */
export default function useNewCovers(waiting, reload) {
    useLive(({ type, series }) => {
        if (type === OPENED ? waiting.length > 0 : type === 'covers' && series.some(id => waiting.includes(id))) {
            reload();
        }
    });
}
