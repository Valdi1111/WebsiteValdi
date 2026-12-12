require('dotenv').config(); // .env
require('dotenv').config({ path: '.env.local', override: true }); // override locale

const express = require('express');
const PQueue = require('p-queue').default;

const { closeBrowser } = require('./services/browser');
const animeworldRoutes = require('./routes/animeworld');
const renderRoutes = require('./routes/render');

const app = express();

const PORT = process.env.PORT || 3000;
// Loopback only by default: the routes drive a browser (and /render renders any HTML), never expose them
const HOST = process.env.LISTEN_HOST || '127.0.0.1';
const CONCURRENCY = parseInt(process.env.CONCURRENCY || "1", 10);
const RENDER_CONCURRENCY = parseInt(process.env.RENDER_CONCURRENCY || "2", 10);

// queue condivisa
const queue = new PQueue({
    concurrency: CONCURRENCY
});

// middleware per condividere queue nelle route
app.locals.queue = queue;
// Image renders get a queue of their own, so they never wait behind a scraping job
app.locals.renderQueue = new PQueue({
    concurrency: RENDER_CONCURRENCY
});

// mount route
app.use('/animeworld', animeworldRoutes);
app.use('/render', renderRoutes);

// Unix time (seconds) when this process started: the deploy compares it with the time of its restart, so a stale
// process still holding the port (which answers /health just as well) is told apart from the new one
const STARTED_AT = Math.floor(Date.now() / 1000);

app.get('/health', (req, res) => {
    res.json({ ok: true, pid: process.pid, startedAt: STARTED_AT });
});

// start server
// Express 5 calls this callback on a failed bind too (e.g. EADDRINUSE, port held by a stale process): exit with an
// error instead of reporting a start, so Supervisor counts it as a failed start and the log says why
const server = app.listen(PORT, HOST, (err) => {
    if (err) {
        console.error(`❌ node-services could not listen on http://${HOST}:${PORT}: ${err.message}`);
        process.exit(1);
    }
    console.log(`🚀 Playwright service running on http://${HOST}:${PORT}`);
});

// stop: Supervisor sends SIGTERM on a stop or restart. Playwright's signal handlers are off (services/browser.js), so
// close the browser and exit here, which frees the port for the next process. Requests still running are cut short.
let stopping = false;
function stop(signal) {
    if (stopping) {
        return;
    }
    stopping = true;
    console.log(`🛑 ${signal} received, stopping`);
    server.close();
    // Exit even if closing the browser hangs
    setTimeout(() => process.exit(0), 5000).unref();
    closeBrowser().finally(() => process.exit(0));
}
['SIGTERM', 'SIGINT', 'SIGHUP'].forEach((signal) => process.on(signal, () => stop(signal)));