/**
 * normalize.test.js – unit tests voor de vorm-bewuste normalisatie/matching.
 *
 * Draaien: npm run volledig:test   (node --test, geen extra dependencies)
 */

const { test } = require('node:test');
const assert   = require('node:assert');
const fs       = require('node:fs');
const os       = require('node:os');
const path     = require('node:path');

const { detectShape, productShape, normModel, parseSize, designNumbers, numbersCompatible, hasModelNameToken, containsAllTokens, pageMatchesEntry, colorWords, colorsCompatible, sizeMatches } = require('./normalize');
const { loadCatalog } = require('./catalog');

test('detectShape herkent vormen in modelnaam, maat, titel en slug', () => {
  assert.equal(detectShape('Diamante 01 Oval'), 'ovaal');
  assert.equal(detectShape('Brush Ovale 13'), 'ovaal');
  assert.equal(detectShape('Ovaal 200 cm x 290 cm'), 'ovaal');
  assert.equal(detectShape('mart-visser-vloerkleed-brush-ovaal-200x290cm-beige'), 'ovaal');
  assert.equal(detectShape('Montgomery 2787 Rond'), 'rond');
  assert.equal(detectShape('Rond 200 cm'), 'rond');
  assert.equal(detectShape('rond-wollen-vloerkleed-vincere-04-de-munk-carpets'), 'rond');
  assert.equal(detectShape('Ø 160 cm'), 'rond');
  assert.equal(detectShape('Loper 80 x 300'), 'loper');
  assert.equal(detectShape('Gentle 13 Ellips'), 'ovaal');
  assert.equal(detectShape('Gentle 13 Organic'), 'organisch');
  assert.equal(detectShape('Vernon 18 - Honey Custard in Organische Vorm'), 'organisch');
  assert.equal(detectShape('Diamante 01', '200 cm x 250 cm'), null);
  // "rond"/"oval" mag niet in woorddelen matchen
  assert.equal(detectShape('Gironde 12'), null);
  assert.equal(detectShape('Ovalis'), null);
});

test('normModel stript vormwoorden zodat vorm een aparte matchdimensie is', () => {
  assert.equal(normModel('Diamante 01 Oval'), normModel('Diamante 01'));
  assert.equal(normModel('Montgomery 2787 Rond'), 'montgomery 2787');
  assert.equal(normModel('rond wollen vincere 04'), 'wollen vincere 04');
  // Accenten worden getranslitereerd, niet tot losse tokens gehakt
  assert.equal(normModel('Suède Shades 11 - Shimmer Sand'), 'suede shades 11 shimmer sand');
  assert.equal(normModel('Cendré 21'), 'cendre 21');
});

test('parseSize parseert rechthoek- en rondmaten', () => {
  assert.deepEqual(parseSize('200 cm x 290 cm'), { widthCm: 200, heightCm: 290 });
  assert.deepEqual(parseSize('Ovaal 200 cm x 290 cm'), { widthCm: 200, heightCm: 290 });
  assert.deepEqual(parseSize('Rond 200 cm'), { widthCm: 200, heightCm: 200 });
  assert.deepEqual(parseSize('200 cm rond'), { widthCm: 200, heightCm: 200 });
  assert.deepEqual(parseSize('Ø 160'), { widthCm: 160, heightCm: 160 });
  assert.equal(parseSize('Maatwerk'), null);
  assert.equal(parseSize('Rond Maatwerk'), null);
  assert.equal(parseSize('10 x 15 cm'), null);
});

test('parseSize leest een ronde doorsnede in meters', () => {
  // youlikeitwonen.nl, Amado 6474/6282
  assert.deepEqual(parseSize('Rond 2 meter doorsnede'), { widthCm: 200, heightCm: 200 });
  assert.deepEqual(parseSize('Rond 2,40 cm Doorsnede'), { widthCm: 240, heightCm: 240 });
  assert.deepEqual(parseSize('Rond 1.6 m'), { widthCm: 160, heightCm: 160 });
  assert.deepEqual(parseSize('Rond 240 cm doorsnede'), { widthCm: 240, heightCm: 240 });

  // Een los cijfer zonder eenheid is geen maat: "-2" is een slug-volgnummer.
  assert.equal(parseSize('vloerkleed-rond-2'), null);
  assert.equal(parseSize('Rond 2'), null);
});

test('designNumbers negeert maatparen en product-IDs', () => {
  assert.deepEqual(designNumbers('brush ocker brown 69'), ['69']);
  assert.deepEqual(designNumbers('mart visser cender vintage oker 69 142239675'), ['69']);
  assert.deepEqual(designNumbers('brush ovaal 200x290cm beige'), []);
  assert.deepEqual(designNumbers('aspen 7270 160-x-230-cm'), ['7270']);
  assert.deepEqual(designNumbers('gentle'), []);
});

test('numbersCompatible verwerpt botsende kleurnummers', () => {
  // Brush Ovale-bug: kleur 13/32 kregen de prijs van de 69-pagina
  assert.equal(numbersCompatible('brush 13', 'brush ocker brown 69'), false);
  assert.equal(numbersCompatible('brush 13', 'brush chalk beige 13'), true);
  // Zero-padding is hetzelfde kleurnummer; een echt ander nummer niet
  assert.equal(numbersCompatible('casablanca 1', 'casablanca c 01 beige creme'), true);
  assert.equal(numbersCompatible('diamante 01', 'de munk carpets diamante 1 141125241'), true);
  assert.equal(numbersCompatible('milano 11', 'de munk carpets milano 1 141125287'), false);
  assert.equal(numbersCompatible('brush 32', 'brush ovaal 200x290cm beige'), true); // slug zonder kleurnummer: geen oordeel
  assert.equal(numbersCompatible('aspen 7270', 'aspen 7270 160 230'), true);
  assert.equal(numbersCompatible('gentle', 'gentle 13'), true);
});

test('hasModelNameToken eist de modelnaam zelf in titel of slug', () => {
  // kleed.nl-bug: "Prosper 69 - Vintage Copper" koppelde aan de Cendre-pagina
  assert.equal(hasModelNameToken('mart visser cender vintage oker 69 142239675', 'prosper 69 vintage copper'), false);
  assert.equal(hasModelNameToken('mart visser prosper vintage copper 69', 'prosper 69 vintage copper'), true);
  assert.equal(hasModelNameToken('brush chalk beige 13', 'brush 13'), true);
  assert.equal(hasModelNameToken('wollen vloerkleed diamante 01 de munk carpets', 'diamante 01'), true);
  assert.equal(hasModelNameToken('wollen vloerkleed milano 04 de munk carpets', 'diamante 01'), false);
});

test('structuurvarianten krijgen verplichte extra tokens (mustHave)', () => {
  const csv = [
    'KP00350.1,Karpi,Gentle 13,160 cm x 230 cm,599',
    'KP00350.Plaza.1,Karpi,Gentle 13 Plaza,160 cm x 230 cm,919',
    'KP00350.Organic.1,Karpi,Gentle 13 Organic,160 cm x 230 cm,919',
    'KP00350.Ellips.1,Karpi,Gentle 13 Ellips,160 cm x 230 cm,919',
    'KP00200.1,Mart Visser,Prosper 69 - Vintage Copper,160 cm x 230 cm,359',
  ].join('\n');
  const tmp = path.join(os.tmpdir(), `catalog-musthave-test-${process.pid}.csv`);
  fs.writeFileSync(tmp, csv);
  try {
    const catalog = loadCatalog(tmp);

    // "Gentle 13 Plaza" mag alleen matchen als "plaza" in de competitor-tekst staat
    const plaza = catalog.bySku.get('KP00350.Plaza.1');
    assert.deepEqual(plaza.mustHave, ['plaza']);
    assert.equal(containsAllTokens('hoogpolig vloerkleed gentle 13 karpi', plaza.mustHave), false);
    assert.equal(containsAllTokens('gentle 13 plaza karpi', plaza.mustHave), true);

    // Het basismodel zelf heeft geen verplichte extra tokens
    assert.deepEqual(catalog.bySku.get('KP00350.1').mustHave, []);

    // "Ellips" en "Organic" zijn vormen, geen structuurwoorden: zelfde
    // model-key, andere shape
    assert.equal(catalog.bySku.get('KP00350.Ellips.1').shape, 'ovaal');
    assert.equal(catalog.bySku.get('KP00350.Organic.1').shape, 'organisch');
    assert.equal(catalog.bySku.get('KP00350.Organic.1').normModel, 'gentle 13');

    // Zonder kale naamgenoot geen verplichte tokens (kleurnaam-suffix blijft optioneel)
    assert.deepEqual(catalog.bySku.get('KP00200.1').mustHave, []);
  } finally {
    fs.unlinkSync(tmp);
  }
});

test('pageMatchesEntry keurt de verkeerde productpagina af op de titel', () => {
  const babylon = { normModel: 'fading world babylon 8545', mustHave: [] };
  // volero-bug: slug zonder nummer, titel toont het echte (andere) dessin
  assert.equal(pageMatchesEntry(
    'Vintage vloerkleed - The Fading World Pink Flash 8261',
    'https://www.volero.nl/louis-de-poortere-vloerkleed-the-fading-world-pink.html',
    babylon
  ), false);
  assert.equal(pageMatchesEntry(
    'Vintage vloerkleed - The Fading World Babylon 8545',
    'https://www.volero.nl/louis-de-poortere-vloerkleed-the-fading-world-babylon.html',
    babylon
  ), true);
  // HTML-entities mogen geen nep-dessinnummer opleveren
  assert.equal(pageMatchesEntry(
    'Mart Visser Vloerkleed Prosper kopen? &#9193; Giga Meubel',
    'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-155x230cm-wit',
    { normModel: 'prosper 21 cyprus white', mustHave: [] }
  ), true);
  // …maar de kleur in de slug telt wél mee: gigameubel noemt geen dessinnummer,
  // dus zonder kleurcheck kreeg élke Prosper-kleur de prijs van de witte pagina.
  assert.equal(pageMatchesEntry(
    'Mart Visser Vloerkleed Prosper kopen? &#9193; Giga Meubel',
    'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-155x230cm-wit',
    { normModel: 'prosper 25 black', mustHave: [] }
  ), false);
  // Accenten in de titel breken de modelnaam-check niet
  assert.equal(pageMatchesEntry(
    'Mart Visser Suède Shades 11 - Shimmer Sand',
    'https://www.floorpassion.nl/mart-visser-suede-shades-11-shimmer-sand.html',
    { normModel: 'suede shades 11', mustHave: [] }
  ), true);
  // floorpassion-bug: de organisch-gevormde variant (€759) prijsde onze
  // rechthoekige Vernon (advies €429)
  assert.equal(pageMatchesEntry(
    'Vernon 18 - Honey Custard in Organische Vorm - Floorpassion',
    'https://www.floorpassion.nl/vernon-18-honey-custard-in-organische-vorm.html',
    { normModel: 'vernon 18 honey custard', mustHave: [], shape: 'rechthoek' }
  ), false);
  assert.equal(pageMatchesEntry(
    'Mart Visser Vloerkleed Vernon 18 - Honey Custard - Floorpassion',
    'https://www.floorpassion.nl/vernon-18-honey-custard.html',
    { normModel: 'vernon 18 honey custard', mustHave: [], shape: 'rechthoek' }
  ), true);
});

