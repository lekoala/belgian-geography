# Belgian Geography

Small, framework-agnostic PHP reference library for current Belgian municipalities,
postal codes and multilingual place names.

It is intentionally **not** an address/geocoder library. Use Google Maps, BeST or
another geocoder when you need street-level addresses. This package answers the
smaller questions applications repeatedly need to solve locally:

- Which municipality has this NIS code?
- What is its current French, Dutch or German name?
- Does `Namen` mean the same municipality as `Namur`?
- Which municipalities can occur under postal code `1040`?
- Which postal place corresponds to `Jambes`?

## Design

The default runtime has no framework, database or HTTP dependency. It ships a
compact PHP snapshot generated from the weekly **FPS BOSA BeST Address** exports.
An optional read-only SQLite snapshot is available for processes that prefer
selective queries without loading the PHP corpus; it requires `ext-pdo_sqlite`
only when used. Both backends implement the same `BelgiumLookup` contract.

Municipality identity is the **NIS code**, never a localized name or a postal code.
French/Dutch/German BeST names are indexed as equivalent lookup names.

On top of the generated snapshot, `resources/aliases.php` holds a minimal,
versioned layer of **search aliases** the BeST snapshot does not contain: English
usage that differs from the native name (`Brussels`, `Antwerp`, `Ghent`), plus
French/Dutch/German search spellings (`Aerschot`, `Arel`, `Tongres`, …). These are
lookup helpers, never names of record: municipality identity and current names
come from BeST alone. Statbel 2025, for instance, publishes `24001` as *Aarschot*
in NL and FR, and `73111` as *Tongeren-Borgloon* / *Tongres-Looz*, so `aerschot`
or `tongres` remain search aliases rather than current names. An entry is kept
only when it is a plausible search spelling *and* missing from BeST (verified with
`tools/check-alias-coverage.php`); at load time a search alias never shadows a
current BeST name, and one already covered by BeST is simply inert. French
exonyms of Flemish municipalities (`Coxyde`, `Thourout`, `Wervicq`, …) are names in
another language and are kept. Archaic Dutch spellings (`blankenberghe`,
`calmpthout`, `rethy`, …) stay out: historical SEO slugs such as an obsolete
spelling belong to the application that served them, not to a current Belgian
reference library.

`resources/former.php` lists the **former municipalities** absorbed by the 2019
and 2025 mergers (Borgloon/Looz and Tongeren/Tongres into Tongeren-Borgloon,
Borsbeek into Antwerpen, …). Their names are searchable like aliases and never
shadow a current BeST name, so `municipalityByName('Borgloon')` resolves to
`73111`; they are exposed as `Municipality::$formerNames` and never returned by
`name()`.

`resources/places.php` is a second, even smaller hand-maintained layer of
**supplementary postal places**: current localities BeST does not restitute
through its `postname_*` fields. For 1020, 1120 and 1130 BeST only publishes
`BRUXELLES/BRUSSEL`, while the City of Brussels and bpost identify these postal
areas as Laeken/Laken, Neder-Over-Heembeek and Haren. These are real
`PostalPlace` objects, not aliases, and never municipalities. A supplement may only
name a locality of a postal code / municipality relation BeST already has. The same
file also completes BeST places with the names BeST leaves empty: French names of
Flemish localities (8958 Loker / Locre) and Dutch names of Walloon ones (7850
Petit-Enghien / Lettelingen). A row that shares a name with a BeST place only fills
its empty locales and never overrides a BeST name, so a BeST fix makes it inert.

## Install

```bash
composer require lekoala/belgian-geography
```

Requires PHP 8.3+. The optional SQLite backend requires `ext-pdo_sqlite` when used.

## Usage

The examples below use the default PHP backend, `Belgium::load()`.
`SqliteBelgium::load()` provides the optional SQLite backend; both implement
`BelgiumLookup`.

