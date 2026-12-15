/**
 * index-shops.js – bouwt de competitor_index tabel door alle shops te crawlen.
 *
 * Aanroepen:
 *   node catalog-volledig/index-shops.js [--shop vloerkledenloods.nl] [--reset]
 *
 * --shop  : indexeer alleen deze shop (herhaald gebruik voor meerdere shops)
 * --reset : wis de index voor de geselecteerde shop(s) vóór het indexeren
 *
 * Strategie per platform:
 *   shopify      -> /products.json API (inclusief variantprijzen), via een
 *                   headless browser (browser-http.js): Shopify weigert onze
 *                   gewone HTTP-client sinds december 2026 met een 429
 *   woocommerce  -> WC Store API + per-pagina variaties-JSON
 *   custom       -> sitemap-crawl → URL-filtering → upsert in index
 *                   (prijzen worden apart gefetcht door fetch-prices.js)
 */

const path = require('path');
const { openDb, clearIndex, upsertIndex, pruneUnknownSkus } = require('./storage');
const { loadCatalog }  = require('./catalog');
const { normBrand, normModel, slugMatchScore } = require('./normalize');
const { indexShopify } = require('./indexers/shopify');
const { indexWooCommerce } = require('./indexers/woocommerce');
const { fetchSitemapUrls, fetchListUrls } = require('./indexers/sitemap');
const { indexUrls }   = require('./discover');
const { SHOPIFY_SHOPS, WOOCOMMERCE_SHOPS, CUSTOM_SHOPS } = require('./shops');
const { sleep } = require('./http');
const { runPerShop } = require('./shop-runner');
const { createBrowserFetcher } = require('./browser-http');

const CSV_PATH = process.env.CATALOG_CSV || path.join(__dirname, '..', '..', 'HW-PIM', 'Result_6.csv');

// ── Custom-shop sitemap indexer ───────────────────────────────────────────────

async function indexCustomShop(db, shopCfg, catalog) {
  const { key, sitemapUrl, listUrl } = shopCfg;

  let allUrls = [];

  if (sitemapUrl) {
    console.log(`  sitemap crawl: ${sitemapUrl}`);
    try {
      allUrls = await fetchSitemapUrls(sitemapUrl, 100_000);
    } catch (e) {
      console.warn(`  ⚠ sitemap fout voor ${key}: ${e.message}`);
    }
    console.log(`  ${allUrls.length} URL's in sitemap`);
  }

  // Geen (bruikbare) sitemap: sommige winkels hebben er simpelweg geen, en
  // dan is hun eigen overzichtspagina de bron. Ook de terugval als een
  // sitemap leeg terugkomt — dat is in de praktijk hetzelfde probleem.
  if (allUrls.length === 0 && listUrl) {
    console.log(`  lijst-crawl: ${listUrl}`);
    allUrls = await fetchListUrls(shopCfg);
    console.log(`  ${allUrls.length} URL's uit de overzichtspagina's`);
  }

  if (allUrls.length === 0) {
    console.warn(`  ⚠ geen enkele URL gevonden voor ${key}`);
    return { indexed: 0 };
  }

  const { indexed } = indexUrls(db, shopCfg, catalog, allUrls);
  console.log(`  ${indexed} URL's gematcht op catalogusmodellen`);
  return { indexed };
}

// ── Hoofd-orchestrator ────────────────────────────────────────────────────────

