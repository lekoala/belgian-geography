# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the version is 0.x, a minor release may contain breaking changes; they are
listed under **Changed** or **Removed**.

## [0.5.0] - 2026-12-18

### Added

- `BelgiumLookup`: common interface implemented by both `Belgium` and
  `SqliteBelgium`, so consumers can type-hint one contract and choose the
  backend at wiring time.

## [0.4.1] - 2026-12-18

### Fixed

- `SqliteBelgium` uses the `Pdo\Sqlite` constants on PHP 8.4+ and the
  `PDO::SQLITE_*` constants only on PHP 8.3, avoiding the PHP 8.5 deprecations.
  CI now tests PHP 8.6 and fails on PHP warnings and deprecations.

## [0.4.0] - 2026-12-18

### Added

- Optional read-only SQLite backend: `SqliteBelgium::load()` exposes the same
  lookup API as `Belgium` from `resources/belgian-geography.sqlite`, without
  loading the PHP snapshot into memory. It requires `ext-pdo_sqlite` only when
  used; the PHP backend remains the default.
- `tools/update-data.php` generates the SQLite snapshot together with the PHP
  segments (new `--output-sqlite` option, defaulting to
  `belgian-geography.sqlite` next to `municipalities.php`).

### Fixed

- The lazy `Belgium::load()` backend finalizes only the index it just built
  instead of finalizing both indexes twice when municipalities and postal
  places are loaded separately.

## [0.3.1] - 2026-12-18

### Changed

- The generated snapshot is split into `resources/municipalities.php` and
  `resources/postal_places.php`. `Belgium::load()` loads it lazily: municipality
  lookups only read the municipality segment, while postal places are read on
  the first postal lookup. The legacy combined snapshot format (`data.php`)
  remains supported for custom snapshots and `new Belgium($data)`.
- `tools/update-data.php` stages the segmented snapshot files and centers before
  renaming them into place, reports rollback failures, and stamps every
  generated segment with a shared `meta.snapshot_id`. The loader rejects
  postal places or centers belonging to another snapshot. `--output` now
  defaults to `resources/municipalities.php` and `--output-postal` defaults to
  the sibling `postal_places.php`.

### Data

- BeST snapshot and municipality centers refreshed (2026-12-18).
- BeST typo fixes: 1360 `Malèves-Sainte-Marie-Wastinnes` is now
  `Malèves-Sainte-Marie-Wastines`; 4540 `Ombret` is now `Ombret-Rawsa`.
- New BeST localities: 4960 `Xhurdebise`; 6671 `Cierreux` and `Honvelez`.
- Municipality centers moved by a few meters (median 1.3 m, largest shift 69 m
  for Thuin, 56078). One stray address point was ignored for 25014.

## [0.3.0] - 2026-11-05

### Data

- BeST snapshot and municipality centers refreshed (2026-11-05).
- BeST now publishes the German name of Bastogne as `Bastogne` instead of
  `Bastnach`; `Bastnach` is kept as a search alias.
- 6860 `Les Fosses` is now spelled `Les Fossés` (BeST fix).
- The centers of Sainte-Ode (82038), Faimes (64025) and Olne (63057) were 70 to
  140 km off because of wrong address coordinates in the previous export; they
  are now correct. Other centers moved by a few meters.

### Fixed

- The data generator trims underscores around BeST labels: every address of
  4020 carried `Liège_` in the November 2026 export.
- The data generator keeps the most frequent spelling of a locality (ties
  broken on the spelling itself) instead of the last one read, so a single
  mistyped address can no longer rename a locality, and the result does not
  depend on the order of the rows.
- Municipality centers ignore address points farther than 30 km from the
  municipality's median point: a wrong coordinate inside Belgium's bounding box
  can no longer pull a center away. `tools/update-data.php` lists the ignored
  points (6 single addresses in the November 2026 export).

### Added

- `resources/former.php`: former municipalities absorbed by the 2019 and 2025
  mergers (Borgloon/Looz and Tongeren/Tongres into Tongeren-Borgloon, Borsbeek
  into Antwerpen, Galmaarden/Gammerages, Gooik and Herne into Pajottegem, …).
  Their names are searchable like aliases, so `municipalityByName('Borgloon')`
  resolves to `73111`, and they never shadow a current BeST name.
- `Municipality::$formerNames`: names of the former municipalities merged into a
  municipality. `name()` / `displayName()` never return them.
