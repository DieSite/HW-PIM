# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A price competitive-analysis tool for **plissé hordeuren** (pleated screen doors). Playwright drives the public online configurators of the competitor webshops, enters 34 door configurations at each (6 generic sizes + the own assortment 96E–190N as single and double door, in black and grey mesh — see `tests/sizes.js`), scrapes the resulting price, and compiles everything into a styled Excel comparison sheet (`prijsvergelijking-plisse-hordeuren.xlsx`). All domain text is in Dutch.

## Commands

```bash
npm install
npm run install-browsers      # one-time: playwright install chromium

npm test                      # run all specs headless, then generate the Excel
HEADED=1 npm test             # met zichtbare browservensters (debuggen)
npm run test:eigen            # single competitor (see package.json for the full set:
                              #   eigen, horrentotaal, horrengigant, horren-com, creon,
                              #   koopje-horren, horrenstunter, solano)
npm run test:kolommen         # browserloos: kolomvolgorde + koppeling spec <-> Excelkolom
npx playwright test 01-plissehordeurenwebshop   # one spec
```

Tests run **headless by default**; set `HEADED=1` for visible browsers (`playwright.config.js` reads the env var). `retries: 1`, 60s timeout per test (horrengigant: 90s).

The full suite takes ~5–10 min: de meeste specs draaien nu een echte live pagina of API. Resultaten accumuleren **sticky** over runs heen (zie `priceRecorder.js`): een echte €-prijs wordt nooit overschreven door een mislukte poging, dus her-runnen vult gaten. `RESET_RESULTS=1` voor een schone start.

## Architecture / data flow

Data flows through per-test JSON parts that are merged at the end:

1. `globalSetup.js` — clears stale `results.json` and the `results-parts/` dir.
2. Each `tests/NN-*.spec.js` — one file per competitor, generating one test per configuration in `tests/sizes.js` (34 currently). It calls `recordPrice(competitor, sizeName, price)` from `tests/priceRecorder.js`, which writes **one file per (competitor, size)** into `results-parts/`.
3. `globalTeardown.js` — calls `collectResults()` to merge all parts into `results.json`, then writes the formatted Excel (`prijsvergelijking-plisse-hordeuren.xlsx`).

**Why per-test files instead of one shared `results.json`:** Playwright runs spec files in parallel worker processes. The original code did read-modify-write on a single `results.json`, which raced and silently dropped cells. Each test now owns its own file — no contention. If you reintroduce shared mutable state, you'll get missing cells again.

`results.json`, `results-parts/`, and the `.xlsx` are build artifacts. **The competitor list, labels, size labels, and Excel styling live in `globalTeardown.js`, redundantly with the specs** — keep them in sync when adding/removing a competitor.

### Conventions shared across all specs