test('loadCatalog geeft elke entry een vorm en prijst ovaal/rond niet als rechthoek', () => {
  const csv = [
    'DMC0013.2,De Munk,Diamante 01,200 cm x 250 cm,979',
    'DMC0014.Oval.2,De Munk,Diamante 01 Oval,200 cm x 250 cm,1049',
    'ERG9561.Rond.1,Eurogros,Montgomery 2787 Rond,Rond 200 cm,299',
    'KP00350.R,Karpi,Gentle 13,Rond Maatwerk,209',
  ].join('\n');
  const tmp = path.join(os.tmpdir(), `catalog-shape-test-${process.pid}.csv`);
  fs.writeFileSync(tmp, csv);
  try {
    const catalog = loadCatalog(tmp);

    assert.equal(catalog.bySku.get('DMC0013.2').shape, 'rechthoek');
    assert.equal(catalog.bySku.get('DMC0014.Oval.2').shape, 'ovaal');
    assert.equal(catalog.bySku.get('ERG9561.Rond.1').shape, 'rond');
    assert.deepEqual(
      { w: catalog.bySku.get('ERG9561.Rond.1').widthCm, h: catalog.bySku.get('ERG9561.Rond.1').heightCm },
      { w: 200, h: 200 }
    );
    // Rond Maatwerk blijft maatwerk (geen vaste maat)
    assert.equal(catalog.bySku.get('KP00350.R').isMaatwerk, true);
    assert.equal(catalog.fixedEntries.length, 3);

    // Rechthoek en ovaal delen één model-key (vormwoorden gestript) maar
    // blijven onderscheidbaar via entry.shape — dezelfde maat, andere vorm.
    const key = catalog.bySku.get('DMC0013.2').normBrand + '|' + catalog.bySku.get('DMC0013.2').normModel;
    const entries = catalog.models.get(key);
    assert.equal(entries.length, 2);
    const shapes = new Set(entries.map(e => e.shape));
    assert.deepEqual([...shapes].sort(), ['ovaal', 'rechthoek']);
  } finally {
    fs.unlinkSync(tmp);
  }
});

test('karpettenkelder leest de maatknoppen van na november 2026 (prijs vóór data-titel, op de input)', () => {
  const { CUSTOM_SHOPS } = require('./shops');
  const kk = CUSTOM_SHOPS.find(s => s.key === 'karpettenkelder.nl');

  // Echte markup van karpettenkelder.nl, 15-12-2026 (Twilight 2211).
  const html = `
    <input type="radio" id="ctrlMaatId_69" name="CardItem.MaatId" value="69" data-prijs="85.00" data-m2="0.58" data-titel="63 x 130" checked />
    <input type="radio" id="ctrlMaatId_20" name="CardItem.MaatId" value="20" data-prijs="409.00" data-m2="4.3" data-titel="200 rond &#xD8;" />
    <input type="radio" id="ctrlMaatId_21" name="CardItem.MaatId" value="21" data-prijs="385.00" data-m2="4.3" data-titel="200 x 200 rechthoek" />
    <input type="radio" id="ctrlMaatId_23" name="CardItem.MaatId" value="23" data-prijs="559.00" data-m2="4.38" data-titel="200 x 290 rechthoek" />
    <input type="radio" id="ctrlMaatId_187" name="CardItem.MaatId" value="187" data-prijs="585.00" data-m2="4.38" data-titel="200 x 290 ovaal" />
    <input type="radio" id="ctrlMaatId_44" name="CardItem.MaatId" value="44" data-prijs="1199.00" data-titel="160 x 230 core speciale vorm" />`;

  assert.equal(kk.getPrijs(html, 200, 290, 'rechthoek'), '€ 559,00');
  assert.equal(kk.getPrijs(html, 63, 130, 'rechthoek'), '€ 85,00');
  assert.equal(kk.getPrijs(html, 200, 290, 'ovaal'), '€ 585,00');
  assert.equal(kk.getPrijs(html, 200, 200, 'rond'), '€ 409,00');
  assert.equal(kk.getPrijs(html, 200, 200, 'rechthoek'), '€ 385,00');
  assert.equal(kk.getPrijs(html, 160, 230, 'rechthoek'), null);
  assert.equal(kk.getPrijs(html, 250, 300, 'rechthoek'), null);
});

test('karpettenkelder prijst een maat zonder vormwoord als rechthoek, maar geen speciale vorm', () => {
  const { CUSTOM_SHOPS } = require('./shops');
  const kk = CUSTOM_SHOPS.find(s => s.key === 'karpettenkelder.nl');

  // Echte markup van karpettenkelder.nl: de vorm staat er soms wél
  // ("200 x 300 rechthoek") en soms níet ("250 x 300").
  const html = `
    <li class="maat-item-to-filter" data-title="200 x 300 rechthoek">
      <input name="CardItem.MaatId" value="24" data-prijs="2349.00" type="radio" />
    </li>
    <li class="maat-item-to-filter" data-title="250 x 300">
      <input name="CardItem.MaatId" value="28" data-prijs="2939.00" type="radio" />
    </li>
    <li class="maat-item-to-filter" data-title="200 x 290 ovaal">
      <input name="CardItem.MaatId" value="31" data-prijs="1899.00" type="radio" />
    </li>
    <li class="maat-item-to-filter" data-title="160 x 230 core speciale vorm">
      <input name="CardItem.MaatId" value="44" data-prijs="1199.00" type="radio" />
    </li>`;

  assert.equal(kk.getPrijs(html, 200, 300, 'rechthoek'), '€ 2.349,00');
  // Kale maat = rechthoek; vóór deze fix leverde dit null en dus een gat.
  assert.equal(kk.getPrijs(html, 250, 300, 'rechthoek'), '€ 2.939,00');
  assert.equal(kk.getPrijs(html, 200, 290, 'ovaal'), '€ 1.899,00');
  // Een onbekend achtervoegsel is géén rechthoek en mag geen prijs opleveren.
  assert.equal(kk.getPrijs(html, 160, 230, 'rechthoek'), null);
  // Een ovale maat mag nooit de rechthoekprijs pakken.
  assert.equal(kk.getPrijs(html, 250, 300, 'ovaal'), null);
});

test('colorsCompatible verwerpt botsende kleurNAMEN, NL en EN door elkaar', () => {
  // Love Shaggy onderscheidt zich alleen door een kleurwoord: zonder deze
  // check kregen Taupe/Antraciet/Lichtbruin de prijs van de beige pagina.
  assert.equal(colorsCompatible('love shaggy taupe', 'karpet love shaggy beige'), false);
  assert.equal(colorsCompatible('love shaggy beige', 'karpet love shaggy beige'), true);
  // NL/EN zijn dezelfde kleur; "Prosper 25 - Black" mag niet van de witte pagina.
  assert.equal(colorsCompatible('prosper 25 black', 'mart visser prosper 200x290cm wit'), false);
  assert.equal(colorsCompatible('prosper 25 black', 'mart visser prosper zwart'), true);
  // Geen kleur aan één van beide kanten = geen oordeel.
  assert.equal(colorsCompatible('montgomery 2787', 'montgomery 3372 grijs taupe zand'), true);
  assert.equal(colorsCompatible('sisal gold 22', 'sisal gold 22 antraciet grijs'), true);
  assert.deepEqual(colorWords('love shaggy lichtbruin'), ['lichtbruin']);
  // Lichtbruin en bruin zijn aparte productkleuren, geen synoniemen.
  assert.equal(colorsCompatible('love shaggy lichtbruin', 'karpet love shaggy bruin'), false);
});

test('hasModelNameToken laat zich niet foppen door een generiek materiaalwoord', () => {
  // "Sisal Gold 22" kreeg de prijs van "Sisal vloerkleed Loop grijs 22" omdat
  // beide met "sisal" beginnen; het onderscheidende woord is "gold".
  assert.equal(hasModelNameToken('sisal vloerkleed loop grijs 22 karpi', 'sisal gold 22'), false);
  assert.equal(hasModelNameToken('sisal gold 22 antraciet grijs', 'sisal gold 22'), true);
  assert.equal(hasModelNameToken('vloerkleed sisal gold beige 14 karpi', 'sisal gold 14'), true);
  // Het omgekeerde blijft kloppen: "Loop 22" hoort wél bij die pagina.
  assert.equal(hasModelNameToken('sisal vloerkleed loop grijs 22 karpi', 'loop 22'), true);
  // Bestaat het model alleen uit generieke woorden, dan blijft de oude
  // terugval gelden (anders zou er niets meer te matchen zijn).
  assert.equal(hasModelNameToken('hoogpolig vloerkleed karpi', 'hoogpolig'), true);
});

test('pageMatchesEntry keurt de verkeerde kleurpagina af', () => {
  const entry = m => ({ normModel: normModel(m), shape: 'rechthoek', mustHave: [] });
  assert.equal(pageMatchesEntry('Karpet Love Shaggy beige',
    'https://hetdesignhuys.nl/products/karpet-love-shaggy-beige', entry('Love Shaggy Taupe')), false);
  assert.equal(pageMatchesEntry('Karpet Love Shaggy beige',
    'https://hetdesignhuys.nl/products/karpet-love-shaggy-beige', entry('Love Shaggy Beige')), true);
  assert.equal(pageMatchesEntry('Sisal vloerkleed Loop grijs 22 - Karpi',
    'https://vloerkledenloods.nl/products/sisal-vloerkleed-loop-grijs-22-karpi', entry('Sisal Gold 22')), false);
  assert.equal(pageMatchesEntry('Sisal vloerkleed Loop grijs 22 - Karpi',
    'https://vloerkledenloods.nl/products/sisal-vloerkleed-loop-grijs-22-karpi', entry('Loop 22')), true);
});

