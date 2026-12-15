/**
 * browser-http.test.js – de browser-fetcher die de Shopify-indexer gebruikt.
 *
 * Draaien: npm run volledig:test
 *
 * De eerste tests gebruiken een nagebootste browser, zodat de foutvorm (die de
 * herhaallogica van indexShopify leest) zonder Chromium te toetsen is. De
 * laatste draait een echte headless Chromium tegen een lokale server en wordt
 * overgeslagen als Playwright of de browser ontbreekt.
 */

const { test, after } = require('node:test');
const assert = require('node:assert');
const http   = require('node:http');

const { createBrowserFetcher } = require('./browser-http');

/** Een browser die op elke goto het gegeven antwoord teruggeeft. */
function fakeLaunch(respond, log = {}) {
  return async () => {
    log.launches = (log.launches ?? 0) + 1;
    return {
      newContext: async () => ({
        newPage: async () => ({
          goto: async url => {
            const { status, body = '', headers = {} } = respond(url);
            return { status: () => status, headers: () => headers, text: async () => body };
          },
        }),
      }),
      close: async () => { log.closed = (log.closed ?? 0) + 1; },
    };
  };
}

test('geeft de JSON van de pagina terug, met één browser voor alle pagina\'s', async () => {
  const log = {};
  const fetcher = createBrowserFetcher({
    launch: fakeLaunch(url => ({ status: 200, body: JSON.stringify({ products: [{ url }] }) }), log),
  });

  assert.deepStrictEqual(await fetcher.getJson('https://x/products.json?page=1'), { products: [{ url: 'https://x/products.json?page=1' }] });
  await fetcher.getJson('https://x/products.json?page=2');
  await fetcher.close();

  assert.strictEqual(log.launches, 1);
  assert.strictEqual(log.closed, 1);
});

test('een 429 wordt een fout met status en Retry-After, zoals in http.js', async () => {
  const fetcher = createBrowserFetcher({
    launch: fakeLaunch(() => ({ status: 429, headers: { 'retry-after': '60' } })),
  });

  await assert.rejects(fetcher.getJson('https://x/products.json'), e => {
    assert.strictEqual(e.status, 429);
    assert.strictEqual(e.retryAfterMs, 60_000);
    assert.match(e.message, /HTTP 429/);
    return true;
  });
});

test('een botcheck-pagina in plaats van JSON is een fout, geen lege winkel', async () => {
  const fetcher = createBrowserFetcher({
    launch: fakeLaunch(() => ({ status: 200, body: '<html>Verifying your connection…</html>' })),
  });

  await assert.rejects(fetcher.getJson('https://x/products.json'), /Geen JSON/);
});

test('close zonder ophalen start geen browser', async () => {
  const log = {};
  const fetcher = createBrowserFetcher({ launch: fakeLaunch(() => ({ status: 200, body: '{}' }), log) });

  await fetcher.close();

  assert.strictEqual(log.launches, undefined);
});

const server = http.createServer((req, res) => {
  res.setHeader('content-type', 'application/json');
  res.end(JSON.stringify({ products: [{ title: 'Spectrum 3333' }] }));
});
after(() => server.close());

test('haalt echte JSON op via headless Chromium', async t => {
  let chromium;
  try {
    ({ chromium } = require('playwright'));
    const browser = await chromium.launch();
    await browser.close();
  } catch (e) {
    t.skip(`Playwright of Chromium ontbreekt: ${e.message.split('\n')[0]}`);
    return;
  }

  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const fetcher = createBrowserFetcher();
  try {
    const json = await fetcher.getJson(`http://127.0.0.1:${server.address().port}/products.json?limit=250&page=1`);
    assert.deepStrictEqual(json, { products: [{ title: 'Spectrum 3333' }] });
  } finally {
    await fetcher.close();
  }
});
