# AGENTS.md

Rules an AI agent (or a new contributor) follows in this repository.

## The plugin is a client

- Stackin issues the document. The plugin never builds or signs XML, never talks to the SEFAZ and never stores a certificate. A missing fiscal rule is built in the API, not here.
- Talk to Stackin only through the public API and the prefixed PHP SDK (`Stackin\WooCommerce\Vendor\Stackin\*`). Never import `Stackin\*` or `GuzzleHttp\*` from `vendor/`: those copies exist for development and are not in the package.
- Never promise what does not exist. A screen, option, description or readme line ships in the same pull request as the behaviour behind it.

## Code

- No comments that narrate the code, explain a choice, cite a source or an issue, or draw a banner. The reason goes in the commit message and the pull request. A short WordPress docblock is fine.
- Airy bodies: a blank line before and after `if`, `for`, `foreach`, `while`, `switch` and `try`, and before the closing `return` or `throw` of a body with three or more statements. No blank line right after a block header.
- Orders are read and written through the WooCommerce CRUD API (`wc_get_order`, `get_meta`, `update_meta_data`, `save`), never `get_post_meta`: the plugin supports custom order tables.
- Every form handler checks the capability and a nonce, sanitizes the input and escapes the output. SQL goes through `$wpdb->prepare`. No `eval`, no `exec`.
- User-facing strings are in English and go through the text domain `stackin-nfe-for-woocommerce`. A new or changed string goes to `languages/stackin-nfe-for-woocommerce.pot` and to the Brazilian Portuguese `.po`, and the `.mo` is compiled again with `msgfmt`.
- Never commit a secret. Tokens, keys and buyer data stay out of logs, order notes, exceptions and fixtures.

## WordPress

- [docs/WORDPRESS_STANDARDS.md](docs/WORDPRESS_STANDARDS.md) lists the rules of the Plugin Handbook and of the plugin directory. Read the section of what you change, and update its row when the change alters how the plugin meets it.

## Flow

- Branches are `<kind>/<issue>[-slug]` from `develop`; commits follow Conventional Commits; one pull request per issue.
- Pull requests are merged only with green CI.