test('audit-prices keurt oude rijen af die de huidige guards niet meer halen', () => {
  const { judge } = require('./audit-prices');
  const entry = (m, shape = 'rechthoek') => ({ normModel: normModel(m), mustHave: [], shape });
  const row = { sku: 'X.1', shop: 's', price_str: '€ 100,00', url: 'https://s/p' };

  // Kleurbotsing die vóór de kleurcheck binnenkwam
  assert.equal(judge(row, entry('Love Shaggy Taupe'), { title: 'Karpet Love Shaggy beige', platform: 'shopify' }), 'identity');
  assert.equal(judge(row, entry('Love Shaggy Beige'), { title: 'Karpet Love Shaggy beige', platform: 'shopify' }), null);
  // Dessinbotsing die vóór numbersCompatible binnenkwam
  assert.equal(judge(row, entry('Montgomery 2787'), { title: 'Montgomery 3372 grijs', platform: 'custom' }), 'identity');
  // Kleurnummer blijft leidend: kleur 13 mag de 48-pagina niet krijgen.
  assert.equal(judge(row, entry('Brush Ovale 13', 'ovaal'), { title: 'Brush Ovale 48 - Faded Pink', platform: 'shopify' }), 'identity');
  // Vorm telt alleen bij custom shops: bij Shopify zit de vorm in de
  // variant-titel, dus een ovale entry mag daar niet op een paginatitel
  // zónder vormwoord sneuvelen — bij een custom shop juist wél.
  const zonderVorm = 'Mart Visser vloerkleed Brush ocker brown 69';
  assert.equal(judge(row, entry('Brush 69', 'ovaal'), { title: zonderVorm, platform: 'shopify' }), null);
  assert.equal(judge(row, entry('Brush 69', 'ovaal'), { title: zonderVorm, platform: 'custom' }), 'shape');
  assert.equal(judge(row, entry('Vernon 18', 'rechthoek'), { title: 'Vernon 18 in Organische Vorm', platform: 'custom' }), 'shape');
  // Ontbrekende catalogus/index-rij
  assert.equal(judge(row, null, { title: 'x', platform: 'custom' }), 'unknown-sku');
  assert.equal(judge(row, entry('Gentle 13'), null), 'no-index-row');
});

test('audit-prices weigert --fix als catalogus of index incompleet is', () => {
  const { structuralBrake } = require('./audit-prices');
  const rows = (n, reason, shop = 'a.nl') => Array.from({ length: n }, () => ({ reason, shop }));
  const spread = new Map([['a.nl', 5000], ['b.nl', 4768]]);

  // Normale run: een paar vervallen SKU's mag opgeruimd worden.
  assert.equal(structuralBrake(rows(50, 'unknown-sku'), 9768, spread).refuse, false);
  // Halve PIM-export mislukt: niet de hele voorraad weggooien.
  assert.equal(structuralBrake(rows(4800, 'unknown-sku'), 9768, spread).refuse, true);
  // Eén kapotte crawl (lege index voor die shop) mag niet in het totaal
  // verdrinken: 600 van 5000 bij a.nl is 12%, over alle shops maar 6%. Die shop
  // wordt OVERGESLAGEN, de rest wordt wél opgeruimd — anders blokkeert één
  // stukke shop het opruimen van echte fouten bij alle andere.
  const oneShopBroken = structuralBrake(rows(600, 'no-index-row', 'a.nl'), 9768, spread);
  assert.equal(oneShopBroken.refuse, false);
  assert.deepEqual([...oneShopBroken.skipShops], ['a.nl']);

  // De per-shop-verhouding gaat over de AFKEURINGEN, niet over het aantal
  // rijen — anders is een shop van 12 rijen onbeschermd tegen een mislukte
  // crawl, terwijl één vervallen SKU daar al 8% van de shop is.
  const tiny = new Map([['klein.nl', 12], ['groot.nl', 9756]]);

  // Volledig mislukte crawl bij de kleine shop: overslaan.
  assert.deepEqual([...structuralBrake(rows(12, 'no-index-row', 'klein.nl'), 9768, tiny).skipShops], ['klein.nl']);
  // Gedeeltelijk mislukt (11 van de 12 afkeuringen én 11 van de 12 rijen):
  // ook overslaan. Een rij-drempel alléén liet deze 12 rijen wél verwijderen.
  assert.deepEqual([...structuralBrake(
    [...rows(11, 'no-index-row', 'klein.nl'), ...rows(1, 'identity', 'klein.nl')], 9768, tiny).skipShops], ['klein.nl']);
  // Werkende index met wat ruis: 2 structureel op 20 afkeuringen = 10%, niet
  // boven de limiet, dus gewoon opruimen.
  const tinyNoise = structuralBrake(
    [...rows(2, 'unknown-sku', 'klein.nl'), ...rows(18, 'identity', 'klein.nl')], 9768, tiny);
  assert.equal(tinyNoise.refuse, false);
  assert.deepEqual([...tinyNoise.skipShops], []);

  // ── De normale bedrijfsvoering moet gewoon opgeruimd worden ──────────────
  // Een handvol vervallen producten bij een grote shop is 100% van de
  // afkeuringen maar een verwaarloosbaar deel van de shop. Alleen op de
  // afkeur-verhouding remmen maakte --fix hier een no-op — precies wanneer je
  // hem wél wilt draaien.
  const real = new Map([['karpettenkelder.nl', 4383], ['vloerkledenloods.nl', 2959]]);
  assert.deepEqual([...structuralBrake(rows(5, 'unknown-sku', 'karpettenkelder.nl'), 9768, real).skipShops], []);
  assert.deepEqual([...structuralBrake(rows(1, 'no-index-row', 'karpettenkelder.nl'), 9768, real).skipShops], []);
  // En de echte vondsten ertussen mogen al helemaal niet gesmoord worden.
  const steady = structuralBrake(
    [...rows(5, 'unknown-sku', 'karpettenkelder.nl'), ...rows(14, 'identity', 'karpettenkelder.nl')], 9768, real);
  assert.deepEqual([...steady.skipShops], []);
  // 40 ontbrekende indexrijen + 3 vondsten bij een shop van 2.959 = 1,4% van de
  // shop: nog steeds opruimen, niet de hele shop sparen.
  assert.deepEqual([...structuralBrake(
    [...rows(40, 'no-index-row', 'vloerkledenloods.nl'), ...rows(3, 'identity', 'vloerkledenloods.nl')],
    9768, real).skipShops], []);

  // Echte vondsten tellen NIET mee — die mogen nooit door een limiet worden
  // weggedrukt, hoeveel het er ook zijn.
  assert.equal(structuralBrake(rows(9000, 'identity'), 9768, spread).refuse, false);
  assert.deepEqual([...structuralBrake(rows(9000, 'identity'), 9768, spread).skipShops], []);
  assert.equal(structuralBrake(rows(9000, 'shape'), 9768, spread).refuse, false);
  assert.equal(structuralBrake(rows(9000, 'size'), 9768, spread).refuse, false);
  // Drempel is instelbaar (globaal 49%, per shop 96% — beide onder 99).
  assert.equal(structuralBrake(rows(4800, 'unknown-sku'), 9768, spread, 99).refuse, false);
  // Lege run remt niet.
  assert.equal(structuralBrake([], 0, new Map()).refuse, false);
});

test('audit-prices betrapt een maat-in-de-URL die niet bij de SKU hoort', () => {
  const { judge } = require('./audit-prices');
  const { CUSTOM_SHOPS } = require('./shops');
  const giga = CUSTOM_SHOPS.find(s => s.key === 'gigameubel.nl');
  const entry = { normModel: normModel('Prosper 21 Cyprus White'), mustHave: [], shape: 'rechthoek',
    widthCm: 200, heightCm: 290 };
  const idx = { title: 'Mart Visser Vloerkleed Prosper', platform: 'custom' };

  const ok = { sku: 'X.1', shop: 'gigameubel.nl', price_str: '€ 100,00',
    url: 'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-200x290cm-wit' };
  assert.equal(judge(ok, entry, idx, giga), null);

  // Zelfde product, andere maat in de URL: die prijs hoort niet bij deze SKU.
  const wrong = { ...ok, url: 'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-155x230cm-wit' };
  assert.equal(judge(wrong, entry, idx, giga), 'size');

  // Zonder shopconfig (of zonder maat in de URL) blijft het oordeel ongemoeid.
  assert.equal(judge(wrong, entry, idx, null), null);
});

test('shops zonder dessinnummer eisen positief kleurbewijs (gigameubel)', () => {
  const { hasDiscriminator } = require('./normalize');
  const { CUSTOM_SHOPS } = require('./shops');
  assert.equal(CUSTOM_SHOPS.find(s => s.key === 'gigameubel.nl').requireDiscriminator, true);

  const slug = 'mart visser prosper https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-200x290cm-wit';
  const entry = m => ({ normModel: normModel(m), mustHave: [], shape: 'rechthoek' });
  const url = 'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-200x290cm-wit';
  const title = 'Mart Visser Vloerkleed Prosper kopen? &#9193; Giga Meubel';

  // "Prosper 11" staat wél op deze pagina qua modelnaam, maar noemt geen kleur
  // en de pagina geen dessinnummer: niets bewijst dat dit dezelfde kleur is.
  assert.equal(hasDiscriminator(normModel('Prosper 11'), slug), false);
  assert.equal(pageMatchesEntry(title, url, entry('Prosper 11'), { requireDiscriminator: true }), false);
  // Zonder de vlag blijft het oude, tolerante gedrag gelden.
  assert.equal(pageMatchesEntry(title, url, entry('Prosper 11')), true);
  // Gedeelde kleurnaam is wél bewijs.
  assert.equal(hasDiscriminator(normModel('Prosper 21 Cyprus White'), slug), true);
  assert.equal(pageMatchesEntry(title, url, entry('Prosper 21 Cyprus White'), { requireDiscriminator: true }), true);
  // Een gedeeld dessinnummer ook.
  assert.equal(hasDiscriminator(normModel('Aspen 7270'), 'karpet aspen 7270 beige'), true);
});