- Sizes come from `tests/sizes.js` (`SIZES` map): 6 generic sizes (black mesh) + the own assortment (7 type codes 96E–190N, each as single door and as double door at 2× the width, in black and grey mesh), each `{ breedte, hoogte, type: 'enkel' | 'dubbel', gaas: 'zwart' | 'grijs' }`, dimensions in **mm, measured inside the frame** ("in de dag"). `globalTeardown.js` derives its Excel rows from this map — no longer redundant.
- `tests/helpers.js` holds the shared robustness utilities: `acceptCookies`, `clickLabelById` (for custom-styled radios via their `<label for>`), `selectOptionByText` (regex option match — Playwright's `selectOption` does **not** accept a RegExp), and `normalizePrice`.
- `tests/_vanaf.js` holds two spec factories that keep the many thin competitor specs uniform: `registerVanaf(test, expect, {comp, url, selectors, min})` loads a product page once and records the lowest plausible `€` price (≥ `min`, guards against €0/shipping noise) as `Vanaf € x`; `registerLabel(test, {comp, label})` records a fixed honest label with no browser. Specs 12–23 are mostly one call to one of these.
- Standard options are intentionally uniform across competitors so prices are comparable: **RAL 9010 white frame, no handle, no powertape**; the mesh color comes from the size row's `gaas` field. A spec that cannot select grey mesh at a competitor must record `n.v.t.` for the grey rows (never silently record the black-mesh price). Oversized rows (the double doors go up to 3800 mm) must also end in `n.v.t.` — use `inputAllowsValue` from `tests/helpers.js` before JS-injecting values past a field's min/max validation.
- **Every spec must finish fast and record something** — a real price or an honest label — never hang or throw on a missing selector. Use short timeouts and swallow failures; assert on "a value was recorded", not on a specific price (live third-party DOM is not a reliable CI gate).

### Techniques that unlocked the live configurators

Several competitor configurators only compute price on **keyup** or via a hidden API — a Playwright `.fill()` silently leaves the base price. Patterns that worked, reused across specs:
- **Type the digits** (`pressSequentially`), don't `.fill()` — required for creon, horrenconcurrent, horrentotaal.
- **Capture the price API response** instead of scraping the DOM: creon (`/product/price` → `priceGross`), horrentotaal (`configurator.horrentotaal.nl/calculate/<slug>` → `totaalPrijs`). Attach a `page.on('response')` listener before configuring. Direct (browser-less) calls to these APIs get 504 — they need the real page session, so drive the UI and read the response.
- **JS-inject + trigger the framework's calc** when fields are conditionally hidden/readonly: horrenstunter (Gravity Forms — set values by their min/max range, dispatch input/change/keyup, then read `.formattedTotalPrice`).
- **Robust cookie dismissal** (`acceptCookies` covers plugin selectors + role/text) — a consent overlay was silently blocking interaction on horrenconcurrent.

### Per-site scraping status (this is the real state, not aspirational)

| Spec | Site | Status |
|---|---|---|
| 01 | plissehordeurenwebshop.nl (**own shop**) | ✅ real per-size prices. Progressive JS configurator: `a.js-config-button` → `label[for=op_de_dag-1]` → `#breedte`/`#hoogte` → `schuin-1`/framekleur/gaas/handgreep/powertape labels. Price = "Hordeur" row current (non-struck) price in `.configurator__totals` **minus the "Korting" promo row** (bv. "Zomerkorting 2026"), and still **excluding** the afhaalkorting that sits in the Totaal. Rekenregel staat in `tests/_eigenwinkel.js` (unit tests: `npm run test:eigenwinkel`) — bewust buiten de browser zodat hij te testen is. **Valkuil:** de Levering-regel héét zelf "Afhalen in Gorinchem (extra korting)", dus matchen op de tekst "korting" trekt die €5,20 er ten onrechte ook af; match op de rijkop. Vóór 2026-07-29 werd de promo helemaal genegeerd en stond onze eigen winkel dus structureel te duur in de vergelijking (730×1970 zwart: € 289 i.p.v. € 260). |
| 03 | horrentotaal.nl | ✅ **real per-size, no browser page** (herschreven 2026-07-30). Hun Shopify-front gaf headless Chromium `429 local_rate_limited` waardoor de spec 0 van de 34 cellen vulde; `configurator.horrentotaal.nl` is wél gewoon met de `request`-fixture te bevragen. Prijs = `POST /calculate/<slug>` (`totaalPrijs`; slugs `plisse` en `dubbele_plisse_hordeur` uit `GET /configurators`), plus de grijs-gaastoeslag uit `/configurators/<slug>`, **minus the running shop promotion** from `/active-discounts?productId=<id>`. **Valkuil:** `calculate` weigert een te grote maat niet maar knijpt hem terug naar de grootste band (3000 mm → prijs van 2000 mm) — daarom toetsen we aan de `afmeting`-grenzen uit hun config én eisen we `matchedBreedte/matchedHoogte >= onze maat`. De winkel wordt nog hooguit 2× per run geraakt (product-id per deurtype uit `/products/<handle>.js`, gecachet). The discount is in neither the calculate response nor the config — their widget subtracts it client-side and it is what lands in the cart, so leaving it out priced horrentotaal 10% too high (fixed 2026-07-29). Rekenregel in `tests/_korting.js` (unit tests: `npm run test:korting`), bewust buiten de browser — zelfde opzet als `_eigenwinkel.js`. Product-id verschilt per pagina → uit de DOM lezen, nooit hardcoden. **Valkuil:** de korting geldt óók over de meerprijs voor grijs gaas, en een `volume`-korting (vanaf x stuks) juist níét. Lukt het ophalen van de kortingen niet, dan `n.v.t.` — anders leggen we stilletjes weer een te hoge prijs vast. |
| 08 | creon-kozijnen.nl | live **"vanaf"** price (`#price`); page does not compute a per-size price online (verified flat). |
| 04 | horrengigant.nl | ✅ **real per-size**, incl. grey mesh — ASP.NET WebForms configurator driven to completion. Gotchas baked into the spec: width/height are entered in **cm (mm/10)**; mesh color (`label[for=screenChoiceZwart/Grijs]`, no surcharge for grey) is selected on the same Maat&Kleur step as the dimensions; the price only appears in `#ctl17_lTotalPriceHeader` after clicking "Volgende >" through to the final overview step (~25s/size); per-test timeout is verruimd naar 90s. |
| 05 | horren.com | ✅ **real per-size, no browser page** — Laravel/Vue, maar de prijs komt uit `POST https://horren.com/product/validate-state/SE-100|SE-200` (Playwright `request`-fixture). Bootstrap: GET productpagina in dezelfde request-context → CSRF-token uit `<meta name="csrf-token">` + sessiecookies; headers `X-CSRF-TOKEN` + `X-Requested-With: XMLHttpRequest`. Maten in **cm**. Lees `price.price`, eis `complete===true` + lege `messages`. Geen `www.` (301), nooit `/product/add-to-cart` aanroepen. |

**Specs 11–21 are an additional batch of competitors** (added later). Same
per-competitor scraping approach, each cracked by reverse-engineering its
configurator:
  - `11-qniq` — full configurator (`#breedte`/`#hoogte` + selects → live `#prijstxt`). Prices by door *type*, not exact mm.
  - `19-decozijn` ✅ per-maat, **no browser page** — WooCommerce + Gravity Forms Product Add-Ons, everything server-rendered so a plain `request.get()` of the page HTML is enough. Breedte is a Gravity Forms product-select whose `<option value>` pipe-encodes `"LABEL mm|SURCHARGE"` (already in **mm**, not cm — don't ×10 like horrengigant); pick the cheapest band ≥ target width (max 1900mm, wider → n.v.t.). Hoogte is a free-text field but price-neutral — verified live that 1970/2080/2350mm all give the identical total for a fixed width; only its `min`/`max` attributes (1800–2700mm) gate n.v.t. No double-door variant and no mesh-color option on this page → dubbel/grijs always n.v.t.
  - `20-solano-wonen` ✅ per-maat, **no browser page** — eigen shopplatform (niet Shopify/WooCommerce). Configurator praat met `POST /services/getProductConfiguration` (form-encoded `csrfToken` + `productId` + genummerde `options[ID]`), gevonden door de live pagina te draaien met `page.on('response')` terwijl breedte/hoogte werden ingevuld. **Product gewisseld 2026-07-30 (klantverzoek): Keje plissehordeur (`productId=991`) i.p.v. de Luxaflex Volare (581).** De Volare is een dealerproduct in een andere prijsklasse (€448 vs €267 voor 730×1970) én de enige van hun plissé hordeuren zónder de optie **"Op maat zagen"** — zonder die optie krijg je een zelf in te korten bouwpakket, niet vergelijkbaar met de kant-en-klare deuren van de andere bronnen (zelfde afweging als bij Handige Horren). Optie-ID's: deurtype `options[3916]` (`31363`=enkel, `31366`=dubbel), breedte/hoogte (**cm**) `options[3919]`/`options[3922]`, profielkleur `options[3925]=31372` + `options[3928]=31387` (Zuiverwit RAL 9010), montage in het kozijn `options[3937]=31399` (enkel) / `options[4840]=40241` (dubbel), **op maat zagen `options[4842]=40246` (+€24,95)**. Hun 20% winkelkorting zit al in `total` (advies €302,50 → €242,00). Dit product heeft géén gaaskleur-optie → grijs = n.v.t. **Val niet terug op eigen min/max-aannames**: de API keurt combinaties af via een niet-triviale breedte×hoogte-matrix per deurtype en geeft bij een te grote maat gewoon een (verkeerd) totaalbedrag terug — vertrouw op het eigen `errors`-object (alle velden leeg = geldig) plus `priceGroupDetails.inRange`. **Cookie/CSRF-val**: de bootstrap-GET (voor het csrfToken) moet **per test** opnieuw, niet gecached over tests heen — Playwright geeft elke `test()` een eigen lege `request`-context, dus een gecachet token zonder de bijbehorende sessiecookie van dezelfde GET geeft vanaf de tweede test een foutieve/sessieloze POST (in dit geval stilletjes terugvallend op een generieke fallback-prijs, geen crash — zo'n stille bug valt alleen op door de resultaten te controleren, niet aan een groene testrun). `fittingAmount` (optionele opmeetservice aan huis) telt niet mee in de genoteerde prijs. **De 20% korting geldt óók over "op maat zagen"** — geverifieerd 04-08-2026 met twee identieke calls die alleen in `options[4842]` verschilden: Nee = total €242,00 / advies €302,50, Ja = total €266,95 / advies €333,69. Beide totalen zijn dus al gekort (302,50 × 0,8 en 333,69 × 0,8) en de €24,95 die de pagina bij de optie toont is de gekorte meerprijs, niet de adviesprijs. `total` overnemen zoals hij is; er zelf nog eens 20% over de optie afhalen (→ €261,96) past de korting dubbel toe.
  - `18-horrenstunter` ✅ per-maat, enkel én dubbel — WooCommerce + **Gravity Forms** (form 134, identiek op beide productpagina's). Velden zijn conditioneel/readonly, dus JS-set + `gformCalculateTotalPrice()` en dan pollen op `.formattedTotalPrice`. Radio `input_93` is de deurkeuze (géén montagekeuze) en bepaalt wélk breedteveld telt: `input_97` (300–1900 mm) voor enkel, **`input_109` (300–3800 mm) voor dubbel**; hoogte is voor beide `input_70` (1791–2750). **Gecorrigeerd 2026-07-30:** de spec ging ervan uit dat de dubbele variant geen invulbare maatvelden toont en gaf dubbele openingen daarom de prijs van één enkele deur (t/m 1900 mm, breder n.v.t.) — `input_109` bestaat wel degelijk. Gaas alleen zwart → grijs = n.v.t.
  - `17-horrenconcurrent` — WooCommerce + **PEWC**. Recalcs on **keyup** (`pressSequentially`, not `.fill()`); amount in `.woocommerce-Price-amount` has **no € sign** (parse the number yourself). Size-bands.
  - `14-luxehorren` — WooCommerce + **TM Extra Product Options** behind a non-functional "Samenstellen" Betheme div. Set `tmcp_textfield_0`/`_1` (breedte/hoogte mm) + `tmcp_radio_2` (RAL) via JS + dispatch events; read "Totaal prijs €…". Product is `/plisse-hordeur/standaard-plisse-hordeur/` a.k.a. "Standaard Plissé hordeur" — geverifieerd (2026-07-22, klantverzoek) dat dit géén "Royal" is; die is een losstaande, duurdere productlijn (`/plisse-hordeur/royal-*`) zonder overlap met dit configuratorformulier.
  - `16-koopje-horren` ✅ per-maat, **no browser page** (herschreven 2026-07-30) — Bruynzeel Plissé Hordeur s900 op maat (enkel + dubbel). Magento met de plugin **`MageArray_Customprice`**, die de complete prijstabel als JSON in de productpagina zet (`optionConfig.pricesheet`, rijen = hoogte-, kolommen = breedtebanden, `"x"` = maken ze niet). Eén `request.get()` per deurtype volstaat; rekenregel + gaasoptie in `tests/_koopje.js` (unit tests `npm run test:koopje`). **Valkuil die hier jarenlang in zat:** de getoonde €179 / €349 is de goedkoopste cel (580×1791 resp. 1160×1791), niet een vaste prijs — de oude spec noteerde die voor alle 34 maten en zette koopje-horren stelselmatig te goedkoop neer (730×1970 is in werkelijkheid €233, 1430×1970 €457). Grijs gaas kost niets extra maar kan maar tot 2600 mm hoog; die grens lezen we uit de optietitel ("Grijs (maximaal 2600mm hoog)") in plaats van hem te hardcoden.
  - `21-raamdecoratie` ❌ **niet geautomatiseerd te scrapen** — Cloudflare-uitdaging ("Just a moment... / Even geduld...") die met headless Chromium ook na 30s niet zelf wegvalt (curl geeft direct 403). `registerLabel` met `"Geblokkeerd (Cloudflare)"` — bewust geen bot-bescherming omzeild, zelfde afspraak als bommelwonen/lowikmeubelen in de catalog-volledig-suite.
  - `12-handigehorren` ✅ per-maat — Shopify + **Easify Product Options** (niet "TPO"): de bandformule zit volledig in de pagina-HTML; na invullen van `input[name="properties[Dimension-Breedte in mm]"]`/`...Hoogte...` toont `.tpo_additional-price.active` de toeslag als `(49,50)` (komma, geen €). Prijs = toeslag + basisprijs uit `/products/<handle>.js` + vaste €20 voor de optie "Op maat zagen: Ja" (klantverzoek: zonder die optie levert Handige Horren een zelf-in te korten kit, niet vergelijkbaar met de kant-en-klare deuren van de andere bronnen). De eerdere "add-to-cart blocked"-conclusie was fout: dat was Easify-validatie op niet-aangevinkte verplichte radio's, geen botmuur. Al onze 6 maten hebben toeslag > 0, dus de spec EIST het toeslag-element (anders n.v.t. — nooit stilletjes de basisprijs noteren).

**Recurring gotchas across configurators** (check these first when a price won't move): (1) dimensions wanted in **cm not mm** (horrengigant, horren.com); (2) recalc fires on **keyup**, so `.fill()` does nothing — use `pressSequentially` or JS-set + dispatch input/change/keyup (creon, horrenconcurrent, luxehorren); (3) the price is in a **hidden API response** — capture it with `page.on('response')` (creon `/product/price`) of roep de API direct aan via de `request`-fixture als dat zonder paginasessie werkt (horren.com `validate-state`, horrentotaal `configurator.horrentotaal.nl/calculate`, solano `getProductConfiguration`); soms staat de hele prijstabel zelfs gewoon in de pagina-HTML (koopje-horren `optionConfig.pricesheet`, decozijn); (4) a **cookie overlay** silently blocks interaction until dismissed — let op: de knoptekst "Accepteren" zit pas sinds 2026-06 in `acceptCookies`, en `playwright.config.js` heeft nu `actionTimeout: 10_000` zodat een afgedekt element een test nooit meer tot de test-timeout laat hangen.

**Wachten op een herberekende prijs: NOOIT een vaste `waitForTimeout`-sleep.** Dat was de oorzaak van de incomplete Excel van juni 2026: onder parallelle worker-load landde de recalc ná de sleep en noteerden specs `n.v.t.`. Alle per-maat specs pollen nu met `page.waitForFunction` (12–15s budget) op het concrete prijselement, of met een 500ms-lus op de afgevangen API-state (creon, horrentotaal). Bij een nieuw spec: zelfde patroon gebruiken.

Do **not** fabricate prices for the label/n.v.t. sites — the file is a real business comparison. The Excel Info sheet spells out the method per source, plus a **WIJZIGINGEN**-blok met de doorgevoerde bronconcorrecties per datum en hun effect op 730×1970 enkel — dáár hoort het antwoord op "wat is er eigenlijk aangepast?" te staan, niet in de git-log. When adding a competitor, also add its `{key,label}` to `COMPETITORS` in `globalTeardown.js` (the key must match the `recordPrice` competitor string).

**`kolommen.test.js` (`npm run test:kolommen`) bewaakt die redundantie.** Browserloos, milliseconden, en het faalt vóór een run van een kwartier. Het pint de door de klant vastgestelde kolomvolgorde vast (letterlijke lijst in de test — een gewenste wijziging pas je bewust op twee plekken aan), houdt geschrapte bronnen (Praxis, Gamma) buiten de deur, en controleert beide kanten van de string-koppeling: elke kolom heeft een spec die exact die key wegschrijft, én elke spec hoort bij een kolom. Dat laatste is geen theorie — `RunHordeurenAnalysisJob` globt `tests/*.spec.js`, dus een spec zonder kolom kost wél een queue-job en levert niets op. `globalTeardown.js` exporteert `COMPETITORS` en `SOURCES` naast de teardown-functie zodat de test ze niet hoeft te kopiëren.

### Reverse-engineering a new site: `explore.js`

`node explore.js <url> [outName]` (headless; `HEADED=1` voor zichtbaar) opens a URL, accepts cookies, and dumps every input/select/button plus any `€`-bearing leaf node to `<outName>.json` + a screenshot. This is how the working selectors above were found — use it before touching a spec, since the live DOM rarely matches a guess.

## Karpetten-suite (tweede, losstaande vergelijking)

Naast de hordeuren is er een concurrentieanalyse voor **karpetten/vloerkleden**
(merken Eurogros, De Munk Carpets, Karpi/Mart Visser — zie "Goedlopende
karpetten.xlsx"). Eigen config en mappen, zelfde architectuur als de hordeuren:

```bash
npm run test:karpetten        # scrape live + herbouw concurrenten-karpetten.xlsx
node concurrenten-karpetten.js  # alleen Excel herbouwen (geen scrape)
```

- `playwright.karpetten.config.js` → `tests-karpetten/` → `results-parts-karpetten/`
  (sticky, zelfde regels als hordeuren; `RESET_RESULTS=1` voor schone start).
- `tests-karpetten/_helpers.js`: `registerKarpetten`-factory met drie adapters,
  alles via de `request`-fixture (geen browserpagina): **shopify** (suggest-API →
  `/products/<handle>.js` → exacte maatvariant-prijs; vloerkledenloods,
  hetdesignhuys), **pagina** (JSON-LD/meta-prijs; `maatExact: true` alleen als
  de maat in de URL zit, anders "Vanaf €"), **discovery** (`vindOp` merkpagina +
  `linkRe` → productpagina; karpettenshop, kleed.nl, karpettenkelder).
- De Excel heeft **hetzelfde formaat als de hordeuren-sheet**: tab
  "Prijsvergelijking" met producten (26 modellen) als rijen en shops als
  kolommen, gekleurd t.o.v. onze adviesprijs (rood = concurrent goedkoper,
  groen = duurder, geel = gelijk; "Vanaf"-prijzen cursief en ongekleurd want
  niet maat-vergelijkbaar), tab "Bronnen" (gescrapete pagina per cel, als
  link, automatisch vastgelegd door de recorder), "Top 10" en "Info".
- `karpetten-data.js` bevat MODELLEN (incl. eigen adviesprijs uit "Goedlopende
  karpetten.xlsx"), SHOPS (kolomvolgorde), de Top 10 + de per-merk
  onderzoeksmatrices (handmatig, juni 2026). `karpettenExcel.js` legt
  gescrapete prijzen als **overlay** over de onderzoeks-✓'s: alleen echte
  €-waarden vervangen een cel. Shop-keys = domeinnaam, identiek aan de `shop`
  in de specs — anders mist de overlay.
- Maten: Eurogros/Karpi 200x290, De Munk 200x300 (De Munk kent geen 200x290).
- Status (juni 2026): **149 exacte prijzen + 7 eerlijke "Vanaf"** (detafelaar
  heeft geen maatprijzen online); de enige ✓-zonder-prijs is bol.com (3 cellen;
  IP-blokkade op datacenter-ranges, geverifieerd — geen omzeiling).
  **Aanwezigheid per shop×model is volledig geverifieerd** via complete
  sitemaps/merkpagina's: een lege cel betekent aantoonbaar "verkoopt dit model
  niet in onze maat" (zie de noot per merk in `karpetten-data.js` voor de
  vervallen shops en naamgenoot-valkuilen zoals INHOUSE "Cavaro" en Richmond
  Interiors). Adapters
  per platform in `_helpers.js`: Shopify variant-API, WooCommerce
  (inline variations / Store API / wc-ajax), Lightspeed & Magento via
  shop-specifieke `regexUrl`-patronen, `browserUrl` voor Cloudflare-shops
  (lowik, bommelwonen), `sizeSelect` (vloerkledenspecialist), `vanaf: true`
  voor shops zonder maatprijs. Gotchas: maat-slugs variëren ("200-x-290-cm",
  "200x290ovaal" — adapter pakt de rechthoek), Magento-prijzen met NBSP na €,
  Lightspeed JSON-LD kan EXCL. btw zijn (karpettenshop) — gebruik de
  maattabel/variant-JSON. Dode shops (purewood→whoon, wonenop10, valeurhome,
  plissé... rispenswonen 200x290) zijn uit `karpetten-data.js` verwijderd;
  debommelmeubelen heet nu bommelwonen.nl.

## Catalog-volledig-suite (volledige PIM-catalogus, ~20k maatregels)

Naast de twee handmatig samengestelde vergelijkingen (26 hordeuren-cellen, 26
karpetten-modellen) is er een **schaalbare** pipeline die de **hele**
PIM-catalogus tegen de concurrenten prijst: `catalog-volledig/`. Input is een
catalogus-CSV (`SKU,Merk,Model,Maat,Prijs`; ~26k regels, ~20k met vaste maat,
~2.2k unieke modellen over De Munk/Eurogros/Karpi/Mart Visser/Louis De
Poortere/Desso). Deze wordt bij `pricing:run-competitor-analysis` automatisch
uit de productdatabase geëxporteerd door `App\Services\CompetitorCatalogExporter`
naar een tijdelijk bestand; het pad komt binnen via `CATALOG_CSV` (geen
handmatige export meer nodig).

**Vereist Node 18+** (native `fetch` niet nodig, maar `better-sqlite3` is
gebouwd tegen 18; zie `.nvmrc`). `nvm use` vóór het draaien.

```bash
npm run volledig             # index → prijzen → excel (headless node-pipeline)
npm run volledig:index       # alleen competitor_index opbouwen (--shop x --reset)
npm run volledig:prijzen     # alleen custom-shop prijzen ophalen
npm run volledig:excel       # alleen concurrenten-volledig.xlsx herbouwen
npm run volledig:browser     # Cloudflare-shops via echte Chromium (Playwright)
```

Architectuur — **index-first**, niet per-product zoeken:
1. `index-shops.js` crawlt elke concurrent één keer en vult de SQLite-tabel
   `competitor_index` (`shop,norm_brand,norm_model,url`). Shopify
   (`/products.json`) en WooCommerce (Store API + inline `data-product_variations`)
   leggen meteen de variantprijzen vast; custom shops worden via sitemap-crawl
   (`indexers/sitemap.js`) + slug→model-matching (`discover.js`) alleen
   geïndexeerd.
2. `fetch-prices.js` haalt voor de custom shops de ontbrekende prijzen op
   (shop-specifieke `getPrijs(html,w,h)` in `shops.js`), parallel via
   `http.createQueue`. Maat-in-URL-shops (`fromUrl`) lezen JSON-LD.
3. `excel.js` bouwt `concurrenten-volledig.xlsx`: één tab per merk, rijen =
   (model, maat), kolommen = shops, gekleurd t.o.v. de eigen PIM-prijs (rood =
   concurrent goedkoper, groen = duurder, geel = gelijk; "Vanaf" cursief,
   ongekleurd). Plus een Bronnen-tab per merk.

Opslag: **SQLite** (`catalog-volledig/data/`, `better-sqlite3`, WAL +
`busy_timeout`) i.p.v. de per-test JSON-parts van de andere suites — 20k
prijspunten zijn te veel losse bestanden. `prices` is **sticky** op
(sku, shop): een echte €-prijs wordt nooit door `n.v.t.` overschreven, dus
her-runnen vult alleen gaten. `--reset` wist de index per shop.

**Matching is fuzzy, geen exacte SKU-koppeling.** We matchen op
`norm_brand` + token-overlap van de modelnaam (`normalize.js`), met
white-label-aliassen (Antoin Carpets→Eurogros, Core by Dersimo→Karpi,
Headlam→Karpi, "De Munk Carpets"→De Munk). Dekking is **patchy**: een lege cel
betekent dat de shop dat model (in die maat) niet in de index had.

**Vorm (rechthoek/ovaal/rond/loper) is een aparte matchdimensie** (toegevoegd
2026-07-22). `detectShape()` in `normalize.js` leest de vorm uit modelnaam,
maat, competitor-titel/variant of URL-slug; `normModel()` stript vormwoorden
zodat "Diamante 01 Oval" en "Diamante 01" hetzelfde model zijn met een andere
`entry.shape`. Elke prijskoppeling (Shopify/Woo-variant, index-URL,
`sizeFromUrl`, `getPrijs(html,w,h,shape)`) eist vormgelijkheid — vóór deze fix
kregen 614 ovale varianten (`.Oval`-parents met rechthoekige maat) de
rechthoekprijs van vloerkledenloods.nl/hetdesignhuys.nl. Ronde maten ("Rond
200 cm", "Ø 200") parsen nu als w=h met shape `rond` en doen dus mee.
`competitor_index` heeft een `shape`-kolom (auto-migratie in `storage.js`);
oude rijen zonder shape vallen terug op detectie uit model+URL. Unit tests:
`npm run volledig:test`. De PIM-import kent nu `--prune` (verwijdert
`competitor_prices`-rijen die niet meer in de SQLite staan); de nachtelijke
`pricing:run-competitor-analysis` geeft die standaard mee.

**Drie extra matchguards** (2026-07-22, zelfde sessie) — elke koppeling eist nu:
(1) `hasModelNameToken`: de modelnaam zelf ("prosper") moet in de
competitor-titel/slug staan — kleed.nl koppelde "Prosper 69 - Vintage Copper"
aan de Cendre-pagina op de sfeertokens "vintage 69"; (2) `numbersCompatible`:
kleur-/dessinnummers mogen niet botsen ("Brush Ovale 13" kreeg de prijs van de
69-kleurpagina); maatparen en ID's ≥5 cijfers tellen niet mee, "01"≡"1";
(3) `mustHave` (berekend in `catalog.js`): bestaat naast "Gentle 13" ook
"Gentle 13 Organic", dan is "organic" verplicht in de competitor-tekst — de
structuur-/vormvarianten (Organic/Pebble/Plaza/Wing/Eye, €919 i.p.v. €599)
kregen allemaal de basisprijs. "Ellips" is als vormwoord (→ ovaal) toegevoegd.
Opgeruimd: 614 (vorm) + 1.026 (model/kleur) + 3.408 (variant/ellips) foute
prijsrijen uit SQLite én `competitor_prices`. Geen live prijzen geraakt
(price history was leeg).

**Live-verificatie (2026-07-22, 48-rijen steekproef + volero/gigameubel
integraal) leverde nog drie fixes op:** (a) `normModel` translitereert nu
accenten ("Suède"→"suede" — anders verwierp de modelnaam-guard geldige
matches); (b) `pageMatchesEntry` in `normalize.js` als tweede verdedigings-
linie bij custom shops: fetch-prices en de browser-spec checken de
PAGINATITEL (met entity-stripping en vormcheck) vóór het vastleggen — de slug
mist soms het dessinnummer dat de titel wél toont (volero prijsde "Fading
World Babylon 8545" van de "Pink Flash 8261"-pagina; alle 24 rijen verwijderd);
(c) "organisch/organic" is een VORM (De Munk/Karpi organische kleden) —
floorpassion's "… in Organische Vorm"-pagina's (€759) prijsden onze
rechthoekige Vernons (advies €429); 16 rijen verwijderd. Verder verversen
custom-shopprijzen nu wekelijks: `unpricedSkus` beschouwt echte prijzen ouder
dan `REFRESH_DAYS` (default 7) als verlopen — vier karpettenkelder-drifts
(o.a. €5.975→€6.335) bewezen dat prijzen anders eeuwig op de eerste scrape
blijven staan. Eindstand: 9.768 rijen in beide stores, audit schoon;
ratio-verdeling concurrent/advies: 94% in 75–110%, de 9 rijen <60% zijn
live geverifieerd echt (o.a. Vogue 170x240 €344 bij vloerkledenloods — hún
datafout, maar de échte paginaprijs). gigameubel (32 rijen) blijft
onverifieerbaar: slugs/titels dragen geen kleurnummer ("prosper …-wit"),
kleuren kosten daar vermoedelijk hetzelfde.

**Volledige hercontrole (2026-07-29) — alle 9.768 rijen, niet steekproefsgewijs.**
Grondwaarheid kwam deze keer van búiten de pipeline: de modelnaam per SKU uit
de Store API van onze eigen winkel
(`huis-en-wonen.nl/wp-json/wc/store/v1/products?sku=…`, 610/667 producten), en
de maat/prijs per concurrent uit hun eigen live pagina's. Uitkomst: **maat en
vorm 100% correct** (9.516 controleerbare rijen, 0 fouten), prijzen 97%/100%
nog exact live bij de Shopify-/custom-shops; de 1.773 karpettenkelder-drifts
zijn állemaal De Munk en állemaal omhoog (mediaan +7%) — een echte
prijsverhoging, geen scraperfout. Vier echte bevindingen, alle vier gefixt:

1. **karpettenkelder-maten zonder vormwoord werden overgeslagen.** De regex
   eiste `data-title="200 x 250 rechthoek"`, maar 512 van de 3.079
   maatopties staan er kaal als `data-title="250 x 300"` (o.a. 250x300 op 204
   pagina's). `getPrijs` accepteert het vormwoord nu als optioneel — maar
   alleen voor rechthoek, zodat `"160 x 230 core speciale vorm"` (259 opties)
   terecht ongeprijsd blijft. Levert ~409 gemiste concurrentprijzen op.
2. **Geen kleurNAAM-check.** `numbersCompatible` vangt alleen kleurNUMMERS, dus
   modellen die zich door een woord onderscheiden vielen samen: alle vier de
   "Love Shaggy"-kleuren kregen de prijs van de beige pagina, en "Prosper 25 –
   Black"/"Vernon 23 – Wolf Grey" die van de witte/zand-pagina bij gigameubel.
   Nieuw: `colorsCompatible` (NL/EN op één noemer, zwart≡black).
3. **`hasModelNameToken` liet zich foppen door een materiaalwoord.** "Sisal Gold
   22" matchte op "Sisal vloerkleed Loop grijs 22" omdat beide met "sisal"
   beginnen. Generieke materiaal-/soortwoorden tellen niet meer als modelnaam.
4. **Foute koppelingen bleven eeuwig staan.** `prices` is sticky en de
   indexers slaan een afgekeurde koppeling gewoon over, dus 16 rijen die de
   guards van juli allang afkeuren (Montgomery 2787 ← de 3372-pagina, Maine
   6747 ← 6362, Lennox 2383 ← 6191, Malaga 5151 ← 4343, Ace 7299 ← 6979) stonden
   er nog steeds. Twee sloten: `deletePrice` in `storage.js` (een guard die de
   pagina afkeurt is géén mislukte fetch en mag de sticky-regel dus doorbreken)
   en het nieuwe `catalog-volledig/audit-prices.js`, dat de guards van vandaag
   op de voorraad van gisteren toepast.

Samen keuren de nieuwe guards 42 van de 9.348 gecontroleerde koppelingen extra
af — precies 9 product×shop-paren, allemaal handmatig geverifieerd als echt
fout, **nul terechte koppelingen geraakt**.

**De catalogus-CSV heeft een 6e kolom: `Kleuren`** (van de parent; de kolom is
optioneel, oudere CSV's blijven werken). Modellen als "Oasis 11" dragen geen
kleurwoord in hun naam, dus zonder die kolom is een concurrentpagina die alléén
een kleur noemt niet te beslissen.

**De PIM-kleur telt alleen als POSITIEF bewijs, nooit als tegenspraak.** Hij is
een grove categorie, geen marketingnaam: "Oasis 15" staat in het PIM als *Beige*
terwijl vloerkledenloods hem "Oasis **cloud grey** 15" noemt — zelfde
dessinnummer, terechte koppeling. Meegeteld in `colorsCompatible` keurde dat
vier goede koppelingen af (Craft 15, Cavaro 12, Oasis 15, Suède Shades 11, bij
drie verschillende shops). Hij gaat daarom alléén in `hasDiscriminator`.

**gigameubel eist positief kleurbewijs** (`requireDiscriminator: true` in
`shops.js`). Slug noch titel draagt daar een dessinnummer
("…-vloerkleed-oasis-200x290cm-wit"), dus `numbersCompatible` én
`colorsCompatible` vallen open zodra ónze modelnaam geen kleurwoord heeft — en
dan komt élke kleur van een model op dezelfde pagina uit. Voor die shop eisen we
bewijs (gedeeld dessinnummer óf gedeelde kleurnaam) in plaats van de afwezigheid
van tegenspraak. Met de `Kleuren`-kolom erbij vallen 20 van de 32
gigameubel-rijen af (0,2% van de voorraad): 14 daarvan zijn aantoonbare
tegenspraak (o.a. "Oasis 15" = Beige op de wít-pagina — een échte foute
koppeling), 6 zijn bijna-synoniemen (Taupe vs lichtbruin, Beige vs naturel/zand)
die we bewust laten vallen. Zonder die kolom zouden ook Oasis 11, Brush Ovale 13
en Cendre 21 sneuvelen, die aantoonbaar kloppen. Wil je de dekking liever terug,
zet dan die ene vlag uit. `COLOR_ALIASES` kent NL/EN/DE door elkaar (Mart Visser
noemt kleuren "Grau"/"Wolf Grey" terwijl de shops Nederlands schrijven).

**Onderkleed-varianten horen niet in deze vergelijking** (gevonden bij de
onafhankelijke review van dezelfde dag). De `.O`-SKU's zijn "Met onderkleed" en
kosten op onze eigen winkel `config('rugs.underrugs_cost')` méér (€30–€42 per
maat). Geen enkele concurrent verkoopt die combinatie, dus de scraper koppelde
ze aan de kále kleedpagina: **4.878 van de 9.768 rijen (49,9%) waren `.O`-SKU's
en 4.860 daarvan droegen exact de prijs van hun basisvariant** — de toeslag
verdween zodra een concurrent onder de adviesprijs zat. Vanaf nu:

- `CompetitorCatalogExporter` exporteert alleen "Zonder onderkleed"-varianten,
  dus er wordt nooit meer een prijs voor een `.O`-SKU gescrapet.
- `CompetitorPricingService::recompute()` weigert een "Met onderkleed"-variant
  botweg. Er is dus precies één schrijver voor dat prijsveld; oude `.O`-rijen in
  `competitor_prices` zijn inert (opruimen mag, hoeft niet).
- `CompetitorPricingService::applyUnderlayPrice()` leidt de met-onderkleed-prijs
  af als *basisprijs + maat-toeslag*, schrijft price history en laat de variant
  meesyncen. Zo bereikt de korting de klant én blijft de toeslag staan. Hij
  draait bij **elke** verwerkte basisvariant, niet alleen bij een prijswijziging
  — dat is wat varianten repareert die nog op een oude of ooit fout gekoppelde
  prijs staan. **Gevolg: de met-onderkleed-prijs is een AFGELEID veld; een
  handmatige aanpassing daarop wordt de volgende run overschreven.** Pas de
  basisvariant aan, of de toeslag in `config/rugs.php`. Zonder bruikbare
  basisprijs (0 of ontbrekend) doet hij niets — anders zou de kale toeslag
  (€30) als verkoopprijs in de winkel belanden.

**Eenmalig bij het uitrollen:** de ~4.878 bestaande `.O`-rijen staan nog in de
SQLite en in `competitor_prices`. Ze verdwijnen via
`audit-prices.js --fix` (ze zijn dan `unknown-sku`) gevolgd door
`pricing:import-competitor-prices --prune` — maar dat is ~50% van de voorraad,
dus de veiligheidsrem blokkeert het. Draai die ene keer bewust met
`AUDIT_MAX_UNKNOWN_PCT=60`, en controleer eerst in de rapportagemodus dat de
afgekeurde rijen inderdaad alleen `.O`-SKU's zijn.

```bash
npm run volledig:audit                    # rapporteer foute koppelingen
node catalog-volledig/audit-prices.js --fix   # en verwijder ze
node catalog-volledig/run.js --audit-fix      # idem, als stap in de pipeline
```

`audit-prices.js` draait standaard alleen-rapporteren en **weigert `--fix`** als
meer dan 10% van de rijen structurele gegevens mist — `unknown-sku` (niet in de
catalogus-CSV) of `no-index-row` (geen indexrij) — in het totaal **of bij één
enkele shop** (`AUDIT_MAX_UNKNOWN_PCT`). Zonder die rem zou één half mislukte
PIM-export of één kapotte crawl (429-storm, `--reset` met onbereikbare sitemap)
de prijsvoorraad wissen; de per-shop-check bestaat omdat één stukke shop anders
in het totaal over zeven shops verdrinkt. Identity- en shape-afkeuringen tellen
níét mee: dat zijn echte vondsten. Een terechte weigering eindigt bewust met
exitcode 0, zodat `run.js` (die `execSync` gebruikt) de nachtelijke pipeline
niet afbreekt. Let op: `unknown-sku` is net zo betrouwbaar als de CSV die je
meegeeft.

**De nachtelijke run ruimt nu echt op (04-11-2026).** Tot dan startte
`pricing:run-competitor-analysis` `run.js` zónder `--audit-fix`: de audit
rapporteerde alleen, en op productie stonden 534 afgekeurde rijen, deels sinds
juni (Ulva ← Ulva Black, Ace 7299 ← 6979, Love Shaggy Antraciet ← beige). Blind
aanzetten had ~500 goede prijzen per nacht gewist, want de audit zag minder
dan de scrapers. Drie fixes:

- `judge()` past de `slugAliases` van de winkel toe (onlineslaapcomfort
  "vervagende-wereld" — 274 onterechte afkeuringen) en slaat de vormcheck over
  bij `mixedShapes` (woonwebwinkel, één pagina voor alle vormen — 135). Hij
  krijgt de config van álle winkels, niet alleen de custom shops.
- **`--fix` verwijdert alleen rijen die minstens `AUDIT_FIX_MIN_AGE_DAYS` (2)
  dagen door geen scraper bevestigd zijn.** De audit kent alleen de indexrij
  (vaak de slug), niet de paginatitel van fetch-prices of de kleurkeuze per
  Woo-variatie. De echte fouten stonden maanden stil, de onterechte afkeuringen
  (kledenwereld "Mart Visser Prosper" met kleurkeuze: 65) waren die nacht nog
  bevestigd — leeftijd scheidde de twee groepen volledig.
- onlineslaapcomfort vertaalt "Craft" als knutsel/hobby/creatief en "Gallery"
  als galerij; die staan nu in de vertaaltabel (18 terechte prijzen stonden
  daardoor sinds oktober stil).

Uitkomst op de productievoorraad: 534 → 125 afkeuringen, `--fix` verwijdert
er 60 (25 echte fouten + 35 vloerkledenvoordelig Craft/Gallery-rijen die de
winkel zonder collectienaam noemt en die de fetcher sinds 27-10 zelf niet meer
bevestigde), 65 kledenwereld-rijen blijven staan.

**Per-shop config staat in `catalog-volledig/shops.js`** (platform, merkfilter,
`getPrijs`, `detectBrand`, `sizeFromUrl`). Een nieuwe concurrent = één entry
toevoegen. De recipes zijn dezelfde als in de karpetten-suite, hergebruikt en
gegeneraliseerd over alle modellen i.p.v. 8 hardcoded.

**youlikeitwonen.nl** (Shopify, toegevoegd 2026-09-23) zet zijn eigen naam als
vendor en noemt nergens een merk. Daarvoor kent een Shopify-entry nu
`fallbackBrand` (merk voor producten zonder merkbewijs) en `productTags`
(alleen producten met die tag, hier `vloerkleed` — de winkel verkoopt ook
verf). Hun ~40 kleden zijn Eurogros op Mad Men/Bouquet na, en die voeren wij
niet. Tweede valkuil daar: één product heet "Spectrum 3333 Rechthoekig & Rond"
met kale rechthoekmaten naast "Rond 200 cm". `detectShape` op de titel zei
'rond', dus alle rechthoeken vielen weg. `productShape()` in `normalize.js`
bepaalt nu de vorm voor een variant zonder eigen vormwoord: rechthoek als die
in de titel staat, `null` (niet koppelen) bij "Rond of Ovaal". Derde valkuil:
ronde maten in meters ("Rond 2 meter doorsnede", "Rond 2,40 cm doorsnede"
= 2,40 m). `parseSize` leest een getal onder de 10 mét eenheid als meters;
zonder eenheid niet, want in een slug ("…-rond-2") is dat een volgnummer.
Eerste run: 118 prijzen, alle 118 tegen de live varianten nagelopen;
vloerkledenloods en hetdesignhuys geven met de nieuwe code exact dezelfde 2.933
rijen als ervoor, en geen enkele catalogusmaat parseert anders.

**Winkels erbij (2026-09-23): dfmwonen.nl, mooierthuis.nl (Shopify),
kledenwereld.nl, caltabellotta.nl, disena.nl (WooCommerce), plus een hercontrole van
vloerkledenvoordelig.nl** (toen nog 0 — die conclusie was fout, zie
"vloerkledenvoordelig en de Medallions" hieronder).
**mokana.nl** zit achter een Vercel Security Checkpoint (429, ook headless
Chromium komt er na 10 s niet voorbij) en valt onder dezelfde afspraak als de
Cloudflare-shops: niet omzeilen, dus niet opgenomen. Wat daarvoor nodig was,
en wat het in de bestaande voorraad blootlegde:

- **`vendorAliases`** (Shopify): dfmwonen en mooierthuis zetten de
  distributeur als vendor. Fading World, Antiquarian, Meditation e.d. staan
  daar als "Eurogros" terwijl ze bij ons onder Louis De Poortere vallen.
- **Dessinnummer alleen in de handle** (dfmwonen: "Vloerkleed Acampo Grijs
  Multicolor" → `vloerkleed-acampo-2626`). De token-drempel keek alleen naar de
  titel en miste zo 1.085 maten; handle-tokens tellen nu mee (als hele tokens).
- **"Default Title"**: product zonder opties, maat in de titel. Alleen het
  laatste " - "-segment, want `parseSize` leest "Kleur 175 - 170 x 230" als
  175×170.
- **`collection`, `pageDelayMs` en herhaalpogingen** (Shopify): mooierthuis
  geeft na ~6 snelle pagina's een 429-botcheck. Vroeger stopte het bladeren
  dan stil en leek de winkel 1.500 producten zonder één Eurogros-kleed te
  hebben (het zijn er 451). Nu: alleen `/collections/vloerkleden`, 5 s pauze,
  drie herhaalpogingen, en daarna een fout ("index is ONVOLLEDIG") in plaats
  van een stille halve index.
- **`parseSize` las "160-x-230" niet** (WooCommerce-slug), ondanks het
  commentaar. Raakte elke Woo-winkel: karpetwereld.nl leverde daardoor nul
  prijzen en levert er nu ~500.
- **Kleur per WooCommerce-variatie** (`colourIdentity` in
  `indexers/woocommerce.js`). kledenwereld.nl: één product per model met een
  Kleur × Formaat-matrix en één prijs per maat voor elke kleur
  (`attribute_kleur: ""`). Dan telt de lijst kleuren waaruit je kunt KIEZEN
  (`has_variations`), zodat een kleur die de winkel niet voert geen prijs
  krijgt. Een beschrijvend kleurattribuut telt niet: grootinvloeren zet
  "Kleur: Bruin, Taupe" op de lichtbruin-pagina.

Vier nieuwe matchguards, gemeten tegen een kopie van de volledige voorraad
(9.768 rijen): ze keuren **23 bestaande rijen** af, allemaal aantoonbaar fout,
en **geen enkele terechte**:

- **`mustNotHave`** (spiegel van `mustHave`, in `catalog.js`): bestaat naast
  "Kapiti 172" ook "Kapiti Black 172", dan is een tekst met "black" niet ons
  basismodel. Ulva 171–177 droeg bij hetdesignhuys de prijs van de Ulva
  Black-pagina's, Kapiti 171 bij karpettenkelder, Dakhla 1 die van Dakhla Hol
  1, en grootinvloeren prijsde Kapiti/Ulva met de Black-pagina.
- **`numbersCompatible` eist ons eerste dessinnummer**, niet één willekeurig
  gedeeld nummer: "Kades 4354-300" en "4309-300" delen de collectiecode 300.
- **Zonder dessinnummer bij de concurrent** (`wordsCarryIdentity`) moet een
  woord staan dat ons model van zijn naamgenoten onderscheidt
  (`distinctWords`: "white" voor Prosper 21, niet "grey" dat vier Prospers
  delen), en geen woord van een langere naamgenoot ("Prosper 65 Copper" ≠ "69
  Vintage Copper"). karpetwereld heeft per Mart Visser-kleur een pagina zonder
  nummer, en daar kwamen Indigo Grey, Grey Light en Grey Custard op de Wolf
  Grey-pagina uit. In de Shopify- en Woo-indexers (waar de modelnaam van de
  concurrent schoon is) geldt daarnaast `unexplainedWords`: hun naam mag geen
  woord bevatten dat de onze niet verklaart. Wij voeren geen Turquoise Blue, dus
  "blue" onderscheidt onze 31 Powder Blue; toch is "Prosper Turquise Blue" een
  ander kleed.
- De identiteitsopties per catalogusentry gaan via `identityOptionsFor(entry)`
  naar alle zeven aanroepplekken, zodat die niet uit elkaar lopen.

meubelcity levert daarnaast 24 rijen minder, en ook dat is terecht: Plush
voeren ze alleen in 24/55/69 en Bilal in 11/21/23, maar vroeger kregen alle
Plush- en Bilal-kleuren uit ons PIM de prijs van die pagina's.

**disena.nl** (WooCommerce, ~1.000 kleden) hernoemt het grootste deel: "Rivali
9326", "Freenvi 9210", "Ushak 8894" — echte dessinnummers, verzonnen namen.
Alleen de 78 kleden onder hun echte naam (Kapiti Black, Spectrum, Viotta,
Marshall…) zijn met zekerheid te koppelen; die leveren 272 prijzen, alle 272
live nagelopen. Om ze te vinden **bladert de Woo-indexer nu altijd de
catalogus door**, niet alleen als de merkzoekopdracht níéts oplevert: disena
zet "Louis De Poortere" in 17 titels en daardoor werden de andere ~980 kleden
nooit bekeken. **Koppelen op alleen het dessinnummer is bewust niet gebouwd:**
Eurogros hergebruikt kleurcodes over modellen heen ("Ace 6979" zou op onze
"Axil 6979" landen, "Sirla 951" én "Freoni 951" allebei op Raisa 951).

**Looptijd en tijdslimieten (2026-09-23).** De nachtelijke job start
`run.js` met een harde limiet in PHP (`competitor_pricing.scraper_timeout`,
60 min). Raakt die, dan sterft het proces en is de nacht verloren: geen
import, geen rapport. Met 33 winkels na elkaar in één proces zaten we daar
ruim boven (lokaal gemeten: 12 Shopify/Woo-winkels 71 min, maxwonen alleen 66
min door 429's). Daarom:

- **Elke winkel in een eigen kindproces** (`shop-runner.js`), 4 tegelijk
  (`SHOP_CONCURRENCY`), elk met een eigen limiet (`SHOP_TIMEOUT_MIN`, 12).
  Loopt een winkel uit, dan wordt alleen dat proces gestopt; wat hij al
  opsloeg blijft staan en de rest loopt door. `index-shops.js` en
  `fetch-prices.js` zijn zonder `--single` de regisseur, met `--single` doen ze
  één winkel. Na elke stap volgt een overzicht "Duur per winkel".
- **Totaalbudget in `run.js`** (`SCRAPER_BUDGET_MIN`, 50): indexeren moet
  klaar zijn op 60% ervan, prijzen ophalen op 90%. Winkels die dan nog lopen
  worden gestopt, nog niet gestarte overgeslagen. Zo eindigt node altijd vóór
  de PHP-limiet en wordt er altijd geïmporteerd. **Verhoog je
  `scraper_timeout`, verhoog dan ook `SCRAPER_BUDGET_MIN`** (en houd het
  eronder).
- **WooCommerce-prijzen via de Store API in batches** van 100 variaties
  (`flushPending` in `indexers/woocommerce.js`) in plaats van één
  productpagina per product. Winkels die de variaties niet in de API zetten
  (kledenwereld "elke kleur", meubelcity Plush) vallen terug op de pagina.
  Valkuil: met een lege of onbekende `include`-lijst geeft de API willekeurige
  variaties terug, dus alleen gevraagde ids tellen.
- Een gestopte winkel verliest niets: prijzen zijn sticky, en de PIM-import
  (`--prune`) verwijdert alleen wat niet meer in de SQLite staat. Hij valt wel
  op in de verversingsgraad van het rapport.

**vloerkledenvoordelig en de Medallions (2026-09-30).** vloerkledenvoordelig.nl
leverde nul prijzen, en de verklaring "hun Karpi-lijnen voeren wij niet" klopte
niet. Twee echte oorzaken:

- **De sitemap is verouderd.** `sitemap.xml?type=products` mist hun hele
  Louis De Poortere-assortiment (228 kleden), en de LDP-URL's die er wél in
  staan geven een 404. De winkel indexeert nu via het overzicht
  `alle-soorten.html?showall=true` (`listUrl`, ~1.500 kleden in één pagina).
  `fetchListUrls` maakt daarvoor relatieve links absoluut.
- **Het merkfilter miste LDP.** `brands` noemde alleen Karpi en Mart Visser.

De prijs komt nu uit de maatkeuzelijst op de productpagina
(`<option>140 x 200 (€ 395,10)</option>`). Die bevat alle maten; de maat in de
URL is alleen de voorselectie. Eerste run: 304 kleden, **1.421 prijzen** (543
LDP, 878 Karpi). 30 steekproefprijzen live nagelopen, alle 30 exact; 99% ligt
op 75–110% van onze adviesprijs. De ene uitschieter (Sisal Gold 22 90×160, €108
tegen onze €229) is echt, en ons PIM is daar vreemd: 90×160 is bij ons duurder
dan 130×190.

**Valkuil: Karpi "Hotel X" naast "X".** Ritz 23, Romain 23, Rousseau 36/62 en
Russel 62 staan er twee keer, met verschillende prijzen ("Karpi Rousseau 36"
€429,20, "Karpi Hotel Rousseau 36" €398,25). Beide passen op ons "Rousseau 36",
en de eerste indexrij won. `findUrl` (fetch-prices.js) geeft nu voorrang aan de
kandidaat met de minste naamwoorden die ons model niet verklaart
(`extraNameWords`), dezelfde regel als `unexplainedWords` in de Shopify- en
Woo-indexers.

**caltabellotta-Medallions.** Zij verkopen "Medallion Pink Flash" zonder
nummer; ons PIM kent alleen "Fading World Medallion 8261". vloerkledenvoordelig
zet naam én nummer in de URL ("fading-world-medaillon-pink-flash-8261"), en
daaruit komt `MEDALLION_COLOUR_NUMBERS` in shops.js: alle 16 Medallions die wij
voeren, plus de spelfouten van caltabellotta ("Greyjeans", "Grey Forsest").
De Woo-indexer kent daarvoor nu ook `slugAliases` (naam en permalink). De
sleutels beginnen bewust met "medallion", want "stone", "jade" en "scarlet"
zijn ook gewone kleurwoorden. caltabellotta: 19 → 34 kleden, 80 → 156 prijzen;
alle 76 Medallionprijzen tegen de Store API nagelopen, alle 76 exact.

**Brinker (november 2026).** Nieuw merk, en meteen de helft van de catalogus:
12.937 van 27.870 regels, 6.819 met vaste maat (Pallio Basic: Rustica,
Basilicaal, Ajour, Tempel; Pallio High: Atrium, Chevet, Herme, Travee, Vide,
Trullo, Trifora, Cella; Feelgood/Ensuite: Bolsena, New Berbero, Verona,
Organix, …). Tot 04-11-2026 had productie nul echte Brinker-prijzen: alleen
`n.v.t.` van de custom shops. Nu:

- **Winkels.** Erbij: **vmusvloerkleden.nl** (WooCommerce, ~800 kleden, bijna
  onze namen: "Brinker Carpets Rustica Black Warp 261"), **onlinetapijten.be**
  (Shopify, alleen de collectie `brinker-carpets`), **creatinghome.nl**
  (Shopify, één product per maat). Merk Brinker toegevoegd bij vloerkledenloods,
  hetdesignhuys, karpettenkelder, kleed.nl en vloerkledenvoordelig. Eerste run
  (na audit): vmus 4.770, vloerkledenloods 921, hetdesignhuys 112,
  vloerkledenvoordelig 66, onlinetapijten 44, creatinghome 33, kleed 28 →
  **4.878 van de 6.819 Brinker-SKU's (72%)** met minstens één prijs. Mediaan
  concurrent/advies 0,95–1,00. Afgewezen: luxevloerkleden.nl en woonexpress.nl
  (Cloudflare/403, niet omzeilen), mobielinterieur/deruijtermeubel (alleen
  "vanaf"), eijerkamp (maatprijs alleen via JS). zwartensanitair.com (Woo,
  ~300 Ensuite) bewust nog niet: outlet-prijzen van € 78 op € 391.
- **Labels als vendor.** vloerkledenloods zet "Pallio By Brinker", "Ensuite By
  Brinker" en "Brinker Feelgood" als vendor; die staan als alias in
  `BRAND_ALIASES` (→ `brinker`), waardoor hun woorden ook merkwoord zijn.
- **"Vierkant" is een rechthoek.** Brinker voert de 200x200 als aparte parent
  ("Atrium White Warp 1001 Vierkant"); de shops verkopen hem als maatoptie van
  het basismodel. `normModel` stript het woord, de vorm blijft rechthoek. Niet
  "square": dat is een dessinnaam (Lumora Square).
- **Warp.** Black/White/Sisal Warp zijn drie kleden (wel dezelfde prijs per
  maat). `warpCompatible`: noemen beide kanten een ketting, dan dezelfde.
- **Naamgenoten met hetzelfde nummer** (`twinRules`, alleen merken in
  `TWIN_BRANDS` in catalog.js = Brinker). Brinker hergebruikt kleurnummers over
  collecties: "Berbero Lungo 101" kreeg bij vloerkledenloods de prijs van "New
  Berbero 101" (€ 503 tegen € 979), "Arezzo ST 803" die van de CS-lijn ("Arezzo
  803", bij ons alleen maatwerk — de naamgenoten tellen óók maatwerk). Delen
  twee modellen merk, nummer en een woord, dan moet een woord dat alleen het
  onze heeft in de tekst staan en geen woord van de naamgenoot. **Bewust niet
  voor de andere merken:** op de productievoorraad keurde de regel daar vooral
  goede koppelingen af (ons PIM spelt "Tafraout HOL1" naast "Safi HOL 1";
  vormversies heten genormaliseerd kaal "vernon 68"). Met de huidige scope is
  de audit op de productievoorraad (22.887 echte prijzen) byte-gelijk.
- **Zonder nummer alle woorden.** Voor Brinker moet een pagina zonder
  kleurnummer elk woord van ons model noemen, ook "new" (dat sinds deze
  wijziging generiek is, anders koppelde "New Berbero 815" op "New Loop 815").
  "brinker-berbero-gold" prijsde anders New Berbero 611 op 1,9×. Pallio
  verkopen vmus/karpettenkelder als één pagina voor alle kleuren ("Herme
  Black Warp", "Pallio High Atrium in 40 kleuren"); die noemen elk woord en
  koppelen terecht aan alle kleuren (de prijs per maat is per kleur gelijk).
  karpettenkelder levert toch 0: zijn Pallio-pagina noemt "40" als getal, en
  dat botst met ons dessinnummer.
- **Echte datafouten bij vmus**: Herme 200x300 € 1.405 terwijl hun 200x250
  € 1.756 kost; Basilicaal White Warp 200x290 € 1.471 tegen € 1.287 advies.
  Live nagelopen (`data-product_variations`): het zijn de echte paginaprijzen.
  De −25%-vloer en het rapport vangen ze op.
- `excel.js` maakt nu een tabblad voor élk merk in de catalogus (vaste
  volgorde, daarna de rest); de hardgecodeerde lijst liet Brinker stil weg.

**De Munk doet niet meer mee (november 2026)** — we verkopen het merk niet
meer. `competitor_pricing.excluded_brands` (PHP-config, hele merkwaarde van de
parent, hoofdletterongevoelig) regelt het op drie plekken via
`App\Services\CompetitorBrandFilter`: de export laat ze weg (catalogus 27.870
→ 21.635 regels), de import verwijdert hun opgeslagen concurrentprijzen
bewust buiten `--prune` om (geen removal-log, geen prune-rem, geen recompute),
en `CompetitorPricingService` laat hun verkoopprijs ongemoeid — anders viel
elke De Munk-prijs zonder concurrent terug op de adviesprijs en ging die naar
de winkel. In `shops.js` zijn karpettenshop, plaisierinterieur en
vloerkledenspecialist (alleen De Munk) `retired`: niet meer gecrawld, config
bewaard in `RETIRED_SHOPS`. Bij de andere winkels is De Munk uit
`brands`/`brandKeys` gehaald. Komt een merk terug: uit `excluded_brands` halen
en de `retired`-vlag weg.

**Cloudflare-shops** (`browser: true` → bommelwonen.nl, lowikmeubelen.nl) worden
in de node-pipeline overgeslagen en via een **Playwright-spec**
(`catalog-volledig/specs/browser-shops.spec.js`, config
`playwright.volledig.config.js`, `workers:1`, deelt dezelfde SQLite-DB,
teardown herbouwt de Excel) gedraaid. De spec doet één nette paginalaad en
geeft de Cloudflare-challenge een paar seconden om vanzelf weg te vallen.
**We omzeilen de bot-bescherming bewust NIET** (geen anti-detectie-flags, geen
reload-hammering, geen IP-trucs). **Stand juni 2026: de challenge valt headless
niet weg (sitemap/productpagina's blijven op "Even geduld…")** — de spec legt
dan eerlijk `n.v.t.` vast (geen testfout, geen stille gaten). Deze shops zijn
dus simpelweg niet geautomatiseerd te scrapen; behandel ze als label-only,
zoals lowik/bommel ook in de karpetten-suite grotendeels waren.

**Shopify via een headless browser (december 2026).** Alle acht
Shopify-winkels weigerden `/products.json` aan onze HTTP-client met een 429,
ook bij één verzoek en vanaf elk IP (productie én lokaal), terwijl een
browser dezelfde URL gewoon kreeg: 9 van de 26 winkels leverden een nacht
niets en de verversingsgraad zakte naar 51%. `index-shops.js` haalt hun
pagina's nu op via `browser-http.js` (gewone headless Chromium, één
paginalaad per pagina, dezelfde pauzes en herhaalpogingen; de matching in
`indexers/shopify.js` is ongewijzigd, die krijgt alleen een andere
`getJson`). Dat past binnen de afspraak hieronder: geen anti-detectie, geen
herhaald aandringen. `playwright` is daarom een gewone dependency (de
nachtelijke run installeert `--omit=dev`), en
`pricing:run-competitor-analysis` installeert zelf de headless Chromium in
`competitor_pricing.browsers_path`. Gaat een winkel ook de browser weigeren,
dan zien we dat als `❌ … HTTP 429` in de log en niet omzeilen.

`catalog-volledig/data/` en `concurrenten-volledig.xlsx` zijn build-artefacten.

## `create_excel.py` is separate

A standalone `openpyxl` script that builds a similarly-styled workbook from **hardcoded** data — independent of the Playwright pipeline and `results.json`. It does not read scraped results; treat it as a manual/template generator, not part of `npm test`.