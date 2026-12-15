/**
 * fetch-prices.js – haalt de ontbrekende prijzen op voor geïndexeerde producten.
 *
 * Aanroepen:
 *   node catalog-volledig/fetch-prices.js [--shop karpettenkelder.nl] [--concurrency 6]
 *
 * Werking:
 *   1. Laad catalogus + competitor_index uit DB
 *   2. Bepaal per (shop, sku) welke prijs nog ontbreekt
 *   3. Zoek bijbehorende product-URL op in de index (via brand+model match)
 *   4. Pas shop-specifieke getPrijs-functie toe op HTML van de URL
 *   5. Sla op in prices-tabel (sticky)
 *
 * Shopify + WooCommerce: prijzen zijn al opgeslagen tijdens indexering.
 * Custom shops: hier worden de prijzen gefetcht.
 */

const path = require('path');
const { openDb, getIndexForShop, recordPrice, deletePrice, unpricedSkus, findInIndex } = require('./storage');
const { loadCatalog }  = require('./catalog');
const { normBrand, normModel, isRealPrice, isVanaf, fmtEuro, detectShape, modelIdentityMatches, pageMatchesEntry, identityOptionsFor, applyWordAliases } = require('./normalize');
const { getText, createQueue, sleep } = require('./http');
const { extractJsonLdPrice, parsePriceStr } = require('./indexers/sitemap');
const { CUSTOM_SHOPS } = require('./shops');

const { runPerShop } = require('./shop-runner');

const CSV_PATH   = process.env.CATALOG_CSV || path.join(__dirname, '..', '..', 'HW-PIM', 'Result_6.csv');
const CONCURRENCY = Number(process.env.CONCURRENCY || process.argv.find((_, i) => process.argv[i - 1] === '--concurrency') || 6);

// ── Hulpfuncties ─────────────────────────────────────────────────────────────

/** Vorm van een index-rij; oude rijen (shape NULL) vallen terug op detectie uit model/URL. */
function rowShape(row) {
  return row.shape ?? detectShape(row.norm_model, row.url) ?? 'rechthoek';
}

/**
 * Klopt de maat en vorm in de URL met deze entry? Alleen voor winkels met één
 * pagina per maat (`sizeFromUrl`); voor de rest is elke URL van het model goed.
 */
function urlFitsEntry(url, entry, shopCfg) {
  if (!shopCfg?.fromUrl || !shopCfg.sizeFromUrl) return true;
  const size = shopCfg.sizeFromUrl(url);
  return !!size && size.widthCm === entry.widthCm && size.heightCm === entry.heightCm
    && (detectShape(url) ?? 'rechthoek') === entry.shape;
}

/**
 * Hoeveel woorden draagt de naam van deze indexrij die ons model niet
 * verklaart? Merk, maat en getallen tellen niet mee.
 *
 * Een winkel kan twee kleden hebben die allebei op ons model passen:
 * vloerkledenvoordelig verkoopt "Karpi Rousseau 36" (€ 429,20) én "Karpi
 * Hotel Rousseau 36" (€ 398,25). Dan hoort "Rousseau 36" bij de eerste,
 * dezelfde regel als `unexplainedWords` in de Shopify- en Woo-indexers. Een
 * kleurnaam die alleen de concurrent noemt ("Babylon 8545 Alhambra") doet
 * er niet toe zolang er maar één kandidaat is.
 */
function extraNameWords(row, entry) {
  const ours = new Set([...entry.normModel.split(' '), ...String(entry.normBrand ?? '').split(' ')]);
  return String(row.title ?? '').toLowerCase().split(/[^a-z]+/)
    .filter(w => w.length >= 3 && !ours.has(w) && !['vloerkleed', 'karpet', 'louis', 'poortere', 'karpi', 'mart', 'visser'].includes(w))
    .length;
}

/**
 * Geef het beste index-record voor (shop, entry) terug, of null. Vorm moet
 * overeenkomen.
 *
 * Bij winkels met één pagina per maat staat hetzelfde model er meerdere keren
 * in, één keer per maat. Vroeger kwam altijd de eerste terug, en die had
 * meestal een andere maat, zodat de maatcheck erna hem afkeurde: per model
 * kreeg zo hooguit één maat een prijs. Daarom de URL met de juiste maat.
 */