test('de PIM-kleur uit de catalogus beslist mee over de kleurvariant', () => {
  const { hasDiscriminator } = require('./normalize');
  // "Oasis 11" draagt geen kleurwoord in de naam; de concurrent noemt alleen de
  // kleur. Met de Kleuren-kolom uit het PIM is de koppeling wél te beslissen.
  const witPage = 'mart visser oasis https://www.gigameubel.nl/mart-visser-vloerkleed-oasis-200x290cm-wit';
  assert.equal(hasDiscriminator('oasis 11', witPage), false);
  assert.equal(hasDiscriminator('oasis 11', witPage, 'Wit'), true);
  assert.equal(hasDiscriminator('oasis 15', witPage, 'Beige'), false);

  const entry = (m, colour) => ({ normModel: normModel(m), mustHave: [], shape: 'rechthoek', colour });
  const url = 'https://www.gigameubel.nl/mart-visser-vloerkleed-oasis-200x290cm-wit';
  const title = 'Mart Visser Vloerkleed Oasis kopen? &#9193; Giga Meubel';
  assert.equal(pageMatchesEntry(title, url, entry('Oasis 11', 'Wit'), { requireDiscriminator: true }), true);
  // Beige kleed op een witte pagina: nu aantoonbaar fout i.p.v. onbeslisbaar.
  assert.equal(pageMatchesEntry(title, url, entry('Oasis 15', 'Beige'), { requireDiscriminator: true }), false);

  // De PIM-kleur mag NIET als tegenspraak gelden: het is een grove categorie,
  // geen marketingnaam. "Oasis 15" staat in het PIM als Beige terwijl de shop
  // hem "Oasis cloud grey 15" noemt — zelfde dessinnummer, terechte koppeling.
  // Dit meetellen in colorsCompatible keurde vier goede koppelingen af.
  const cloudGrey = { normModel: normModel('Oasis 15'), mustHave: [], shape: 'rechthoek', colour: 'Beige' };
  assert.equal(pageMatchesEntry(
    'Mart Visser vloerkleed Oasis cloud grey 15',
    'https://vloerkledenloods.nl/products/mart-visser-vloerkleed-oasis-cloud-grey-15',
    cloudGrey
  ), true);
});

test('loadCatalog leest de optionele Kleuren-kolom', () => {
  const csv = [
    'KP1.1,Mart Visser,Oasis 11,200 cm x 290 cm,599,Wit',
    'KP2.1,Mart Visser,Oasis 15,200 cm x 290 cm,599',   // oude CSV zonder kolom
  ].join('\n');
  const tmp = path.join(os.tmpdir(), `catalog-colour-test-${process.pid}.csv`);
  fs.writeFileSync(tmp, csv);
  try {
    const catalog = loadCatalog(tmp);
    assert.equal(catalog.bySku.get('KP1.1').colour, 'Wit');
    assert.equal(catalog.bySku.get('KP2.1').colour, '');
  } finally {
    fs.unlinkSync(tmp);
  }
});

test('detectShape herkent een vormwoord dat tegen een cijfer plakt', () => {
  // WooCommerce-varianten heten "200x290ovaal": tussen cijfer en letter ligt
  // geen \b, dus die golden als rechthoek. Beide varianten parseren als
  // 200x290, dus de ovaalprijs overschreef stilletjes de rechthoekprijs —
  // grootinvloeren.nl gaf de rechthoekige Anaheim 3243 zo € 499 i.p.v. € 480.
  assert.strictEqual(detectShape('200x290ovaal'), 'ovaal');
  assert.strictEqual(detectShape('160x230ovaal'), 'ovaal');
  assert.strictEqual(detectShape('200rond-2'), 'rond');
  assert.strictEqual(detectShape('{"attribute_pa_maat":"200x290ovaal"}'), 'ovaal');

  // En geen vals alarm op woorden die er toevallig mee beginnen.
  assert.strictEqual(detectShape('200x290-2'), null);
  assert.strictEqual(detectShape('rondo 12'), null);
  assert.strictEqual(detectShape('Rotonda 5'), null);
});

test('indexUrls leest de slug ook uit een URL met een sluitende slash', () => {
  // Sitemaps schrijven product-URL's vaak mét sluitende slash. Met
  // split('/').pop() is de slug dan leeg en matcht er per definitie geen enkel
  // model — vivaldixl.nl indexeerde zo nul van zijn 1.001 URL's, zonder fout.
  const slugOf = (url) => url.split('?')[0].split('#')[0].split('/').filter(Boolean).pop()?.split('.')[0] ?? '';

  assert.strictEqual(slugOf('https://x.nl/winkel/vernon-warm-olive-160-x-230-cm/'), 'vernon-warm-olive-160-x-230-cm');
  assert.strictEqual(slugOf('https://x.nl/winkel/vernon-warm-olive-160-x-230-cm'), 'vernon-warm-olive-160-x-230-cm');
  assert.strictEqual(slugOf('https://x.nl/p/kleed-12/?variant=3'), 'kleed-12');
  assert.strictEqual(slugOf('https://x.nl/p/kleed-12.html'), 'kleed-12');
});

test('listPageUrl hangt het paginanummer correct aan een overzichts-URL', () => {
  const { listPageUrl } = require('./indexers/sitemap.js');

  assert.strictEqual(listPageUrl('https://x.nl/karpetten.html', 1), 'https://x.nl/karpetten.html');
  assert.strictEqual(listPageUrl('https://x.nl/karpetten.html', 3), 'https://x.nl/karpetten.html?p=3');

  // Een overzichts-URL die zelf al een query draagt (zoals de productsitemap
  // van vloerkledenvoordelig) mag geen tweede '?' krijgen.
  assert.strictEqual(listPageUrl('https://x.nl/lijst?type=products', 2), 'https://x.nl/lijst?type=products&p=2');
  assert.strictEqual(listPageUrl('https://x.nl/lijst', 2, 'page'), 'https://x.nl/lijst?page=2');
});

test('vloerkledenspecialist leest ook de diameter-prijs van een rond kleed', () => {
  // Sinds november 2026 retired (alleen De Munk); de prijsuitlezing blijft
  // bewaard voor als het merk terugkomt.
  const { RETIRED_SHOPS } = require('./shops.js');
  const shop = RETIRED_SHOPS.find((s) => s.key === 'vloerkledenspecialist.nl' && s.getPrijs);

  // Hun size-select schrijft rechthoeken als "2.00 x 3.00|1439" en ronde
  // kleden als diameter met een Ø. Alleen de eerste vorm kennen betekende dat
  // elk rond kleed daar n.v.t. bleef, terwijl de pagina keurig geïndexeerd was.
  const html = '<option value="2.00 x 3.00|1439"></option><option value="2.00 Ø|1375"></option><option value="2.40 Ø|1979"></option>';

  assert.strictEqual(shop.getPrijs(html, 200, 200, 'rond'), '€ 1.375,00');
  assert.strictEqual(shop.getPrijs(html, 240, 240, 'rond'), '€ 1.979,00');
  assert.strictEqual(shop.getPrijs(html, 200, 300, 'rechthoek'), '€ 1.439,00');

  // Een maat die de winkel niet voert blijft leeg; nooit terugvallen op een
  // andere maat of een andere vorm.
  assert.strictEqual(shop.getPrijs(html, 200, 290, 'rechthoek'), null);
  assert.strictEqual(shop.getPrijs(html, 300, 300, 'rond'), null);
});

test('sizeMatches accepteert een maat-alias alleen als de exacte maat ontbreekt', () => {
  const entry = { widthCm: 80, heightCm: 160 };
  const aliases = [{ from: [80, 160], to: [80, 150] }];

  // Winkel voert 80x150 (hun XS) maar niet onze 80x160: dan is het dezelfde.
  const zonderExact = new Set(['80x150', '130x190', '160x230']);
  assert.strictEqual(sizeMatches(entry, { widthCm: 80, heightCm: 150 }, zonderExact, aliases), true);

  // Voert de winkel onze maat wél, dan is díe de juiste en mag de alias niet
  // een tweede koppeling maken.
  const metExact = new Set(['80x150', '80x160']);
  assert.strictEqual(sizeMatches(entry, { widthCm: 80, heightCm: 150 }, metExact, aliases), false);
  assert.strictEqual(sizeMatches(entry, { widthCm: 80, heightCm: 160 }, metExact, aliases), true);

  // Zonder alias verandert er niets: alleen exact telt.
  assert.strictEqual(sizeMatches(entry, { widthCm: 80, heightCm: 150 }, zonderExact, []), false);
  assert.strictEqual(sizeMatches({ widthCm: 250, heightCm: 250 }, { widthCm: 240, heightCm: 260 }, new Set(), aliases), false);
});

test('filterByKeywords zonder trefwoorden filtert niet in plaats van alles weg te gooien', () => {
  const { filterByKeywords } = require('./indexers/sitemap.js');
  const urls = ['https://x.nl/a-de-munk-kleed/', 'https://x.nl/nuovo-arbitro-vloerkleed/'];

  assert.deepStrictEqual(filterByKeywords(urls, ['de-munk']), [urls[0]]);

  // Een winkel zonder brandKeys indexeerde hiervoor stilzwijgend nul URL's.
  assert.deepStrictEqual(filterByKeywords(urls, []), urls);
  assert.deepStrictEqual(filterByKeywords(urls, undefined), urls);
});

test('floorpassion leest ook de prijs van een rond kleed', () => {
  const { CUSTOM_SHOPS } = require('./shops.js');
  const shop = CUSTOM_SHOPS.find((s) => s.key === 'floorpassion.nl');

  // Hun maatopties heten "Afmeting: 200x290 cm" voor rechthoeken én ovalen,
  // maar "Afmeting: 200 cm rond" voor ronde kleden. Alleen de eerste vorm
  // kennen liet elk rond kleed daar prijsloos, terwijl de pagina bestaat.
  const html = '<option value="1" data-price="399.00">Afmeting: 200x290 cm — €399,00</option>'
    + '<option value="2" data-price="415.00">Afmeting: 200 cm rond — €415,00</option>';

  assert.strictEqual(shop.getPrijs(html, 200, 200, 'rond'), '€ 415,00');
  assert.strictEqual(shop.getPrijs(html, 200, 290, 'rechthoek'), '€ 399,00');
  assert.strictEqual(shop.getPrijs(html, 200, 290, 'ovaal'), '€ 399,00');

  // Een maat die er niet staat blijft leeg.
  assert.strictEqual(shop.getPrijs(html, 300, 300, 'rond'), null);
});