```php
use LeKoala\BelgianGeography\Belgium;

$be = Belgium::load();

$liege = $be->municipalityByName('Luik');
echo $liege?->nisCode;    // 62063
echo $liege?->name('fr'); // Liège

echo $be->municipalityByName('Liege')?->name('de'); // accent-insensitive lookup

$namur = $be->municipalityByName('Namen');
echo $namur?->name('fr'); // Namur

$postcode = $be->postalCode('1040');
foreach ($postcode?->places() ?? [] as $place) {
    echo $place->municipalityNisCode;
}

foreach ($be->postalPlacesByName('Jambes') as $place) {
    echo $place->postalCode; // 5100
}

foreach ($be->postalPlacesByName('Koolkerke') as $place) {
    echo $place->postalCode; // 8000, sub-municipality of Brugge
}

$laeken = $be->postalPlacesByName('Laeken')[0]; // supplementary place, see Design
echo $laeken->postalCode;          // 1020
echo $laeken->municipalityNisCode; // 21004, City of Brussels
$be->municipalityByName('Laeken'); // null: a locality, not a municipality

foreach ($be->postalCodesForRegion('BE-BRU') as $postalCode) {
    echo $postalCode->code; // 1000, 1020, 1030, …
}

echo $be->provinceForMunicipality('62063')?->isoCode; // BE-WLG
echo $be->province('BE-VWV')?->name('en'); // West Flanders

echo $be->regionForMunicipality('21004')?->name('fr'); // Bruxelles
echo $be->provinceForMunicipality('21004');            // null: Brussels is a region, not a province

// Name in the language of the municipality's area: nl in Flanders, fr in
// Wallonia, de in the nine German-speaking municipalities, null in Brussels.
echo $be->municipality('38014')?->localName(); // Koksijde
echo $be->municipality('63040')?->localName(); // Kelmis

// Fallback-aware label for UI: only the requested locale and the explicit
// fallbacks are used (name() stays strict, and no implicit locale is added):
echo $be->municipality('92094')?->displayName('de', 'fr'); // Namur

echo json_encode($be->municipality('92094'));
// {"nisCode":"92094","region":"BE-WAL","names":{"nl":"Namen","fr":"Namur","de":"Namur"},"coordinates":{"latitude":50.42305,"longitude":4.77892}}
```

### Optional SQLite backend

`Belgium::load()` is the default: it keeps the PHP snapshot in memory for
repeated queries. When a process only needs a few selective lookups,
`SqliteBelgium::load()` queries the packaged read-only SQLite snapshot instead,
without loading the PHP corpus into memory:

```php
use LeKoala\BelgianGeography\SqliteBelgium;

$be = SqliteBelgium::load(); // resources/belgian-geography.sqlite
echo $be->municipalityByName('Luik')?->nisCode; // 62063
echo $be->postalPlacesByName('Jambes')[0]->postalCode; // 5100
```

Both backends implement `BelgiumLookup` and return the same model objects
(`Municipality`, `PostalCode`, `Province`, etc.). Type-hint the contract in
application services and choose the backend at wiring time:

```php
use LeKoala\BelgianGeography\BelgiumLookup;

final class GeographyService
{
    public function __construct(private BelgiumLookup $geography) {}
}
```

### Centering a map

Every municipality exposes an approximate center so a map can be centered without
geocoding anything. Province and region centers are recomposed from the same
points:

```php
$city = $be->municipalityByName('Luik');
echo $city?->coordinates?->latitude;  // 50.63…
echo $city?->coordinates?->longitude; // 5.58…

$be->province('BE-VAN')?->coordinates; // approximate province center
$be->region('BE-WAL')?->coordinates;   // approximate region center
```

Each point is an **approximate municipality center derived from current BeST
address points**: the arithmetic mean of the addresses' WGS84 coordinates,
rounded to 5 decimal places. Province and region centers are the same barycenter
of every underlying address, weighted by each municipality's contributing address
count. They are meant to place a marker or fit a view — not a cadastral,
administrative or geometric centroid, and still not an address/geocoder.