function findUrl(db, shop, entry, requireDiscriminator = false, shopCfg = null) {
  // Exacte match op normBrand + normModel
  // Winkels met één pagina voor alle vormen (`mixedShapes`): de vorm van de
  // indexrij zegt dan niets, getPrijs kiest de juiste maatoptie.
  const shapeFits = r => shopCfg?.mixedShapes || rowShape(r) === entry.shape;
  const rows = findInIndex(db, shop, entry.normBrand, entry.normModel).filter(shapeFits)
    .sort((a, b) => extraNameWords(a, entry) - extraNameWords(b, entry));
  const fitting = rows.find(r => urlFitsEntry(r.url, entry, shopCfg));
  if (fitting) return fitting.url;
  if (rows.length) return rows[0].url;

  // Fuzzy: zoek records met hetzelfde brand, check of entry.normModel start met
  // de eerste twee tokens van het competitor model (of vice versa)
  const brandRows = db.prepare(
    `SELECT * FROM competitor_index WHERE shop = ? AND norm_brand = ?`
  ).all(shop, entry.normBrand);

  const entryTokens = entry.normModel.split(' ').filter(Boolean);
  const ordered = [...brandRows].sort((a, b) => urlFitsEntry(b.url, entry, shopCfg) - urlFitsEntry(a.url, entry, shopCfg));
  for (const row of ordered) {
    if (!shapeFits(row)) continue;
    if (!modelIdentityMatches(entry.normModel, row.norm_model + ' ' + row.url, entry.mustHave,
        { requireDiscriminator, ...identityOptionsFor(entry) })) continue;
    const rowTokens = row.norm_model.split(' ').filter(Boolean);
    const hits = entryTokens.filter(t => rowTokens.includes(t)).length;
    if (hits >= Math.min(2, entryTokens.length) && hits / entryTokens.length >= 0.7) {
      return row.url;
    }
  }
  return null;
}

/** Fetch prijs voor één (entry, shopCfg, url). */
/**
 * Markeer de prijs van een vanaf-shop als "Vanaf €…" (de import negeert die,
 * het is de prijs van de kleinste maat). getPrijs van zo'n shop zet het er
 * vaak zelf al voor (zie shops.js); nog een keer gaf "Vanaf Vanaf € 220,00".
 */
function withVanaf(priceStr, shopCfg) {
  if (!priceStr || !shopCfg.vanaf || isVanaf(priceStr)) return priceStr;
  return `Vanaf ${priceStr}`;
}

/** Onder dit aantal opgehaalde pagina's zegt "geen enkele prijs" nog niets. */
const SILENT_MIN_PAGES = 20;

/**
 * Of een winkel stil kapot is: genoeg pagina's opgehaald, geen enkele prijs.
 *
 * Een pagina zonder prijs schrijft 'n.v.t.', en dat overschrijft een echte
 * prijs nooit (sticky). Verandert een winkel zijn pagina-opbouw, dan blijven
 * dus de oude prijzen staan zonder ooit ververst te worden, en eindigde de
 * run gewoon met ✅. Zo bleven karpettenkelder.nl (nieuwe maatknoppen) en
 * kleed.nl (naar Shopify) in november 2026 wekenlang onopgemerkt stil.
 */
function isSilentShop(pagesFetched, pricesFound) {
  return pagesFetched >= SILENT_MIN_PAGES && pricesFound === 0;
}

/** @returns {Promise<string|null>} de vastgelegde prijs, of null als er geen was */
async function fetchOne(db, entry, shopCfg, url) {
  let html;
  try { html = await getText(url); } catch (e) {
    recordPrice(db, entry.sku, shopCfg.key, 'n.v.t.', url);
    return null;
  }

  // Titel-guard: de slug waarop geïndexeerd is mist soms het dessinnummer dat
  // de paginatitel wél toont — dan is dit tóch de verkeerde productpagina.
  const pageTitle = applyWordAliases(html.match(/<title>([^<]*)<\/title>/i)?.[1] ?? '', shopCfg.slugAliases);
  if (!pageMatchesEntry(pageTitle, applyWordAliases(url, shopCfg.slugAliases), entry, { requireDiscriminator: shopCfg.requireDiscriminator, anyShape: !!shopCfg.mixedShapes })) {
    // Positieve afkeuring: gooi een eerder (fout) vastgelegde prijs weg i.p.v.
    // 'n.v.t.' te schrijven, dat de sticky recordPrice zou negeren.
    deletePrice(db, entry.sku, shopCfg.key);
    recordPrice(db, entry.sku, shopCfg.key, 'n.v.t.', null);
    return null;
  }

  let priceStr = null;

  if (shopCfg.fromUrl) {
    // Maat zit in URL; prijs ophalen via JSON-LD
    const p = extractJsonLdPrice(html);
    priceStr = withVanaf(p ? fmtEuro(p) : null, shopCfg);
  } else if (shopCfg.getPrijs) {
    priceStr = withVanaf(shopCfg.getPrijs(html, entry.widthCm, entry.heightCm, entry.shape), shopCfg);
  }

  recordPrice(db, entry.sku, shopCfg.key, priceStr ?? 'n.v.t.', url);
  return isRealPrice(priceStr) ? priceStr : null;
}