test('productShape: een titel met meerdere vormen maakt de kale variant rechthoekig', () => {
  // youlikeitwonen.nl: één product met rechthoekige én ronde varianten.
  // detectShape zou 'rond' zeggen en dan telde elke kale "200x290 cm" als rond.
  assert.strictEqual(productShape('Vloerkleed Spectrum 3333 Rechthoekig & Rond', 'vloerkleed-spectrum-3333-rechthoekig'), 'rechthoek');
  assert.strictEqual(productShape('Vloerkleed Rechthoekig Amado 6474'), 'rechthoek');

  // Twee vormen zonder rechthoek: een kale maat is niet te plaatsen.
  assert.strictEqual(productShape('Vloerkleed Anaheim 3434 Rond Of Ovaal', 'vloerkleed-rond-of-ovaal-anaheim-3434'), null);

  // Eén vorm, of geen: zoals detectShape, met rechthoek als standaard.
  assert.strictEqual(productShape('Diamante 01 Oval', 'diamante-01-oval'), 'ovaal');
  assert.strictEqual(productShape('Vloerkleed Rond Bouquet Grijs'), 'rond');
  assert.strictEqual(productShape('Cisco 63', 'karpi-cisco-63'), 'rechthoek');
});

test('parseSize leest de slugvorm "160-x-230" van WooCommerce-attributen', () => {
  // caltabellotta.nl: "attribute_pa_maat":"160-x-230" naast "200x290"
  assert.deepEqual(parseSize('{"attribute_pa_maat":"160-x-230"}'), { widthCm: 160, heightCm: 230 });
  assert.deepEqual(parseSize('200-x-290-cm'), { widthCm: 200, heightCm: 290 });
  assert.deepEqual(parseSize('Rechthoek / 160 x 230 cm'), { widthCm: 160, heightCm: 230 });
});

test('numbersCompatible eist ons dessinnummer, niet zomaar een gedeeld nummer', () => {
  // dfmwonen.nl: beide delen de collectiecode 300
  assert.equal(numbersCompatible('kades 4354 300', 'kades kleur 4309 300 vloerkleed-kades-4309-300'), false);
  assert.equal(numbersCompatible('kades 4309 300', 'kades kleur 4309 300 vloerkleed-kades-4309-300'), true);
  // Het collectienummer mag ontbreken zolang het dessinnummer er is
  assert.equal(numbersCompatible('kades 4309 300', 'kades 4309'), true);
});

test('een basismodel koppelt niet aan de pagina van zijn uitgebreide naamgenoot (mustNotHave)', () => {
  const csv = [
    'ERG0415.2,Eurogros,Kapiti 172,170 cm x 230 cm,879',
    'ERG0427.2,Eurogros,Kapiti Black 172,170 cm x 230 cm,979',
    'DMC00555.2,De Munk,Dakhla 1,170 cm x 240 cm,999',
    'DMC00556.2,De Munk,Dakhla Hol 1,170 cm x 240 cm,1099',
  ].join('\n');
  const tmp = path.join(os.tmpdir(), `catalog-mustnothave-test-${process.pid}.csv`);
  fs.writeFileSync(tmp, csv);
  try {
    const catalog = loadCatalog(tmp);
    const kapiti = catalog.bySku.get('ERG0415.2');
    const black  = catalog.bySku.get('ERG0427.2');
    assert.deepEqual(kapiti.mustNotHave, ['black']);
    assert.deepEqual(black.mustNotHave, []);

    // hetdesignhuys / dfmwonen: de Black-pagina hoort bij Kapiti Black, niet bij Kapiti
    const blackPage = 'Karpet Kapiti Black 172';
    assert.equal(pageMatchesEntry(blackPage, 'https://x.nl/kapiti-black-172', kapiti), false);
    assert.equal(pageMatchesEntry(blackPage, 'https://x.nl/kapiti-black-172', black), true);
    assert.equal(pageMatchesEntry('Karpet Kapiti 172', 'https://x.nl/kapiti-172', kapiti), true);

    assert.equal(pageMatchesEntry('Dakhla Hol 1 Ivory', 'https://x.nl/dakhla-hol-1-ivory', catalog.bySku.get('DMC00555.2')), false);

    // Los woord: "blackpool" is geen "black"
    assert.equal(pageMatchesEntry('Kapiti 172 Blackpool', 'https://x.nl/kapiti-172', kapiti), true);
  } finally {
    fs.unlinkSync(tmp);
  }
});

test('WooCommerce: kleur van de variatie, of anders de aangeboden kleuren', () => {
  const { variantColour, offeredColours, colourIdentity } = require('./indexers/woocommerce.js');

  assert.equal(variantColour({ attributes: { attribute_pa_kleur: 'wolf-grey-23', attribute_formaat: '200x290 cm' } }), 'wolf grey 23');
  // kledenwereld.nl: lege kleur = één prijs voor elke kleur
  assert.equal(variantColour({ attributes: { attribute_kleur: '', attribute_formaat: '200x290 cm' } }), '');

  const prosper = { attributes: [
    { name: 'Formaat', has_variations: true, terms: [{ name: '200x290 cm' }] },
    { name: 'Kleur', has_variations: true, terms: [{ name: 'Cyprus White 21' }, { name: 'Wolf Grey 23' }] },
  ] };
  const offered = offeredColours(prosper);
  assert.equal(offered, 'cyprus white 21 wolf grey 23');
  assert.equal(colourIdentity({ attributes: { attribute_kleur: '', attribute_formaat: '200x290 cm' } }, offered), offered);

  // grootinvloeren.nl: Kleur is daar een eigenschap, geen keuze. Die telt niet,
  // en een product dat niet op kleur varieert krijgt geen kleurtekst.
  const loveShaggy = { attributes: [
    { name: 'Afmeting', has_variations: true, terms: [{ name: '160x230' }] },
    { name: 'Kleur', has_variations: false, terms: [{ name: 'Bruin' }, { name: 'Taupe' }] },
  ] };
  assert.equal(offeredColours(loveShaggy), '');
  assert.equal(colourIdentity({ attributes: { attribute_pa_afmeting: '160x230-2' } }, offeredColours(loveShaggy)), '');

  // Een kleur die de winkel voert koppelt; een kleur die hij niet voert niet
  assert.equal(numbersCompatible('prosper 23 wolf grey', 'prosper ' + offered), true);
  assert.equal(numbersCompatible('prosper 69 vintage copper', 'prosper ' + offered), false);
});

test('zonder dessinnummer bij de concurrent moet een onderscheidend woord kloppen', () => {
  // karpetwereld.nl: één pagina per Mart Visser-kleur, zonder nummer
  const tmp = path.join(os.tmpdir(), `catalog-nonumber-test-${process.pid}.csv`);
  fs.writeFileSync(tmp, [
    'KP00190.2,Mart Visser|Karpi,Prosper 21 - Cyprus White,200 cm x 290 cm,549',
    'KP00191.2,Mart Visser|Karpi,Prosper 23 - Wolf Grey,200 cm x 290 cm,549',
    'KP00192.2,Mart Visser|Karpi,Prosper 24 - Grey Light,200 cm x 290 cm,549',
    'KP00195.2,Mart Visser|Karpi,Prosper 37 - Indigo Grey,200 cm x 290 cm,549',
    'KP00197.2,Mart Visser|Karpi,Prosper 63 - Custard Warmth,200 cm x 290 cm,579',
    'KP00198.2,Mart Visser|Karpi,Prosper 64 - Grey Custard,200 cm x 290 cm,579',
    'KP00199.2,Mart Visser|Karpi,Prosper 65 - Copper,200 cm x 290 cm,579',
    'KP00200.2,Mart Visser|Karpi,Prosper 69 - Vintage Copper,200 cm x 290 cm,579',
  ].join('\n'));
  try {
    const catalog = loadCatalog(tmp);
    const page = (slug) => (sku) => pageMatchesEntry('Mart Visser Prosper', `https://karpetwereld.nl/product/${slug}/`, catalog.bySku.get(sku));

    const wolfGrey = page('vloerkleed-prosper-wolf-grey-mart-visser');
    assert.equal(wolfGrey('KP00191.2'), true);
    assert.equal(wolfGrey('KP00195.2'), false);  // Indigo Grey
    assert.equal(wolfGrey('KP00192.2'), false);  // Grey Light
    assert.equal(wolfGrey('KP00198.2'), false);  // Grey Custard: geen eigen woord, dus alles nodig

    const vintageCopper = page('vloerkleed-prosper-vintage-copper-mart-visser');
    assert.equal(vintageCopper('KP00200.2'), true);
    assert.equal(vintageCopper('KP00199.2'), false);  // Copper ≠ Vintage Copper
    assert.deepEqual(catalog.bySku.get('KP00199.2').mustNotHaveWithoutNumber, ['vintage']);

    assert.equal(page('vloerkleed-prosper-custard-warmth-mart-visser')('KP00197.2'), true);

    // Wij voeren geen Turquoise Blue, dus "blue" onderscheidt onze Powder Blue
    // binnen óns assortiment. De concurrent noemt echter "turquise": tegenspraak.
    const { modelIdentityMatches, identityOptionsFor } = require('./normalize');
    fs.appendFileSync(tmp, '\nKP00271.2,Mart Visser|Karpi,Prosper 31 - Powder Blue,200 cm x 290 cm,549');
    const powderBlue = loadCatalog(tmp).bySku.get('KP00271.2');
    const turquise = 'prosper turquise blue https://karpetwereld.nl/product/vloerkleed-prosper-turquise-blue-mart-visser/';
    assert.equal(modelIdentityMatches(powderBlue.normModel, turquise, [], { ...identityOptionsFor(powderBlue), competitorModel: 'prosper turquise blue' }), false);
    const cyprus = loadCatalog(tmp).bySku.get('KP00190.2');
    assert.equal(modelIdentityMatches(cyprus.normModel, 'prosper cyprus white https://karpetwereld.nl/x/', [], { ...identityOptionsFor(cyprus), competitorModel: 'prosper cyprus white' }), true);
    // "vintage" is een stijlwoord, geen tegenspraak (Cendre 58 Forest ← "Cendre Vintage Forest")
    fs.appendFileSync(tmp, '\nKP0083.2,Mart Visser|Karpi,Cendre 58 - Forest,200 cm x 290 cm,649');
    const forest = loadCatalog(tmp).bySku.get('KP0083.2');
    assert.equal(modelIdentityMatches(forest.normModel, 'cendre vintage forest https://karpetwereld.nl/x/', [], { ...identityOptionsFor(forest), competitorModel: 'cendre vintage forest' }), true);

    // Een kleur bij een model zonder kleur in de naam is geen tegenspraak
    // (mooierthuis: "Derbe 72220 Rood"; vijfcijferige nummers tellen niet als dessin)
    fs.appendFileSync(tmp, '\nERG0137.2,Eurogros,Derbe 72220-300,140 cm x 200 cm,759\nERG0138.2,Eurogros,Derbe-72201-901,140 cm x 200 cm,759');
    const derbe = loadCatalog(tmp).bySku.get('ERG0137.2');
    assert.equal(modelIdentityMatches(derbe.normModel, 'derbe 72220 rood https://www.mooierthuis.nl/products/eurogros-derbe-72220', [], { ...identityOptionsFor(derbe), competitorModel: 'derbe 72220 rood' }), true);

    // gigameubel: "wit" is genoeg voor Cyprus White, want geen andere Prosper is wit
    assert.equal(pageMatchesEntry('Mart Visser Vloerkleed Prosper', 'https://www.gigameubel.nl/mart-visser-vloerkleed-prosper-200x290cm-wit', catalog.bySku.get('KP00190.2')), true);

    // Staat er wél een nummer, dan beslist dat en niet de woorden
    assert.equal(pageMatchesEntry('Prosper 37 blauwgrijs', 'https://x.nl/prosper-37', catalog.bySku.get('KP00195.2')), true);
  } finally {
    fs.unlinkSync(tmp);
  }
});

