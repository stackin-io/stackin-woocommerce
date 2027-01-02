# Changelog

## v0.5.1 — 2027-01-02

### Bug Fixes
- **release:** set the plugin version to 0.5.1

## v0.5.0 — 2027-01-02

### Features
- **products:** sync product edits, add new store products, draft inactive items (#104)
- **catalog:** link a product to one item per company and environment (#103)

## v0.4.0 — 2027-01-02

### Features
- **images:** sincroniza as imagens dos produtos com o catálogo nos dois sentidos (#98) (#99)
- **privacy:** export and erase personal data with the WordPress tools (#89)

## v0.3.1 — 2027-01-01

### Bug Fixes
- **release:** set the plugin version to 0.3.1 (#94)

## v0.3.0 — 2027-01-01

### Features
- **admin:** show the authorized NF-e and download the DANFE on the order screen (#88)

### Bug Fixes
- **security:** mask a buyer name with accents in any letter case (#22) (#87)

### Docs
- **submission:** reflect that the plugin issues the NF-e of paid orders (#35) (#86)

## v0.2.3 — 2026-12-30

### Bug Fixes
- **invoice:** tell the panel which products hold an order (#80) (#81)

## v0.2.2 — 2026-12-30

### Bug Fixes
- **webhook:** issue and retry the orders the panel asks for (#72) (#74)

## v0.2.1 — 2026-12-30

### Features
- **i18n:** ship the Brazilian Portuguese translation in the plugin (#70) (#71)

## v0.2.0 — 2026-12-30

### Features
- **invoice:** look again at held orders and issue by hand (#13) (#64)
- **invoice:** issue the NF-e of paid orders (#12) (#63)
- **invoice:** map an order to the NF-e request (#11) (#62)

### Bug Fixes
- **invoice:** explain a CFOP of another destination and set 0.2.0 (#65) (#66)

### Docs
- **readme:** the download link serves the newest release (#59) (#60)

## v0.1.0 — 2026-12-29

### Features
- **order:** report every order to the integrations panel (#16) (#52)
- **checkout:** ask for CPF, CNPJ and state registration in both checkouts (#8) (#49)
- **buyer:** read CPF, CNPJ and state registration from Brazilian Market (#7) (#48)
- **webhook:** receive the signed deliveries of Stackin (#6) (#47)
- **panel:** list the store in the Stackin panel with its webhook endpoint (#5) (#45)
- **connection:** connect the store to Stackin with OAuth2 and PKCE (#4) (#39)
- **plugin:** scaffold with HPOS declaration and prefixed SDK (#1) (#30)

### Bug Fixes
- **security:** refuse a replayed delivery and keep the API key out of dumps (#53)
- **plugin-check:** fail on warnings and clear the four of the database lock (#51)

### Docs
- **readme:** complete the wordpress.org listing and the submission guides (#20) (#55)
- list the WordPress standards and close the first gaps (#44)
- make the repository docs self-contained for public release (#36)
- describe the setup, the limits and the release flow (#24) (#33)
- skill references
- README stub

### Tests
- **harness:** wp-env sites, order factories, fake Stackin and signed webhooks (#3) (#31)

### Build
- **quality:** add lint, PHPCS, PHPStan and Plugin Check scripts (#2) (#32)

### CI
- **release:** check the package and publish it on wordpress.org from a version tag (#54)
- run the checks on GitHub Actions (#41)

One section per release, in the format of [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- The main image and the gallery of the products in the catalog sync with their items at Stackin, both ways: with a button in the settings tab, and automatically when the images of a product change in the store or it enters the catalog, if the merchant chooses it. What was not synced appears in the tab with the reason.

### Fixed

- A copy of a product no longer shares the item of the original at Stackin.

## [0.2.0] - 2026-12-29

### Added

- The NF-e of an order is issued when the order is paid, with a key that keeps a repeated request from issuing twice. An unanswered request goes again for a few hours, and the result comes from Stackin by webhook or by reading. The settings tab chooses when to issue, the address and the series.
- An order that cannot be issued says why, in its notes and in the Stackin panel.
- Issue NF-e now and Try the NF-e again in the actions of the order, and in the bulk actions of the list of orders in both storages.
- A second look at the orders that wait for a correction, eight times over about two days.
- The reason of a rejection comes from what Stackin explains about it.
- A product sold for the first time enters the catalog of the company at Stackin, without fiscal codes.
- A CFOP that does not fit the state of the buyer says how to correct it.

## [0.1.0] - 2026-12-29

### Added

- Orders of a connected store in the Stackin panel, with their number and status, sent in the background after each change and tried again when Stackin does not answer. A new title of the site is sent soon after the change.
- CPF or CNPJ, state registration, number and neighborhood in the classic and in the block checkout of a connected store, checked on the server, with a setting that makes the CPF or CNPJ optional. The fields of Brazilian Market on WooCommerce are read, not duplicated.
- Signed webhook route, `POST /wp-json/stackin/v1/webhook`. Disconnecting the store in the Stackin panel now ends the connection here.
- The connected store appears in the integrations of the company at Stackin, with a webhook address of its own. Deactivating or deleting the plugin removes both.
- Settings tab that connects the store to one Stackin company through OAuth2 with PKCE, or through `STACKIN_API_KEY` in `wp-config.php`, and shows the environment and whether the company can issue an NF-e.
- Plugin foundation: requirement notices, compatibility with high-performance order storage and with the cart and checkout blocks, and the Stackin PHP SDK under the plugin's own namespace.
- The package has the translation template, in `languages/`.

### Security

- A webhook delivery that was captured is refused under another delivery id, because the id is not part of the signature.
- `STACKIN_API_KEY` stays out of a dump of the plugin's objects.