A postal code has no center of its own: `centerForPostalCode()` returns the
center of one of its municipalities. Only 1040, 1050 and 1060 are shared (City of
Brussels and Etterbeek, Ixelles or Saint-Gilles), so pass the name the user
searched to pick the right one. Current names, aliases, former names and locality
names of the code all match; without a match, the first municipality is used:

```php
$be->centerForPostalCode('1050', 'Ixelles'); // center of Ixelles, not of the City of Brussels
$be->centerForPostalCode('8670');            // center of Koksijde
```

### Searching names: one result or several

For user-facing search, resolve against `municipalitiesByName()` and handle the
three cases — none, one, several. `municipalityByName()` is a convenience that
returns `null` on **ambiguity**, which is not the same as "not found", so don't
present it as an empty result:

```php
$matches = $be->municipalitiesByName('Saint-Nicolas');

// Ambiguous: 46021 (Sint-Niklaas, FR search alias) and 62093 (Liège).
foreach ($matches as $municipality) {
    $province = $be->provinceForMunicipality($municipality->nisCode);
    echo $municipality->displayName('fr')
        . ' (' . $municipality->name('nl') . ') — ' . $province?->name('fr') . PHP_EOL;
}
// Saint-Nicolas (Sint-Niklaas) — Flandre orientale
// Saint-Nicolas (Saint-Nicolas) — Liège

echo $be->municipalityByName('Namen')?->nisCode; // 92094 (single match)
```

### Display labels

Search is case- and accent-insensitive. For presentation, `placeLabel()` reuses
the municipality spelling when the locality name is the same word as its
municipality in the same locale, then the spelling of a former municipality merged
into it (1540 `HERNE` → `Herne`). Any other name BeST publishes in capitals is
shown in title case (`BEVEREN-WAAS` → `Beveren-Waas`), acronyms such as `SHAPE`
aside; mixed-case names keep the source spelling. The raw source label stays
available through `name()` / `displayName()`:

```php
$halle = $be->postalPlacesByName('Halle')[0]; // postal code 1500
echo $halle->name('nl');                     // HALLE — source spelling
echo $be->placeLabel($halle, 'nl');          // Halle — municipality spelling

// A locality whose name differs from its municipality keeps the source graphy:
// 2980 "Halle" is a locality of the municipality of Zoersel.
```

### Resolving URL slugs

`Normalizer::key()` is the canonical slug function: it lowercases, folds accents
and drops spaces/punctuation. Generate slugs with it and resolve them with the
name lookups — so `/city/liege` finds `Liège`, and `/city/luik` finds the same
municipality:

```php
use LeKoala\BelgianGeography\Normalizer;

Normalizer::key('Liège');               // "liege"
Normalizer::key('La Roche-en-Ardenne'); // "larocheenardenne"

$be->municipalityByName('liege')?->nisCode; // 62063
$be->municipalityByName('luik')?->nisCode;  // 62063
```

`municipalityByName()` is an exact normalized match (not a prefix) and returns
`null` on ambiguity; a slug route should distinguish the three cases:

```php
$matches = $be->municipalitiesByName($slug);

if ($matches === []) {
    // 404
} elseif (count($matches) === 1) {
    // single city page
} else {
    // disambiguate, e.g. "saint-nicolas" -> 46021 / 62093
}
```

Locality slugs resolve through `postalPlacesByName()`. If the route must also
accept sub-municipalities, fall back to it and use the locality's municipality:

```php
$city = $be->municipalityByName($slug); // null when unknown or ambiguous
if ($city === null) {
    $place = $be->postalPlacesByName($slug)[0] ?? null;
    $city = $place === null ? null : $be->municipality($place->municipalityNisCode);
}
```

### Important: postal codes are not municipality IDs