test('woonwebwinkel: prijs = basis + toeslag of korting van de maatoptie', () => {
  const { CUSTOM_SHOPS } = require('./shops');
  const shop = CUSTOM_SHOPS.find(s => s.key === 'woonwebwinkel.com');
  const option = (name, amount) => ({ prices: { finalPrice: { amount } }, type: 'fixed', name });
  const config = { 414: {
    2645: option('065x130cm', -260),
    2650: option('160x230cm', 0),
    2652: option('200x290cm', 210),
    2656: option('200x200 cm vierkant', 36),
    2659: option('200cm rond', 60),
    8211: option('200x290cm ovaal', 236),
  } };
  const html = '<meta property="product:price:amount" content="349"/>'
    + `<script>{"priceOptions": {"optionConfig": ${JSON.stringify(config)}, "controlContainer": ".field"}}</script>`;

  assert.strictEqual(shop.getPrijs(html, 160, 230, 'rechthoek'), '€ 349,00');
  assert.strictEqual(shop.getPrijs(html, 200, 290, 'rechthoek'), '€ 559,00');
  assert.strictEqual(shop.getPrijs(html, 65, 130, 'rechthoek'), '€ 89,00');   // negatieve optie
  assert.strictEqual(shop.getPrijs(html, 200, 290, 'ovaal'), '€ 585,00');
  assert.strictEqual(shop.getPrijs(html, 200, 200, 'rond'), '€ 409,00');
  assert.strictEqual(shop.getPrijs(html, 200, 200, 'rechthoek'), '€ 385,00'); // vierkant
  assert.strictEqual(shop.getPrijs(html, 170, 240, 'rechthoek'), null);

  // Anaheim 4248 schrijft "200 rond" zonder "cm", en alle vormen staan op één
  // pagina: de titelcheck mag dan niet op de vorm van de pagina afkeuren.
  const anaheim = '<meta property="product:price:amount" content="329"/>'
    + `<script>{"optionConfig": ${JSON.stringify({ 1: { 1: option('200 rond', 50), 2: option('160x230 ovaal', 20) } })}, "x": 1}</script>`;
  assert.strictEqual(shop.getPrijs(anaheim, 200, 200, 'rond'), '€ 379,00');
  assert.strictEqual(shop.getPrijs(anaheim, 160, 230, 'ovaal'), '€ 349,00');
  assert.equal(shop.mixedShapes, true);
  const ovaal = { normModel: 'anaheim 4248', mustHave: [], shape: 'ovaal' };
  const title = 'modern gebloemd vloerkleed Anaheim 4248 met hoog-laag structuur';
  assert.equal(pageMatchesEntry(title, 'https://woonwebwinkel.com/anaheim-4248.html', ovaal), false);
  assert.equal(pageMatchesEntry(title, 'https://woonwebwinkel.com/anaheim-4248.html', ovaal, { anyShape: true }), true);
});

test('onlineslaapcomfort: kleden-URL, maat, merk en vertaalde collectienamen', () => {
  const { CUSTOM_SHOPS, RETIRED_SHOPS } = require('./shops');
  const { applyWordAliases } = require('./normalize');
  const shop = [...CUSTOM_SHOPS, ...RETIRED_SHOPS].find(s => s.key === 'onlineslaapcomfort.nl');
  const u = slug => `https://www.onlineslaapcomfort.nl/${slug}`;

  assert.equal(shop.urlFilter.test(u('dekbed-wassen')), false);
  assert.deepEqual(shop.sizeFromUrl(u('anaheim-3243-200x290-ovaal-5414452131048')), { widthCm: 200, heightCm: 290 });
  assert.deepEqual(shop.sizeFromUrl(u('antiek-8703-170-x-240-cm-5420073322123')), { widthCm: 170, heightCm: 240 });
  assert.deepEqual(shop.sizeFromUrl(u('malta-6969-240rond-5414452012545')), { widthCm: 240, heightCm: 240 });
  assert.deepEqual(shop.sizeFromUrl(u('twilight-2211-200-rond-5414452555165')), { widthCm: 200, heightCm: 200 });
  assert.equal(shop.detectBrand(u('antiek-8703-170-x-240-cm-5420073322123')), 'Louis De Poortere');
  assert.equal(shop.detectBrand(u('kapiti-zwart-175-200x300-304879')), 'Eurogros');

  assert.equal(applyWordAliases('vervagende wereld 8261 200x280', shop.slugAliases), 'fading world 8261 200x280');
  assert.equal(applyWordAliases('antiek 8720', shop.slugAliases), 'antiquarian 8720');
  // Alleen hele woorden
  assert.equal(applyWordAliases('antieke stoel', shop.slugAliases), 'antieke stoel');
});

test('mustHave en mustNotHave kennen kleuren in een andere taal (zwart = black)', () => {
  // onlineslaapcomfort: "kapiti-zwart-175" is Kapiti Black
  assert.equal(containsAllTokens('kapiti zwart 175', ['black']), true);
  const { containsNoWords } = require('./normalize');
  assert.equal(containsNoWords('kapiti zwart 175', ['black']), false);
  assert.equal(containsNoWords('kapiti 175', ['black']), true);
});

test('fetch-prices kiest bij één pagina per maat de URL met de juiste maat', () => {
  const { urlFitsEntry } = require('./fetch-prices');
  const { CUSTOM_SHOPS, RETIRED_SHOPS } = require('./shops');
  const shop = [...CUSTOM_SHOPS, ...RETIRED_SHOPS].find(s => s.key === 'onlineslaapcomfort.nl');
  const entry = { widthCm: 200, heightCm: 290, shape: 'rechthoek' };
  assert.equal(urlFitsEntry('https://www.onlineslaapcomfort.nl/anaheim-3243-160x230-5414452088045', entry, shop), false);
  assert.equal(urlFitsEntry('https://www.onlineslaapcomfort.nl/anaheim-3243-200x290-5414452088052', entry, shop), true);
  assert.equal(urlFitsEntry('https://www.onlineslaapcomfort.nl/anaheim-3243-200x290-ovaal-5414452131048', entry, shop), false);
  // Winkels zonder maat in de URL: elke URL van het model is goed
  assert.equal(urlFitsEntry('https://x.nl/twilight', entry, { fromUrl: false }), true);
});

test('WooCommerce: entities in namen en prijzen van simple producten', () => {
  const { decodeEntities, storeApiPrice } = require('./indexers/woocommerce.js');
  // joldersma-wonen: "&#8216;Milano&#8217;" werd "8216 milano 8217", en 8216
  // telde dan als dessinnummer
  assert.equal(normModel(decodeEntities('Vloerkleed &#8216;Milano&#8217;')), 'vloerkleed milano');
  // maxwonen: één product per maat, maat in de naam
  assert.deepEqual(parseSize(decodeEntities('Vloerkleed Galaxy 10 Beige 140&#215;200 cm')), { widthCm: 140, heightCm: 200 });
  assert.equal(storeApiPrice({ prices: { price: '78900', currency_minor_unit: 2 } }), 789);
  assert.equal(storeApiPrice({ prices: { price: '0', currency_minor_unit: 2 } }), null);

  // joldersma: maat alleen als eigenschap; bij meerdere maten voor één prijs niets
  const { singleSizeAttribute } = require('./indexers/woocommerce.js');
  assert.deepEqual(singleSizeAttribute({ attributes: [{ name: 'Afmetingen', terms: [{ name: '200X290 cm' }] }] }), { widthCm: 200, heightCm: 290 });
  assert.equal(singleSizeAttribute({ attributes: [{ name: 'Afmetingen', terms: [{ name: '155 x 230 cm' }, { name: '200 x 290 cm' }] }] }), null);
  assert.equal(singleSizeAttribute({ attributes: [] }), null);
});

