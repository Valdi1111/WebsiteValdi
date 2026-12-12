const { chromium } = require('playwright');

let browserPromise = null;

/**
 * Headless Chromium shared by every service, launched once on first use (each caller opens its own page or context).
 * A browser that crashed or was closed is launched again on the next call.
 */
async function getBrowser() {
    if (!browserPromise) {
        browserPromise = chromium.launch({
            headless: true,
            // Playwright's own signal handlers only close the browser and keep the process alive: after the first
            // launch, a stop or restart left the old node holding the port (issue #69). server.js handles the
            // signals instead: it closes the browser with closeBrowser() and exits.
            handleSIGINT: false,
            handleSIGTERM: false,
            handleSIGHUP: false,
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox'
            ]
        }).then((browser) => {
            browser.on('disconnected', () => {
                browserPromise = null;
            });
            return browser;
        }).catch((err) => {
            browserPromise = null;
            throw err;
        });
    }
    return browserPromise;
}

/**
 * Close the shared browser, if one was launched (used when the process stops). Errors are ignored: a browser that
 * crashed or is already closed has nothing left to close.
 */
async function closeBrowser() {
    const promise = browserPromise;
    browserPromise = null;
    if (!promise) {
        return;
    }
    try {
        await (await promise).close();
    } catch {
        // already gone
    }
}

module.exports = {
    getBrowser,
    closeBrowser
};
