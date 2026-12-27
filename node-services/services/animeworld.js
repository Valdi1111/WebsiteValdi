const { errors } = require('playwright');
const { getBrowser } = require('./browser');

// Below the 60 seconds after which the site stops waiting for the answer of this service
const VIDEO_TIMEOUT = 30000;

/**
 * The address of the .mp4 in an AnimeWorld player page; null when the page is there but has no video yet (an episode
 * announced before its file is online). Throws when the page cannot be read: a network error, an HTTP error, or a page
 * without the player.
 */
async function extractMp4(url) {
    const browser = await getBrowser();
    const page = await browser.newPage();

    try {
        // Of the last page shown: the site may answer with a browser check before the player
        let status = null;
        page.on('response', (response) => {
            if (response.request().isNavigationRequest() && response.frame() === page.mainFrame()) {
                status = response.status();
            }
        });

        await page.goto(url, {
            waitUntil: 'domcontentloaded',
            timeout: 60000
        });

        // attesa render JS + player
        try {
            await page.waitForFunction(() => {
                // controllo esistenza elemento
                const v = document.querySelector('#player video source')?.src
                return v && v.endsWith('.mp4');
            }, null, { timeout: VIDEO_TIMEOUT });
        } catch (err) {
            if (err instanceof errors.TimeoutError && status === 200 && await page.$('#player')) {
                return null;
            }
            throw err;
        }

        // estrazione video
        return await page.evaluate(() => {
            const source = document.querySelector('#player video source');
            return source?.src || null;
        });
    } finally {
        await page.close();
    }
}

module.exports = {
    extractMp4
};