test('WooCommerce: doorbladeren bekijkt alleen kleden', () => {
  const { looksLikeRug } = require('./indexers/woocommerce.js');
  assert.equal(looksLikeRug({ name: 'Salontafel Maya Ray niervormig', categories: [{ name: 'Salontafels' }] }), false);
  assert.equal(looksLikeRug({ name: 'Vloerkleed Galaxy 10 Beige 200&#215;290 cm', categories: [] }), true);
  assert.equal(looksLikeRug({ name: 'Royce 63', categories: [{ name: 'Vloerkleden' }] }), true);
  // maxwonen: kleed zonder "vloerkleed", wel met ons merk in de categorie
  assert.equal(looksLikeRug({ name: 'Acryl 7274', categories: [{ name: 'Uncategorized Eurogros' }] }, ['Eurogros', 'Karpi']), true);
  assert.equal(looksLikeRug({ name: 'Acryl 7274', categories: [{ name: 'Uncategorized Eurogros' }] }), false);
});

test('vloerkledenvoordelig: actuele catalogus, LDP en prijs uit de maatkeuzelijst', () => {
  const { CUSTOM_SHOPS } = require('./shops');
  const { applyWordAliases } = require('./normalize');
  const shop = CUSTOM_SHOPS.find(s => s.key === 'vloerkledenvoordelig.nl');

  // Geen verouderde sitemap meer, maar het "toon alles"-overzicht
  assert.equal(shop.sitemapUrl, undefined);
  assert.match(shop.listUrl, /showall=true/);
  const link = '/vloerkleden/alle-soorten/louis-de-poortere-fading-world-babylon-8545-alhambra-80x150_615923.html';
  assert.equal(`href="${link}?returnurl=%2f"`.match(shop.linkRe)[0], link);

  assert.equal(shop.detectBrand(link), 'Louis De Poortere');
  assert.equal(shop.detectBrand('/vloerkleden/alle-soorten/karpi-babylon-12-120x180_724852.html'), 'Karpi');
  // Sinds november 2026 voeren wij Brinker zelf (was: null, merk niet van ons)
  assert.equal(shop.detectBrand('/vloerkleden/alle-soorten/brinker-carpets-feel-good-200x290_1.html'), 'Brinker');
  assert.equal(shop.detectBrand('/vloerkleden/alle-soorten/desso-x-200x290_1.html'), null);

  // Alle maten staan op elke pagina; de maat in de URL is alleen de voorselectie
  const html = `<select name="ctl00$Layout$ddlFormats">
		<option selected="selected" value="615923">80 x 150 (€ 170,10)</option>
		<option value="615924">140 x 200 (€ 395,10)</option>
		<option value="615927">230 x 330 (€ 1079,10)</option>
	</select>`;
  assert.equal(shop.getPrijs(html, 80, 150), '€ 170,10');
  assert.equal(shop.getPrijs(html, 140, 200), '€ 395,10');
  assert.equal(shop.getPrijs(html, 230, 330), '€ 1.079,10');
  assert.equal(shop.getPrijs(html, 200, 290), null);
  assert.equal(shop.getPrijs(html, 140, 200, 'rond'), null);

  // "medaillon" in hun slugs
  const slug = applyWordAliases('louis de poortere fading world medaillon pink flash 8261 80x150 397999', shop.slugAliases);
  const entry = { normModel: 'fading world medallion 8261', mustHave: [], shape: 'rechthoek' };
  assert.equal(pageMatchesEntry('Louis De Poortere Fading World Medaillon Pink Flash 8261 80x150', slug, entry), true);
  assert.equal(pageMatchesEntry(slug, slug, { ...entry, normModel: 'fading world medallion 8254' }), false);
});

test('caltabellotta: Medallion-kleurnaam wordt het dessinnummer uit ons PIM', () => {
  const { WOOCOMMERCE_SHOPS } = require('./shops');
  const { applyWordAliases, modelIdentityMatches } = require('./normalize');
  const { slugAliases } = WOOCOMMERCE_SHOPS.find(s => s.key === 'caltabellotta.nl');
  const alias = name => normModel(applyWordAliases(name, slugAliases));

  assert.equal(alias('Vloerkleed Medallion Pink Flash'), 'vloerkleed fading world medallion 8261');
  // "jade oyster" is een ander kleed dan "jade"
  assert.equal(alias('Vloerkleed Medallion Jade Oyster'), 'vloerkleed fading world medallion 8259');
  assert.equal(alias('Vloerkleed Medallion Jade'), 'vloerkleed fading world medallion 8258');
  // hun spelfouten
  assert.equal(alias('Vloerkleed Medallion Greyjeans'), 'vloerkleed fading world medallion 9065');
  assert.equal(alias('Vloerkleed Medallion Grey Forsest'), 'vloerkleed fading world medallion 9066');
  assert.equal(alias('Vloerkleed Medallion Salt Pepper'), 'vloerkleed fading world medallion 8383');
  // in de permalink net zo
  assert.equal(applyWordAliases('https://www.caltabellotta.nl/vloerkleed-medallion-stone/', slugAliases),
    'https://www.caltabellotta.nl/vloerkleed-fading world medallion 9148/');
  // Alleen in combinatie met "medallion": een gewoon stenen kleed blijft wat het is
  assert.equal(alias('Vloerkleed Royce 63 Stone'), 'vloerkleed royce 63 stone');
  assert.equal(alias('Set Medallion op Doorleefd Hout'), 'set medallion op doorleefd hout');

  const text = alias('Vloerkleed Medallion Jade Oyster');
  assert.equal(modelIdentityMatches('fading world medallion 8259', text, []), true);
  assert.equal(modelIdentityMatches('fading world medallion 8258', text, []), false);
});

test('fetch-prices kiest bij twee kandidaten het kleed zonder onverklaard naamwoord', () => {
  const { extraNameWords } = require('./fetch-prices');
  const entry = { normBrand: 'karpi', normModel: 'rousseau 36' };
  const hotel = { title: 'karpi-hotel-rousseau-36-160x230_727156' };
  const plain = { title: 'karpi-rousseau-36-160x230_729432' };
  assert.equal(extraNameWords(plain, entry), 0);
  assert.equal(extraNameWords(hotel, entry), 1);
  assert.deepEqual([hotel, plain].sort((a, b) => extraNameWords(a, entry) - extraNameWords(b, entry)), [plain, hotel]);
  // Merk en maat tellen niet mee
  assert.equal(extraNameWords({ title: 'louis-de-poortere-fading-world-babylon-8545-80x150_615923' },
    { normBrand: 'louis de poortere', normModel: 'fading world babylon 8545' }), 0);
});

test('Brinker: "Brinker Carpets" is hetzelfde merk als ons "Brinker"', () => {
  const { normBrand } = require('./normalize');
  assert.equal(normBrand('Brinker Carpets'), 'brinker');
  assert.equal(normBrand('Brinker'), 'brinker');
});

test('Brinker: "Vierkant" is een rechthoek, de 200x200 hoort bij het basismodel', () => {
  assert.equal(normModel('Atrium White Warp 1001 Vierkant'), normModel('Atrium White Warp 1001'));
  assert.equal(detectShape('Atrium White Warp 1001 Vierkant', '200 cm x 200 cm'), null);
  // "Square" is bij Brinker een dessinnaam, geen vorm
  assert.equal(normModel('Lumora Square 600'), 'lumora square 600');
});

test('Brinker: Black/White/Sisal Warp zijn verschillende kleden', () => {
  const { warpCompatible, modelIdentityMatches } = require('./normalize');
  assert.equal(warpCompatible('rustica white warp 125', 'brinker rustica sisal warp 125'), false);
  assert.equal(warpCompatible('rustica sisal warp 125', 'rustica-sisal-warp-125-200x290'), true);
  assert.equal(warpCompatible('atrium black warp 1001', 'Atrium Zwart Warp 1001'), true);
  // Noemt de concurrent geen ketting, dan geen oordeel
  assert.equal(warpCompatible('atrium white warp 1001', 'brinker atrium 1001'), true);
  assert.equal(modelIdentityMatches('rustica white warp 125', 'brinker carpets rustica sisal warp 125', []), false);
  assert.equal(modelIdentityMatches('rustica white warp 125', 'brinker carpets rustica white warp 125', []), true);
});

test('Brinker: de Vierkant-parent valt samen met het basismodel in de catalogus', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'brinker-'));
  const csv = path.join(dir, 'catalog.csv');
  fs.writeFileSync(csv, [
    'BRK1041.1,Brinker,Atrium White Warp 1001,140 cm x 200 cm,1055,Creme',
    'BRK1041.Vierkant.1,Brinker,Atrium White Warp 1001 Vierkant,200 cm x 200 cm,1796,Creme',
    'BRK1001.1,Brinker,Atrium Black Warp 1001,140 cm x 200 cm,1055,Creme',
  ].join('\n'));
  const { models, bySku } = loadCatalog(csv);
  assert.equal(models.get('brinker|atrium white warp 1001').length, 2);
  assert.equal(bySku.get('BRK1041.Vierkant.1').shape, 'rechthoek');
  // Geen "vierkant" als verplicht woord: de shops noemen de maat, niet de vorm
  assert.deepEqual(bySku.get('BRK1041.Vierkant.1').mustHave, []);
});

test('Brinker: naamgenoten met hetzelfde kleurnummer worden op hun lijnwoord gescheiden', () => {
  const { modelIdentityMatches, identityOptionsFor } = require('./normalize');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'brinker-twins-'));
  const csv = path.join(dir, 'catalog.csv');
  fs.writeFileSync(csv, [
    'BRK2017.1,Brinker,Berbero Lungo 101,170 cm x 230 cm,979,Beige',
    'BRK2035.1,Brinker,New Berbero 101,170 cm x 230 cm,629,Beige',
    'BRK2036.1,Brinker,New Berbero 815,170 cm x 230 cm,629,Grijs',
    'BRK2009.1,Brinker,Arezzo ST 803,170 cm x 230 cm,639,Taupe',
    'BRK2100.0,Brinker,Arezzo 803,Maatwerk,99,Taupe',
    // Zelfde patroon bij De Munk blijft buiten de regel (alleen TWIN_BRANDS)
    'DMC1.1,De Munk,Safi Q1,200 cm x 300 cm,999,Beige',
    'DMC2.1,De Munk,Safi HOL 1,200 cm x 300 cm,999,Beige',
  ].join('\n'));
  const { bySku } = loadCatalog(csv);
  const matches = (sku, text) => {
    const e = bySku.get(sku);
    return modelIdentityMatches(e.normModel, text, e.mustHave, identityOptionsFor(e));
  };

  // vloerkledenloods.nl, 04-11-2026: New Berbero (€ 503) op Berbero Lungo (€ 979)
  assert.equal(matches('BRK2017.1', 'feelgood by brinker wollen vloerkleed new berbero beige 101'), false);
  assert.equal(matches('BRK2035.1', 'feelgood by brinker wollen vloerkleed new berbero beige 101'), true);
  assert.equal(matches('BRK2017.1', 'brinker carpets berbero lungo beige 101'), true);
  // "New Loop" is een andere collectie; "new" alleen is geen modelnaam
  assert.equal(matches('BRK2036.1', 'feelgood by brinker wollen vloerkleed new loop wit 815'), false);
  // De CS-lijn (bij ons alleen als maatwerk "Arezzo 803") prijst Arezzo ST niet
  assert.equal(matches('BRK2009.1', 'feelgood by brinker vloerkleed arezzo cs 803 lichtgrijs'), false);
  assert.equal(matches('BRK2009.1', 'feelgood by brinker vloerkleed arezzo st 803 taupe'), true);

  assert.deepEqual(bySku.get('DMC1.1').twinRules, []);
});