- `Municipality::localLocale()` and `Municipality::localName()`: locale and name
  of the municipality's language area (`nl` in Flanders, `fr` in Wallonia, `de`
  in the nine German-speaking municipalities, `null` in bilingual Brussels).
  The German-speaking municipalities are listed in `Municipality::GERMAN_SPEAKING`.
- `Belgium::centerForPostalCode($code, ...$preferredNames)`: approximate center of
  a postal code. For codes shared by several municipalities (1040, 1050, 1060),
  the first municipality matching one of the given names (current name, alias,
  former name or locality name) is used.
- French exonyms of Flemish municipalities as search aliases: `Ardoye`,
  `Beringue`, `Coxyde`, `Hautem-Saint-Liévin`, `Laethem-Saint-Martin`, `Le Coq`,
  `Puers-Saint-Amand`, `Saint-Laurent`, `Thourout`, `Wavre-Sainte-Catherine`,
  `Wervicq`.
- Missing locality names: French names of the Heuvelland localities (Dranoutre,
  Locre, Neuve-Église, Westoutre, Wulverghem, Wytschaete) and Dutch names of
  the Enghien localities (Lettelingen, Mark).

### Changed

- `resources/places.php` can now complete a BeST place: a row that shares a name
  with a BeST place of the same postal code and municipality fills the locales
  BeST leaves empty, and never overrides a BeST name. Before, such a row was
  ignored.
- `Belgium::placeLabel()` also fixes the case of localities BeST publishes in
  capitals when they do not match the municipality name: the spelling of a
  former municipality is reused (1540 `HERNE` → `Herne`), other names are shown
  in title case (`BEVEREN-WAAS` → `Beveren-Waas`), and acronyms such as `SHAPE`
  are kept. `PostalPlace::name()` still returns the source spelling.

## [0.2.1] - 2026-09-22

### Added

- `resources/places.php`: supplementary postal places that BeST does not
  publish, starting with the Brussels localities 1020 Laeken/Laken,
  1120 Neder-Over-Heembeek and 1130 Haren. They are ordinary `PostalPlace`
  objects of the City of Brussels, never municipalities. A supplement can only
  name a locality of an existing BeST postal code / municipality relation.
- Search aliases for the short forms of Brussels municipalities: `Molenbeek`,
  `Saint-Josse`, `Sint-Joost`.

## [0.2.0] - 2026-09-22

### Added

- Approximate municipality centers (`Municipality::$coordinates`), computed as
  the mean of current BeST address points and shipped in the generated
  `resources/centers.php` companion.
- Province and region centers (`Province::$coordinates`, `Region::$coordinates`),
  recomposed as the barycenter of their municipalities weighted by address count.
- `Coordinates` value object.
- The data generator refuses inconsistent BeST data (a municipality in two
  regions, or with two different names in the same locale).
- The snapshot files (`data.php` and `centers.php`) are written as one unit and
  restored if a write fails.

### Changed

- `displayName()` on `LocalizedName`, `Province` and `Region`, and
  `Belgium::placeLabel()`, only use the requested locale and the explicit
  fallbacks, and return `null` when none is available. Before, they fell back to
  the first known name (or to the Dutch name).
- `Province::displayName()` and `Region::displayName()` now return `?string`.
- `centers.php` is only read next to the loaded snapshot, never from the packaged
  resources: a custom snapshot without its own centers has no coordinates.
- Aliases are documented as search aliases, not names of record.
- The generated snapshot no longer contains a `generated_at` timestamp, so
  regenerating unchanged data gives an identical file.

### Removed

- `LocalizedName::first()`.

## [0.1.0] - 2026-09-22

### Added

- First release: current Belgian municipalities (NIS code, region, French, Dutch
  and German names), postal codes and their localities, generated from the
  FPS BOSA BeST Address exports.
- Accent- and case-insensitive lookups by name (`municipalityByName()`,
  `municipalitiesByName()`, `postalPlacesByName()`) and by postal code.
- Provinces and regions with trilingual names, and lookups between
  municipalities, postal codes, provinces and regions.
- `resources/aliases.php`: search aliases missing from BeST (`Brussels`,
  `Antwerp`, `Ghent`, `Aerschot`, `Arel`, `Tongres`, …).
- `Belgium::placeLabel()` to display a locality with its municipality's spelling.
- `Normalizer::key()` to build URL slugs that resolve with the name lookups.
- Data update tool (`tools/update-data.php`).