// ── Hoofd-orchestrator ────────────────────────────────────────────────────────

async function main() {
  const args    = process.argv.slice(2);
  const shopArg = args.filter((_, i) => args[i - 1] === '--shop');

  // Zonder --single: elke winkel in een eigen proces met een eigen tijdslimiet
  // (shop-runner.js), zodat één trage winkel de rest niet ophoudt.
  if (!args.includes('--single')) {
    const keys = CUSTOM_SHOPS
      .filter(s => shopArg.length ? shopArg.includes(s.key) : !s.browser)
      .map(s => s.key);
    await runPerShop(__filename, keys);
    console.log('\n✅ Prijzen ophalen klaar. Draai nu: node catalog-volledig/excel.js');
    return;
  }

  const db      = openDb();
  const catalog = loadCatalog(CSV_PATH);
  const enqueue = createQueue(CONCURRENCY);

  // Alleen custom shops (Shopify/WooCommerce zijn al geprijsd tijdens indexering)
  const shops = shopArg.length
    ? CUSTOM_SHOPS.filter(s => shopArg.includes(s.key))
    : CUSTOM_SHOPS.filter(s => !s.browser);

  for (const shopCfg of shops) {
    console.log(`\n▶ ${shopCfg.key}`);
    const allSkus = catalog.fixedEntries.map(e => e.sku);
    const todo    = unpricedSkus(db, shopCfg.key, allSkus);
    console.log(`  ${todo.length} SKU's zonder prijs (van ${allSkus.length})`);
    if (!todo.length) { console.log('  Alles al geprijsd, skip.'); continue; }

    const tasks = [];
    for (const sku of todo) {
      const entry = catalog.bySku.get(sku);
      if (!entry) continue;

      // Zoek URL op in index
      const url = findUrl(db, shopCfg.key, entry, shopCfg.requireDiscriminator, shopCfg);
      if (!url) {
        // Niet in index = shop verkoopt dit model waarschijnlijk niet
        recordPrice(db, sku, shopCfg.key, 'n.v.t.', null);
        continue;
      }

      // Voor fromUrl shops: controleer of maat én vorm in de URL kloppen
      // (bijv. "…-200x290ovaal" mag nooit de rechthoek-entry prijzen)
      if (shopCfg.fromUrl && shopCfg.sizeFromUrl) {
        const urlSize  = shopCfg.sizeFromUrl(url);
        const urlShape = detectShape(url) ?? 'rechthoek';
        if (!urlSize || urlSize.widthCm !== entry.widthCm || urlSize.heightCm !== entry.heightCm || urlShape !== entry.shape) {
          // Andere maat of vorm in URL; we kunnen de prijs hier niet zeker bepalen
          recordPrice(db, sku, shopCfg.key, 'n.v.t.', null);
          continue;
        }
      }

      tasks.push(enqueue(() => fetchOne(db, entry, shopCfg, url)));
    }

    let done = 0, found = 0;
    const total = tasks.length;
    await Promise.all(tasks.map(t => t.then(price => {
      done++;
      if (price) found++;
      if (done % 100 === 0) process.stdout.write(`\r  ${done}/${total}`);
    })));

    if (isSilentShop(done, found)) {
      console.error(`\r  ❌ ${shopCfg.key}: ${done} pagina's opgehaald maar geen enkele prijs gevonden — waarschijnlijk is de pagina-opbouw veranderd (getPrijs in shops.js). De oude prijzen blijven staan maar worden niet ververst.`);
      process.exitCode = 1;
    } else {
      console.log(`\r  ✅ ${done} pagina's opgehaald, ${found} met prijs`);
    }
    await sleep(500);
  }

  console.log('\n✅ Prijzen ophalen klaar. Draai nu: node catalog-volledig/excel.js');
}

if (require.main === module) main().catch(e => { console.error(e); process.exit(1); });

module.exports = { findUrl, urlFitsEntry, extraNameWords, withVanaf, isSilentShop };