test('Brinker: zonder kleurnummer moet de concurrent elk woord van ons model noemen', () => {
  const { modelIdentityMatches, identityOptionsFor } = require('./normalize');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'brinker-nonumber-'));
  const csv = path.join(dir, 'catalog.csv');
  fs.writeFileSync(csv, [
    'BRK2037.1,Brinker,New Berbero 611,170 cm x 230 cm,629,Bruin',
    'BRK2019.1,Brinker,Berbero Lungo 611,170 cm x 230 cm,979,Bruin',
    'BRK1201.1,Brinker,Herme Black Warp 1001,140 cm x 200 cm,866,Creme',
    'BRK1213.1,Brinker,Herme White Warp 1001,140 cm x 200 cm,866,Creme',
  ].join('\n'));
  const { bySku } = loadCatalog(csv);
  const matches = (sku, text) => {
    const e = bySku.get(sku);
    return modelIdentityMatches(e.normModel, text, e.mustHave, identityOptionsFor(e));
  };
  // vloerkledenvoordelig.nl, 04-11-2026: € 1.188 tegen onze € 629
  assert.equal(matches('BRK2037.1', 'brinker berbero gold https://www.vloerkledenvoordelig.nl/brinker-berbero-gold-170x230_725856.html'), false);
  assert.equal(matches('BRK2019.1', 'brinker berbero gold https://www.vloerkledenvoordelig.nl/brinker-berbero-gold-170x230_725856.html'), false);
  // Pallio: één pagina voor alle kleuren van een lijn, prijs per maat gelijk
  assert.equal(matches('BRK1201.1', 'brinker carpets herme black warp https://vmusvloerkleden.nl/product/brinker-carpets-herme-black-warp/'), true);
  assert.equal(matches('BRK1213.1', 'brinker carpets herme black warp https://vmusvloerkleden.nl/product/brinker-carpets-herme-black-warp/'), false);
});

test('audit-prices oordeelt met dezelfde winkelkennis als de scrapers', () => {
  const { judge } = require('./audit-prices');
  const { CUSTOM_SHOPS, RETIRED_SHOPS } = require('./shops');
  const cfg = key => [...CUSTOM_SHOPS, ...RETIRED_SHOPS].find(s => s.key === key);
  const entry = (m, shape = 'rechthoek', widthCm = 200, heightCm = 280) => ({ normModel: normModel(m), mustHave: [], shape, widthCm, heightCm });

  // onlineslaapcomfort.nl machinevertaalt de collectie; de indexer past de
  // vertaaltabel toe, de audit vroeger niet (274 onterechte afkeuringen).
  const osc = cfg('onlineslaapcomfort.nl');
  const url = 'https://www.onlineslaapcomfort.nl/vervagende-wereld-8254-200x280-5420073305379';
  const row = { sku: 'X.1', shop: osc.key, price_str: '€ 100,00', url };
  assert.equal(judge(row, entry('Fading World Medallion 8254'), { title: 'vervagende-wereld-8254-200x280-5420073305379', platform: 'custom' }, osc), null);
  const knutsel = { ...row, url: 'https://www.onlineslaapcomfort.nl/knutsel-papierknip-9364-80x150-5420073378052' };
  assert.equal(judge(knutsel, entry('Craft Papercut 9364', 'rechthoek', 80, 150), { title: 'knutsel-papierknip-9364-80x150-5420073378052', platform: 'custom' }, osc), null);
  // De vertaling maakt een ander dessin niet goed
  assert.equal(judge(row, entry('Fading World Medallion 8255'), { title: 'vervagende-wereld-8254-200x280-5420073305379', platform: 'custom' }, osc), 'identity');

  // woonwebwinkel.com: één pagina voor alle vormen (mixedShapes) — de
  // paginatitel zegt dan niets over de vorm van de gekoppelde maat.
  const wwk = cfg('woonwebwinkel.com');
  const wrow = { sku: 'X.1', shop: wwk.key, price_str: '€ 100,00', url: 'https://woonwebwinkel.com/amado-2626-modern-vloerkleed-met-honingraatpatroon.html' };
  assert.equal(judge(wrow, entry('Amado 2626 Rond', 'rond'), { title: 'amado-2626-modern-vloerkleed-met-honingraatpatroon', platform: 'custom' }, wwk), null);
  assert.equal(judge(wrow, entry('Amado 2626 Rond', 'rond'), { title: 'amado-2626-modern-vloerkleed-met-honingraatpatroon', platform: 'custom' }), 'shape');
});

test('audit-prices --fix ruimt alleen rijen op die niemand meer bevestigt', () => {
  const { isStale } = require('./audit-prices');
  const now = Date.parse('2026-11-04T05:00:00Z');
  // Vannacht nog door de indexer bevestigd: laten staan, wat de audit ook vindt
  assert.equal(isStale('2026-11-04 03:06:24', 2, now), false);
  assert.equal(isStale('2026-11-02 05:00:01', 2, now), false);
  // Sinds september stil (Ulva ← Ulva Black bij hetdesignhuys): opruimen
  assert.equal(isStale('2026-09-23 03:01:00', 2, now), true);
  assert.equal(isStale('2026-11-02 04:59:59', 2, now), true);
  assert.equal(isStale(null, 2, now), true);
});

test('audit-prices --fix: echte rijen van een kale database, oud weg en vers blijft', () => {
  const { execFileSync } = require('node:child_process');
  const Database = require('better-sqlite3');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'audit-fix-'));
  const csv = path.join(dir, 'catalog.csv');
  const dbPath = path.join(dir, 'cv.db');
  fs.writeFileSync(csv, [
    'ERG0434.2,Eurogros,Ulva 172,200 cm x 290 cm,989,Grijs',
    // Pas naast de Black-lijn is de Black-pagina fout voor gewoon Ulva 172
    'ERG0440.2,Eurogros,Ulva Black 172,200 cm x 290 cm,1059,Zwart',
    'ERG0212.4,Eurogros,Love Shaggy Antraciet,200 cm x 290 cm,989,Grijs',
  ].join('\n'));
  // Schema via storage.js in een eigen proces: storage.js leest CATALOG_DB
  // één keer bij het laden, dus hier in het testproces zou openDb() de échte
  // database openen.
  execFileSync('node', ['-e', "require('./storage').openDb()"], { cwd: __dirname, env: { ...process.env, CATALOG_DB: dbPath } });
  const db = new Database(dbPath);
  db.prepare("INSERT INTO competitor_index (shop, norm_brand, norm_model, title, url, platform) VALUES (?, ?, ?, ?, ?, 'shopify')")
    .run('hetdesignhuys.nl', 'eurogros', 'ulva black 172', 'Karpet Ulva Black 172', 'https://hetdesignhuys.nl/products/karpet-ulva-black-172');
  db.prepare("INSERT INTO competitor_index (shop, norm_brand, norm_model, title, url, platform) VALUES (?, ?, ?, ?, ?, 'shopify')")
    .run('hetdesignhuys.nl', 'eurogros', 'love shaggy beige', 'Karpet Love Shaggy beige', 'https://hetdesignhuys.nl/products/karpet-love-shaggy-beige');
  db.prepare('INSERT INTO prices (sku, shop, price_str, url, scraped_at) VALUES (?, ?, ?, ?, ?)')
    .run('ERG0434.2', 'hetdesignhuys.nl', '€ 1.059,00', 'https://hetdesignhuys.nl/products/karpet-ulva-black-172', '2026-09-23 03:00:00');
  db.prepare("INSERT INTO prices (sku, shop, price_str, url, scraped_at) VALUES (?, ?, ?, ?, datetime('now'))")
    .run('ERG0212.4', 'hetdesignhuys.nl', '€ 1.220,00', 'https://hetdesignhuys.nl/products/karpet-love-shaggy-beige');
  db.close();

  execFileSync('node', [path.join(__dirname, 'audit-prices.js'), '--fix'], { env: { ...process.env, CATALOG_CSV: csv, CATALOG_DB: dbPath } });

  const left = new Database(dbPath, { readonly: true }).prepare('SELECT sku FROM prices ORDER BY sku').all().map(r => r.sku);
  assert.deepEqual(left, ['ERG0212.4']);
});

test('winkels die alleen De Munk voerden worden niet meer gecrawld', () => {
  const { SHOPIFY_SHOPS, WOOCOMMERCE_SHOPS, CUSTOM_SHOPS, RETIRED_SHOPS, ALL_SHOP_KEYS } = require('./shops.js');
  const active = [...SHOPIFY_SHOPS, ...WOOCOMMERCE_SHOPS, ...CUSTOM_SHOPS];
  const retiredKeys = ['karpettenshop.nl', 'plaisierinterieur.nl', 'vloerkledenspecialist.nl'];

  for (const key of retiredKeys) {
    assert.ok(RETIRED_SHOPS.some(s => s.key === key), key);
    assert.ok(!active.some(s => s.key === key), key);
    assert.ok(!ALL_SHOP_KEYS.includes(key), key);
  }
  // Geen actieve winkel zoekt nog naar De Munk
  assert.ok(active.every(s => !s.brands.includes('De Munk')));
  assert.ok(active.every(s => !(s.brandKeys ?? []).some(k => /munk/.test(k))));
});
