# Changelog

One section per release, in the format of [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
