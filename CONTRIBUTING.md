# Contributing

## Setup

You need PHP 8.1 or later and Composer. The tests also need Node 20 or later and a running Docker.

```bash
composer install
npm install
composer build
```

`composer prefix` writes `vendor-prefixed/`, the copy of the Stackin SDK and its dependencies that the plugin loads. Run it after every dependency change; without it the plugin only shows a notice. `composer build` does the same and writes the installable package to `build/`.

## Checks

| Command | What it runs | Needs |
|---|---|---|
| `composer lint` | PHP syntax of every file | |
| `composer phpcs` | WordPress-Extra, WordPress-Docs and PHP 8.1 compatibility | |
| `composer phpcbf` | fixes what PHPCS can fix | |
| `composer phpstan` | static analysis, level 8, with WordPress and WooCommerce stubs | `composer prefix` |
| `composer check` | lint, phpcs and phpstan | `composer prefix` |
| `composer build` | writes the package and refuses it when a development file is in it, a needed file is missing or the versions differ | |
| `composer publish-dry-run` | the same, then rehearses the release in a temporary local Subversion repository | Subversion |
| `composer plugin-check` | builds the package and runs the wordpress.org Plugin Check on it | Docker |

Each one exits with an error when it finds one. Plugin Check skips `vendor-prefixed/`, its default for bundled libraries.

GitHub Actions runs on every pull request into `develop` and `master`: `composer check` on PHP 8.1 and 8.5, the tests on the latest, the previous and the minimum site, each with HPOS and with the posts table, Plugin Check, the package check with the dry run of the release, the Conventional Commits check and the git-flow check. The same commands run locally; `composer test`, `composer test:minimum` and `composer plugin-check` need Docker.

## Tests

```bash
composer test            # latest WordPress and WooCommerce, PHP 8.5
composer test:previous   # WordPress 7.1, WooCommerce 11.3, PHP 8.3
composer test:minimum    # WordPress 6.5, WooCommerce 8.9, PHP 8.1
```

Each command starts its own site with `@wordpress/env` and runs the suite twice: orders in the custom tables (HPOS), then in the posts table. PHPUnit options go after `--`, such as `composer test -- --filter FakeStackin`.

No test reaches the network. The support classes are in `tests/Support`:

| Class | Use |
|---|---|
| `OrderFactory` | products and orders through the WooCommerce CRUD API |
| `FakeStackin` | answers the SDK from a queue and records its requests; `will_answer_with()` replays an answer from `tests/fixtures/api` |
| `SignedWebhook` | a webhook delivery signed the way the API signs it, as a `WP_REST_Request` |

Stop the sites with `npx wp-env stop --config .wp-env.latest.json`, `--config .wp-env.previous.json` and `--config .wp-env.minimum.json`.

## Flow

1. Start a `<kind>/<issue>[-slug]` branch from `develop`, such as `feature/42-settings`.
2. Commit with [Conventional Commits](https://www.conventionalcommits.org/): `feat(settings): store the connection`.
3. Open one pull request per issue into `develop`, with `Closes #42` in the body.

The code rules are in [AGENTS.md](AGENTS.md), and the WordPress rules in [docs/WORDPRESS_STANDARDS.md](docs/WORDPRESS_STANDARDS.md).