async function main() {
  const args    = process.argv.slice(2);
  const shopArg = args.filter((_, i) => args[i - 1] === '--shop');
  const reset   = args.includes('--reset');
  const single  = args.includes('--single');

  const db      = openDb();
  const catalog = loadCatalog(CSV_PATH);
  console.log(`Catalogus: ${catalog.entries.length} regels, ${catalog.fixedEntries.length} vaste maten, ${catalog.models.size} unieke modellen`);

  if (!single) {
    // Prijzen van SKU's die de catalogus verlaten hebben komen nooit meer langs
    // de scraper en zouden dus met hun oude scraped_at blijven staan.
    const { pruned, skipped } = pruneUnknownSkus(db, catalog.bySku.keys());
    if (skipped) {
      console.warn('  ⚠ catalogus te klein — opruimen van onbekende SKU-prijzen overgeslagen');
    } else if (pruned) {
      console.log(`  ${pruned} prijzen opgeruimd van SKU's die niet meer in de catalogus staan`);
    }

    // Elke winkel in een eigen proces met een eigen tijdslimiet (shop-runner.js):
    // een winkel die uitloopt of vastloopt houdt de rest niet meer op.
    const keys = [...SHOPIFY_SHOPS, ...WOOCOMMERCE_SHOPS, ...CUSTOM_SHOPS]
      .filter(s => !s.browser)
      .map(s => s.key)
      .filter(k => !shopArg.length || shopArg.includes(k));
    if (!keys.length) {
      console.error('Geen shops gevonden (controleer --shop argument)');
      process.exit(1);
    }
    await runPerShop(__filename, keys, reset ? ['--reset'] : []);
    console.log('\n✅ Indexering klaar. Draai nu: node catalog-volledig/fetch-prices.js');
    return;
  }

  // Bepaal welke shops we draaien (met --single: precies één)
  const runShops = shopArg.length
    ? [...SHOPIFY_SHOPS, ...WOOCOMMERCE_SHOPS, ...CUSTOM_SHOPS].filter(s => shopArg.includes(s.key))
    : [...SHOPIFY_SHOPS, ...WOOCOMMERCE_SHOPS, ...CUSTOM_SHOPS];

  if (!runShops.length) {
    console.error('Geen shops gevonden (controleer --shop argument)');
    process.exit(1);
  }

  for (const shopCfg of runShops) {
    console.log(`\n▶ ${shopCfg.key}`);
    if (reset) { clearIndex(db, shopCfg.key); console.log('  Index gewist'); }

    let result;
    try {
      if (SHOPIFY_SHOPS.includes(shopCfg)) {
        const fetcher = createBrowserFetcher();
        try {
          result = await indexShopify(db, {
            shop:          shopCfg.key,
            base:          shopCfg.base,
            brands:        shopCfg.brands,
            catalogModels: catalog.models,
            bySku:         catalog.bySku,
            requireDiscriminator: shopCfg.requireDiscriminator,
            sizeAliases:   shopCfg.sizeAliases,
            fallbackBrand: shopCfg.fallbackBrand,
            productTags:   shopCfg.productTags,
            vendorAliases: shopCfg.vendorAliases,
            collection:    shopCfg.collection,
            pageDelayMs:   shopCfg.pageDelayMs,
            getJson:       fetcher.getJson,
          });
        } finally {
          await fetcher.close();
        }
        console.log(`  ✅ ${result.indexed} producten geïndexeerd, ${result.priced} prijzen opgeslagen`);

      } else if (WOOCOMMERCE_SHOPS.includes(shopCfg)) {
        // Sla browser-shops over (die staan in CUSTOM_SHOPS)
        result = await indexWooCommerce(db, {
          shop:          shopCfg.key,
          base:          shopCfg.base,
          brands:        shopCfg.brands,
          catalogModels: catalog.models,
          bySku:         catalog.bySku,
          requireDiscriminator: shopCfg.requireDiscriminator,
          slugAliases:   shopCfg.slugAliases,
          pageDelayMs:   shopCfg.pageDelayMs,
        });
        console.log(`  ✅ ${result.indexed} producten geïndexeerd, ${result.priced} prijzen opgeslagen`);

      } else {
        // Custom shop
        if (shopCfg.browser) {
          console.log(`  ⏭ browser-shop (${shopCfg.key}) – overgeslagen (zie fetch-prices.js --browser)`);
          continue;
        }
        result = await indexCustomShop(db, shopCfg, catalog);
        console.log(`  ✅ ${result.indexed} URL's geïndexeerd (prijzen via fetch-prices.js)`);
      }
    } catch (e) {
      console.error(`  ❌ fout bij ${shopCfg.key}: ${e.message}`);
      process.exitCode = 1;
    }

  }
}

main().catch(e => { console.error(e); process.exit(1); });
