/**
 * fetch-prices.test.js – prijslabels en de detafelaar.nl-config.
 *
 * Draaien: npm run volledig:test
 */

const { test } = require('node:test');
const assert = require('node:assert');

const { withVanaf, isSilentShop } = require('./fetch-prices');
const { CUSTOM_SHOPS } = require('./shops');
const { filterByKeywords } = require('./indexers/sitemap');

const detafelaar = CUSTOM_SHOPS.find(s => s.key === 'detafelaar.nl');

test('een vanaf-shop krijgt precies één keer "Vanaf"', () => {
  assert.strictEqual(withVanaf('€ 220,00', { vanaf: true }), 'Vanaf € 220,00');
  assert.strictEqual(withVanaf('Vanaf € 220,00', { vanaf: true }), 'Vanaf € 220,00');
  assert.strictEqual(withVanaf('€ 220,00', {}), '€ 220,00');
  assert.strictEqual(withVanaf(null, { vanaf: true }), null);
});

test('detafelaar: getPrijs en de pipeline samen geven één "Vanaf"', () => {
  const html = '<span class="price">€ 220,00</span>';

  assert.strictEqual(withVanaf(detafelaar.getPrijs(html, 200, 290), detafelaar), 'Vanaf € 220,00');
});

test('detafelaar: productlinks uit de Eurogros-categorie, geen categorie- of merkpagina\'s', () => {
  const page = [
    '<a href="https://www.detafelaar.nl/colorado-vloerkleed-7777-colorado-vloerkleed-7777-1019531" class="product-item-link">',
    '<a href="https://www.detafelaar.nl/vloerkleden/eurogros?p=2">',
    '<a href="https://www.detafelaar.nl/merken/brinker-vloerkleden">',
    '<a href="https://www.detafelaar.nl/">',
  ].join('\n');

  const links = [...page.matchAll(new RegExp(detafelaar.linkRe.source, 'g'))].map(m => m[0]);

  assert.deepStrictEqual(links, ['https://www.detafelaar.nl/colorado-vloerkleed-7777-colorado-vloerkleed-7777-1019531']);
});

test('detafelaar: slugs zonder merk vallen niet weg', () => {
  const url = 'https://www.detafelaar.nl/colorado-vloerkleed-7777-colorado-vloerkleed-7777-1019531';

  assert.deepStrictEqual(filterByKeywords([url], detafelaar.brandKeys ?? []), [url]);
  assert.strictEqual(detafelaar.detectBrand(url), 'Eurogros');
});

test('kleed.nl is een Shopify-winkel en onlineslaapcomfort.nl doet niet meer mee (december 2026)', () => {
  const { SHOPIFY_SHOPS, WOOCOMMERCE_SHOPS, RETIRED_SHOPS, ALL_SHOP_KEYS } = require('./shops');
  const active = [...SHOPIFY_SHOPS, ...WOOCOMMERCE_SHOPS, ...CUSTOM_SHOPS];

  assert.ok(SHOPIFY_SHOPS.some(s => s.key === 'kleed.nl'));
  assert.ok(!CUSTOM_SHOPS.some(s => s.key === 'kleed.nl'));

  assert.ok(RETIRED_SHOPS.some(s => s.key === 'onlineslaapcomfort.nl'));
  assert.ok(!active.some(s => s.key === 'onlineslaapcomfort.nl'));
  assert.ok(!ALL_SHOP_KEYS.includes('onlineslaapcomfort.nl'));
});

test('een winkel die veel pagina\'s ophaalt maar geen enkele prijs vindt, is stil kapot', () => {
  // karpettenkelder.nl, november 2026: 2.158 pagina's, 0 prijzen, en toch ✅.
  assert.strictEqual(isSilentShop(2158, 0), true);
  assert.strictEqual(isSilentShop(20, 0), true);
  // Eén prijs is genoeg: dan werkt de prijslezer nog.
  assert.strictEqual(isSilentShop(2158, 1), false);
  // Een handvol pagina's zonder prijs zegt nog niets.
  assert.strictEqual(isSilentShop(3, 0), false);
});
