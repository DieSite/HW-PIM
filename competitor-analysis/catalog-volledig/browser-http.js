/**
 * browser-http.js – JSON ophalen via een headless Chromium.
 *
 * Waarom: sinds december 2026 weigeren de Shopify-winkels /products.json aan
 * onze gewone HTTP-client met een 429, ook bij één verzoek en vanaf elk IP,
 * terwijl een browser dezelfde URL gewoon krijgt. Via Playwright halen we de
 * catalogus dus op zoals een browser dat doet.
 *
 * Fouten hebben dezelfde vorm als in http.js (`status`, `retryAfterMs`), zodat
 * de herhaallogica van de indexers ongewijzigd blijft werken.
 *
 * Gebruik:
 *   const fetcher = createBrowserFetcher();
 *   try { await fetcher.getJson(url); } finally { await fetcher.close(); }
 */

const { retryAfterMs } = require('./http');

/**
 * @param {object} [opts]
 * @param {number} [opts.timeout] - ms per pagina
 * @param {Function} [opts.launch] - start de browser (voor tests)
 * @returns {{ getJson: (url: string) => Promise<any>, close: () => Promise<void> }}
 */
function createBrowserFetcher({ timeout = 60_000, launch = defaultLaunch } = {}) {
  let browser = null;
  let page = null;

  async function ensurePage() {
    if (!page) {
      browser = await launch();
      page = await (await browser.newContext()).newPage();
    }
    return page;
  }

  async function getJson(url) {
    const res = await (await ensurePage()).goto(url, { timeout, waitUntil: 'domcontentloaded' });

    if (!res) throw new Error(`Geen antwoord voor ${url}`);

    const status = res.status();
    if (status >= 400) {
      const err = new Error(`HTTP ${status} for ${url}`);
      err.status = status;
      err.retryAfterMs = retryAfterMs(res.headers()['retry-after']);
      throw err;
    }

    const text = await res.text();
    try {
      return JSON.parse(text);
    } catch {
      throw new Error(`Geen JSON van ${url}: ${text.slice(0, 80)}`);
    }
  }

  async function close() {
    if (browser) await browser.close();
    browser = null;
    page = null;
  }

  return { getJson, close };
}

function defaultLaunch() {
  return require('playwright').chromium.launch();
}

module.exports = { createBrowserFetcher };