The model intentionally keeps postal codes and municipalities separate. Their relation
is not globally one-to-one; Brussels contains real exceptions where the exact address
matters. `municipalitiesForPostalCode()` therefore returns a list.

## Data model

The public model is deliberately small:

- `Municipality`: NIS code, region code, multilingual names, names of the former
  municipalities merged into it, and `localName()` (name in the area's language)
- `PostalCode`: a four-digit code and its current postal places
- `PostalPlace`: postal code + municipality + multilingual locality/postal name
- `Province`: ISO 3166-2 code, region code, trilingual names (`nl`, `fr`, `en`)
- `Region`: ISO 3166-2 code and trilingual names (`BE-VLG`, `BE-BRU`, `BE-WAL`)
- `LocalizedName`: current names keyed by `nl`, `fr`, `de`
- `Coordinates`: optional WGS84 latitude/longitude of an approximate center

The snapshot stores a region once per municipality. A locality carries no region
of its own: `PostalPlace::$region` is derived from the referenced municipality at
load time, and a locality that references an unknown municipality is rejected.

The generated snapshot is split into two internal, versioned files
(`schema_version`): `resources/municipalities.php` holds the municipalities and
`resources/postal_places.php` holds the postal places. Both use compact tuples —
a municipality is `[region, names]`, a locality is
`[municipality NIS code, names]` — and the layout is **not** a public contract.
Always read generated snapshots through `Belgium`, `SqliteBelgium` or the
`BelgiumLookup` contract; their objects and JSON are stable.

`Belgium::load()` is lazy: municipality lookups read only
`resources/municipalities.php`, while `resources/postal_places.php` is read on
the first postal lookup. The legacy combined format, with both sections in a
single `data.php`, remains supported for custom snapshots.

Generated segments share a deterministic `meta.snapshot_id`. When it is present,
the loader rejects a `postal_places.php` or `centers.php` from another snapshot,
so a reader cannot silently mix generations while the files are being replaced.

`resources/belgian-geography.sqlite` is an optional, internal read-only SQLite
rendering of the same snapshot for `SqliteBelgium`. Its schema is an internal
storage detail, not a public contract; use the `SqliteBelgium` API.

Regions are represented by `BE-VLG`, `BE-BRU` and `BE-WAL`. There are exactly
**ten provinces** (`BE-VAN`, `BE-VWV`, …) derived from NIS prefix ranges; the
Brussels-Capital Region is a region, **not** a province, so
`provinceForMunicipality('21004')` returns `null` while
`regionForMunicipality('21004')` returns `BE-BRU`. Every model exposes
`toArray()` / `JsonSerializable`, plus an explicit-fallback `displayName()`
next to the strict `name()`: only the requested locale and the given fallbacks
are considered, and an unmatched request returns `null` (no implicit locale).
Combined BeST postal labels (`BRUGGE/Koolkerke`) are split so every locality —
including sub-municipalities — resolves to its municipality and postal code.
Locality label casing is preserved from the source: BeST publishes some Flemish
`postname_*` values in all caps (`HALLE` for postal code `1500`, whose
municipality is `Halle`). The library does not rewrite proper names; all lookups
are case- and accent-insensitive, and `placeLabel()` offers a cleaned display
label (see Display labels).
Street-level addresses and geocoding remain out of scope for v0.x: the library
only ships an approximate municipality center (see Centering a map).

### Coordinates companion

`resources/municipalities.php` stays the raw derived BeST municipality snapshot
and carries no computed coordinate. Approximate municipality centers live in a
separate generated companion, `resources/centers.php`, with its own
`schema_version`:

```php
'municipalities' => [
    '11002' => [51.214_72, 4.419_97, 344_247], // latitude, longitude, address count
],
```

It is optional and **local to the snapshot**: centers are read from the
`centers.php` sitting next to the loaded `municipalities.php` (or legacy
combined snapshot), never from the packaged fallback. A snapshot copied
elsewhere without its sibling `centers.php` therefore yields `null` coordinates,
even with packaged references enabled — while the package ships centers for
every municipality. The address count is internal — it lets the province and
region centers be recomposed as the barycenter of the underlying addresses at
load time. The municipality snapshot must never contain computed data.

### Partial / custom snapshots

`Belgium::load()` lazily loads the packaged segmented snapshot. A path to a
segmented snapshot (`municipalities.php`, with the sibling `postal_places.php`
read on demand) is also loaded lazily; a path to a legacy combined snapshot
(for example `data.php`) is still accepted and loaded eagerly.
`Belgium::load($path, usePackagedReferences: false)` loads a snapshot without
falling back to the packaged `aliases.php` / `former.php` / `places.php` / `provinces.php` / `regions.php`.
Companion files placed next to the snapshot are still loaded. This keeps
fixtures and partial datasets (which may not contain every municipality the
packaged alias layer references) loadable; with the default `true`, those
packaged references apply. The generated `centers.php` is the exception: it is
only ever read next to the snapshot, so it never leaks across snapshots.

## Updating the bundled data

Source checkouts can regenerate `resources/municipalities.php`,
`resources/postal_places.php`, the `resources/centers.php` companion and the
optional `resources/belgian-geography.sqlite` directly from the three weekly
BOSA CSV archives:

```bash
composer data:update
```

`tools/` is excluded from the Composer dist, so this is a maintainer command for
source checkouts only — consumers use the snapshot shipped in the package. The
updater downloads (and generates the SQLite file at `--output-sqlite`,
defaulting to `belgian-geography.sqlite` next to `municipalities.php`):

- `openaddress-bevlg.zip`
- `openaddress-bebru.zip`
- `openaddress-bewal.zip`

It scans only current address rows from `openaddress-be*.csv` to derive the
compact municipality relation written to `resources/municipalities.php` and the
postal-place relation written to `resources/postal_places.php`, and separately
aggregates the `EPSG:4326` address points into the approximate municipality
centers written to `resources/centers.php` (out-of-range points are ignored).
The optional SQLite file mirrors the same snapshot and companions. It discards
street and house-number data. Large BeST source files never become part of the
Composer package.

`ext-zip` is needed only for this maintainer command, not at runtime.

To regenerate from archives already downloaded locally:

```bash
php tools/update-data.php --source-dir=/path/to/archives
```

## Why derive from addresses?

BeST correctly models municipality and postal information as separate objects. In
particular, the relation is many-to-many in some Brussels cases. Reading the current
address relations at build time preserves that reality while allowing the published
runtime dataset to remain tiny.

For locality labels, the generator consumes the current flat BOSA/OpenAddresses `postname_*` fields. Those fields already incorporate the regional fallback used by BeST (including municipality parts where applicable); when no postal label is present, the municipality names are used. Combined labels such as `BRUGGE/Koolkerke` are split into individual localities.

## Data provenance

The source exports are published by FPS BOSA from the authentic regional address
registers and are refreshed weekly. Generated data records its source URLs and
SHA-256 hashes; the PHP segments and centers are deterministic — identical
archives produce byte-identical output, so no generation timestamp is stored.
The SQLite snapshot is deterministic for a given SQLite library version.

See [DATA-LICENSE.md](DATA-LICENSE.md) for attribution and data licensing.

## Scope

This package intentionally does **not** provide:

- street/address autocomplete,
- geocoding,
- exact geometry: only an approximate municipality center (and province/region
  centers recomposed from it) is provided, never polygons, bounding boxes,
  distances or cadastral coordinates,
- a curated list of reference names: only search aliases, former municipality
  names and missing locality names are added, never municipality names of record,
  and old/archaic spellings stay out (see Design).

Those concerns can be added by separate packages or application code if a real use case
appears. The goal here is a boring, reliable Belgian reference layer.
