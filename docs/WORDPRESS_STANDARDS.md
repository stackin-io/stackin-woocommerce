# WordPress standards

The rules of the [Plugin Handbook](https://developer.wordpress.org/plugins/), of the [security pages](https://developer.wordpress.org/apis/security/) it points to and of the [plugin directory](https://wordpress.org/plugins/developers/), and how this plugin meets each one. Read on 2026-12-29. When this file and the official page disagree, the official page wins: fix this file.

The last column says one of three things:

- the file or the command that proves the rule is met today;
- **Open**, with the issue that will meet it;
- **When added**: the plugin has no such code yet, and the rule binds the pull request that adds it.

## Proof commands

| Command | What it proves |
|---|---|
| `composer check` | syntax, WordPress-Extra and WordPress-Docs (escaping, sanitizing, nonces, prefixes, text domain, prepared SQL), PHP 8.1 compatibility, static analysis |
| `composer plugin-check` | the directory's own [Plugin Check](https://wordpress.org/plugins/plugin-check/) on the built package. It fails on an error and on a warning |
| `composer build && unzip -l build/stackin-nfe-for-woocommerce.zip` | what the package contains |
| `composer licenses --no-dev` | the license of each bundled library |
| `composer audit --locked --no-dev` | no known vulnerability in the bundled libraries |
| [Readme validator](https://wordpress.org/plugins/developers/readme-validator/) | `readme.txt` follows the readme standard |

## Directory restrictions

From [Developer information](https://wordpress.org/plugins/developers/).

| Rule | Here |
|---|---|
| Compatible with the GPL v2 or later, with readable source code included or clearly linked | `LICENSE`, the plugin header and `readme.txt` say GPLv2 or later. The package ships the PHP source, and `readme.txt` links this repository |
| No artificial restriction on built-in functionality: no license gate, paywall, timed trial, usage quota or any other lock on what the code can do | No code locks a feature behind a plan, a quota or a license. A limit of the Stackin service is enforced by the service, reaches the plugin as an answer of the API, and is documented in `readme.txt` as a limit of the external service. The plugin shows that answer and never decides it |
| Nothing illegal or offensive | See guideline 9 below |
| Use the Subversion repository of the directory: it hosts plugins, it does not list them | `.github/workflows/release.yml` publishes there on a version tag, after the approval in [#23](https://github.com/stackin-io/stackin-woocommerce/issues/23) |
| No external link on the public site, such as "powered by", without explicit permission | The plugin prints nothing on the public site |
| Follow the detailed guidelines | Next section |
| `readme.txt` follows the readme standard and passes the validator | See [Readme](#readme) |

## Detailed guidelines

Source of all 18: [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/).

| # | Rule | Here |
|---|---|---|
| 1 | Everything in the package is GPL-compatible, bundled libraries and images included | GPLv2 or later; the bundled libraries are MIT, and `vendor-prefixed/` keeps the `LICENSE` of each |
| 2 | The developer answers for every file, its license and the terms of the services used | `composer licenses --no-dev`; a new dependency needs a known, compatible license |
| 3 | The directory holds the current stable version | `.github/workflows/release.yml` publishes each version tag |
| 4 | Readable code, with public source and build tools | No minified, encoded or generated file; "Source code" in `readme.txt` |
| 5 | No trialware: nothing locked until a payment, no access only to a sandbox | See the restrictions above |
| 6 | A plugin may be the interface of an external service, even a paid one, when the service does something of substance and the readme documents it with its terms | "External services" in `readme.txt`. See [External service](#external-service) |
| 7 | No contact with an external server and no tracking without explicit consent | Nothing is sent before a store manager clicks Connect in `src/Admin/SettingsTab.php`, which links the terms and the privacy policy; the daily sync in `src/Connection/KeepAlive.php` and the order reports in `src/Order/OrderReport.php` run only while the store is connected |
| 8 | No code from third parties: no own updater, no CDN, no admin page in an iframe | No updater, no remote asset, no iframe |
| 9 | Nothing illegal or dishonest. Named examples: fake reviews, keyword stuffing, saying that a user pays to unlock included features, saying that the plugin provides or guarantees legal compliance | No text promises fiscal or legal compliance. See also [Compliance Disclaimers](https://developer.wordpress.org/plugins/wordpress-org/compliance-disclaimers/) |
| 10 | Credits and links on the public site are optional and off by default | Nothing is printed on the public site |
| 11 | Do not hijack the dashboard: few notices, on the plugin's own screen when possible; a site-wide notice can be dismissed or leaves when solved; an error says how to solve it | `src/Plugin.php` shows a notice only while a requirement is unmet, and `src/Admin/SettingsTab.php` only while the store has to connect again. Each one goes only to who can solve it, says what to do and leaves when it is solved |
| 12 | No spam in the readme: at most 5 tags, no competitor's name, affiliate links disclosed | 5 tags in `readme.txt`, no affiliate link |
| 13 | Use the libraries WordPress ships instead of bundling them | None is bundled; Guzzle and the PSR packages are not part of WordPress |
| 14 | Subversion is for releases, not for development; each commit has a useful message | `bin/svn-deploy.sh` makes one commit per release, `Release <version>` |
| 15 | Each release increments the version | Header, `Stable tag` and changelog change together; "Release" in `README.md` |
| 16 | The plugin is complete when it is submitted; a name cannot be reserved | **Open**: [#23](https://github.com/stackin-io/stackin-woocommerce/issues/23) waits until the plugin issues invoices |
| 17 | The slug does not start with the trademark or the name of another project | The name starts with Stackin; "for WooCommerce" only says what it extends |
| 18 | The directory may change the rules, close a plugin or edit it for public safety | The official page is the reference, not this file |

## Name, slug and headers

| Rule | Source | Here |
|---|---|---|
| One file in the root has the header, and is named after the folder | [Header Requirements](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/), [Best Practices](https://developer.wordpress.org/plugins/plugin-basics/best-practices/) | `stackin-nfe-for-woocommerce.php` |
| The description of the header has fewer than 140 characters | [Header Requirements](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/) | `stackin-nfe-for-woocommerce.php` |
| The Plugin URI belongs only to this plugin | [Header Requirements](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/), [How Your Readme.txt Works](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/) | This repository |
| `Requires at least`, `Requires PHP` and `Requires Plugins` are declared | [Header Requirements](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/) | `stackin-nfe-for-woocommerce.php`; `src/Requirements.php` also checks WooCommerce |
| The license is declared, the same one in every file | [Including a Software License](https://developer.wordpress.org/plugins/plugin-basics/including-a-software-license/), [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | Header, `readme.txt`, `LICENSE`, `composer.json` |
| The directory builds the slug from the Plugin Name. It can be changed once before the review, and never after the approval | [Add your plugin](https://wordpress.org/plugins/developers/add/), [Plugin Developer FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/) | **Open**: "NF-e" gives `stackin-nf-e-for-woocommerce`, and the plugin uses `stackin-nfe-for-woocommerce`. [#23](https://github.com/stackin-io/stackin-woocommerce/issues/23) asks for the change at the submission, as [SUBMISSION.md](SUBMISSION.md#name-and-slug) says |

## Code

| Rule | Source | Here |
|---|---|---|
| Everything global has a unique prefix of at least 4 letters, never `wp_`, `__` or `_`: functions, classes, constants, options, transients, hooks, actions, meta keys | [Best Practices](https://developer.wordpress.org/plugins/plugin-basics/best-practices/), [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | Namespace `Stackin\WooCommerce` and prefix `stackin_`; PHPCS `PrefixAllGlobals` |
| Bundled libraries cannot collide with those of another plugin | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | Strauss moves them to `Stackin\WooCommerce\Vendor` |
| No PHP file runs when it is opened directly | [Best Practices](https://developer.wordpress.org/plugins/plugin-basics/best-practices/) | `defined( 'ABSPATH' ) \|\| exit;` in every file; Plugin Check |
| Paths and addresses come from WordPress functions or `__DIR__`, never from a fixed `wp-content` | [Determining Plugin and Content Directories](https://developer.wordpress.org/plugins/plugin-basics/determining-plugin-and-content-directories/) | `src/autoload.php`, `src/Plugin.php` |
| Own code uses the HTTP API of WordPress, not cURL. Bundled libraries may use cURL | [HTTP API](https://developer.wordpress.org/plugins/http-api/), [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | No cURL in `src/`; only Guzzle, in `vendor-prefixed/`; PHPCS `AlternativeFunctions` |
| No change to global PHP settings, the time zone or error reporting; no short tags, HEREDOC or NOWDOC | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | PHPCS and Plugin Check |
| Scripts and styles are enqueued, only on the pages that use them | [Enqueuing](https://developer.wordpress.org/plugins/javascript/enqueuing/) | **When added** |
| Hooks the plugin offers are prefixed; a filter returns a value and has no side effect | [Custom Hooks](https://developer.wordpress.org/plugins/hooks/custom-hooks/), [Filters](https://developer.wordpress.org/plugins/hooks/filters/) | **When added** |
| No table when options or metadata are enough; otherwise `$wpdb->prefix`, `dbDelta` and a version option | [Creating Tables with Plugins](https://developer.wordpress.org/plugins/creating-tables-with-plugins/) | The plugin creates no table |
| The package has no tests, development tools, hidden files or files nobody uses, and is smaller than 10 MB | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/), [Plugin Developer FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/) | `bin/build.sh` lists what enters and `bin/check-package.sh` refuses the rest; `tests/package.sh` proves the refusals |
| `composer.json` ships with the bundled libraries | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | `bin/package-manifest.php` writes it without the development sections |
| Bundled libraries are maintained and in a stable version | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | `composer.lock` has stable versions only; `composer audit --locked --no-dev` |

## Security

Most reviews are refused for one of the first three rules.

| Rule | Source | Here |
|---|---|---|
| Escape every output, as late as possible, with the function of its context: `esc_html`, `esc_attr`, `esc_url`, `wp_kses`, `wp_json_encode`. Translated text too. `esc_url_raw` does not escape for output | [Escaping Data](https://developer.wordpress.org/apis/security/escaping-data/) | PHPCS `EscapeOutput`; `src/Admin/SettingsTab.php` |
| Sanitize every input early, with `wp_unslash` first, and validate it. Read the fields by name, never the whole `$_POST` | [Sanitizing Data](https://developer.wordpress.org/apis/security/sanitizing/), [Validating Data](https://developer.wordpress.org/apis/security/data-validation/) | `handle_callback()` in `src/Admin/SettingsTab.php` reads four named fields, and `src/Checkout/` cleans and checks the fields of the buyer on the server; PHPCS `ValidatedSanitizedInput` |
| Every form, link and AJAX call that changes something has a nonce: `check_admin_referer`, `check_ajax_referer` | [Nonces](https://developer.wordpress.org/apis/security/nonces/) | `authorize()` in `src/Admin/SettingsTab.php`; PHPCS `NonceVerification`. The return from the consent page cannot carry a nonce: the OAuth `state`, random, kept for that user and used once, takes its place |
| A nonce is not a permission: check `current_user_can` as well, in the screen and in its handler | [Checking User Capabilities](https://developer.wordpress.org/plugins/security/checking-user-capabilities/), [Nonces](https://developer.wordpress.org/apis/security/nonces/) | `require_capability()` in `src/Admin/SettingsTab.php` runs in every handler, with `manage_woocommerce`; notices check the capability too |
| A file the merchant downloads comes through an admin address with a nonce and a capability check, never a public address | [Nonces](https://developer.wordpress.org/apis/security/nonces/), [Checking User Capabilities](https://developer.wordpress.org/plugins/security/checking-user-capabilities/) | `handle_download()` in `src/Admin/OrderInvoice.php` checks the nonce of the order and `edit_shop_orders`, fetches the DANFE with the credential of the store and sends it with `nosniff`; the credential never reaches the browser |
| SQL with a variable goes through `$wpdb->prepare` | [Common Vulnerabilities](https://developer.wordpress.org/apis/security/common-vulnerabilities/) | `src/Connection/DatabaseLock.php`; PHPCS `PreparedSQL` |
| Redirect with `wp_safe_redirect`, then `exit` | [Common Vulnerabilities](https://developer.wordpress.org/apis/security/common-vulnerabilities/) | `src/Admin/SettingsTab.php`, which allows only the host of Stackin besides the site |
| No `eval`, no code from a request, no upload outside `wp_handle_upload` | [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/) | `AGENTS.md`; Plugin Check. No file comes from a request: `src/Images/Media.php` saves the images of Stackin with `wp_upload_bits`, after their checksum and type are checked |
| The directory scans each release and can hold it; a report of a vulnerability is answered and fixed at once | [Automated Security Review](https://developer.wordpress.org/plugins/wordpress-org/automated-security-review/), [Plugin Security](https://developer.wordpress.org/plugins/wordpress-org/plugin-security/) | The whole plugin was reviewed in [#22](https://github.com/stackin-io/stackin-woocommerce/issues/22). `composer audit --locked --no-dev` before each release |

Rules of this project, stricter than the handbook: a credential is stored encrypted (`src/Connection/Cipher.php`) and never appears in HTML, a log, an order note or an exception.

## Settings, REST routes and scheduled work

| Rule | Source | Here |
|---|---|---|
| A small set of options goes in an existing menu, not in a new top-level one | [Sub-Menus](https://developer.wordpress.org/plugins/administration-menus/sub-menus/), [Best Practices](https://developer.wordpress.org/plugins/plugin-basics/best-practices/) | A tab of the WooCommerce settings, `src/Admin/SettingsTab.php` |
| A REST route has its own namespace with a version, such as `stackin/v1` | [Routes and Endpoints](https://developer.wordpress.org/plugins/rest-api/routes-endpoints/) | `src/Webhook/WebhookRoute.php` |
| Every route has a `permission_callback`. `__return_true` is only for a public route: the webhook uses it and proves its origin with the signature, before anything else runs | [Routes and Endpoints](https://developer.wordpress.org/plugins/rest-api/routes-endpoints/) | `src/Webhook/WebhookRoute.php`, with `src/Webhook/Signature.php`; `tests/Webhook/WebhookTest.php` |
| Read the request from `WP_REST_Request`, not from `$_GET` or `$_POST`; declare `args` with validation and sanitizing; answer an error with `WP_Error` and its status | [Requests](https://developer.wordpress.org/plugins/rest-api/requests/), [Routes and Endpoints](https://developer.wordpress.org/plugins/rest-api/routes-endpoints/) | `src/Webhook/WebhookRoute.php`. The signature covers the raw body, so the route checks the whole envelope by itself instead of declaring `args` |
| A request to a server checks for `WP_Error` and for the status, has a timeout, and an answer that repeats is cached in a transient | [HTTP API](https://developer.wordpress.org/plugins/http-api/) | `src/Connection/OAuthServer.php` checks both and has a timeout; `src/Connection/Api.php` sets the timeout of the SDK; `src/Images/ImageDownload.php` also checks the host, the size, the type and the checksum |
| A scheduled event is not scheduled twice, and is removed at the deactivation | [Scheduling WP Cron Events](https://developer.wordpress.org/plugins/cron/scheduling-wp-cron-events/) | `src/Connection/KeepAlive.php` and `src/Order/OrderReport.php` check before they schedule, and `src/Plugin.php` unschedules at the deactivation, with Action Scheduler |

## Deactivation and removal

| Rule | Source | Here |
|---|---|---|
| Deactivating stops temporary work and deletes no setting | [Activation / Deactivation Hooks](https://developer.wordpress.org/plugins/plugin-basics/activation-deactivation-hooks/) | `src/Plugin.php` unschedules the daily sync and the jobs of the orders and of the images, and asks Stackin to take the store out of its panel; the settings stay, and the next activation lists the store again |
| Deleting the plugin removes its options and other data, in `uninstall.php`, behind the `WP_UNINSTALL_PLUGIN` check | [Uninstall Methods](https://developer.wordpress.org/plugins/plugin-basics/uninstall-methods/) | `uninstall.php` runs `src/Uninstaller.php`, which takes the store out of the panel, revokes the connection and deletes the eleven options, the link of each product to its item, the mark of the products it took to draft and the state of the images of the products; the transients expire within 30 minutes. A pull request that adds an option deletes it there |

## Privacy

| Rule | Source | Here |
|---|---|---|
| Suggest text for the privacy policy of the site: what is collected and where it is sent | [Suggesting text for the site privacy policy](https://developer.wordpress.org/plugins/privacy/suggesting-text-for-the-site-privacy-policy/) | `PersonalData::suggest_policy()` in `src/Privacy/PersonalData.php` adds the text with `wp_add_privacy_policy_content()`: what goes to Stackin and why, and the links to its privacy policy and terms |
| Personal data the plugin keeps enters the export and the erasure of WordPress, in pages | [Exporter](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/), [Eraser](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser-to-your-plugin/) | `PersonalData::export()` and `PersonalData::erase()`, ten orders a page, read through `wc_get_orders()`. The export gives the order number, the CPF or CNPJ, and the status and access key of the NF-e. The erasure drops the encrypted request and the fields of the checkout from the orders and from the account of the buyer, keeps the access key and the status (a fiscal record) and reports them retained, and follows the anonymization of orders of WooCommerce (`woocommerce_privacy_remove_order_personal_data`). **Open** ([#18](https://github.com/stackin-io/stackin-woocommerce/issues/18)): the date of issue is not stored, so it is not exported; the panel has no endpoint to receive the requests and the plugin has no scope to deactivate a client, so neither is done |
| Collect only what is needed, and keep it out of the logs | [Privacy](https://developer.wordpress.org/plugins/privacy/) | The checkout asks only for what an NF-e needs, stores it in the order and in the account, and sends it only to issue the NF-e of a paid order. The request that waits for an answer is encrypted in the order and deleted when the outcome is known; the plugin logs none of it; `AGENTS.md` |

## Translation

| Rule | Source | Here |
|---|---|---|
| The package has the translation template | [Localization](https://developer.wordpress.org/plugins/internationalization/localization/) | `bin/build.sh` writes `languages/stackin-nfe-for-woocommerce.pot` from the code |
| The text domain is the slug | [How to Internationalize Your Plugin](https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/) | `Text Domain` of the header; PHPCS `WordPress.WP.I18n` |
| Text and domain are literal strings; variables enter by placeholder, with a `translators:` comment | [How to Internationalize Your Plugin](https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/) | PHPCS `WordPress.WP.I18n`; `src/Requirements.php` |
| A translation is input: escape it | [Internationalization Security](https://developer.wordpress.org/plugins/internationalization/security/) | PHPCS `EscapeOutput` |
| Brazilian Portuguese translation | [Localization](https://developer.wordpress.org/plugins/internationalization/localization/) | `languages/stackin-nfe-for-woocommerce-pt_BR.po` and `.mo`, loaded on `init` by `Plugin::load_translations()`; `tests/TranslationTest.php` |

## External service

Sources: guidelines 6 and 7, and [Common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/).

The pull request that adds or changes a request to Stackin updates "External services" in `readme.txt` with:

1. what the service is and what the plugin uses it for;
2. which data is sent, and when;
3. the hosts;
4. the links to the [terms](https://app.stackin.io/terms) and to the [privacy policy](https://app.stackin.io/privacy);
5. the limits and the costs that the service sets.

The screen that connects the store shows the same two links, and nothing is sent before the administrator acts on it.

## Readme

Source: [How Your Readme.txt Works](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/).

| Rule | Here |
|---|---|
| `readme.txt` in the root, smaller than 10 KB, written for people | `readme.txt` |
| Short description of at most 150 characters, without markup | `readme.txt` |
| 1 to 5 tags | 5 tags |
| `Tested up to` is a released version of WordPress, numbers only | 7.2, the current one |
| `Stable tag` is the version of the header, never `trunk` | 0.4.0 in both |
| Contributors are wordpress.org user names | `stackinio`, the account of the company |
| Every sentence is true for the version it ships with | `AGENTS.md` |

## Submission and release

| Rule | Source | Here |
|---|---|---|
| The account that submits is the company's, with an e-mail that a person reads | [Plugin Developer FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/), [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) | `stackinio`; the steps are in [SUBMISSION.md](SUBMISSION.md) |
| Icon 128x128 and 256x256, banner 772x250 and 1544x500, screenshots numbered as in the readme. They live in `assets/` of Subversion, not in the package | [How Your Plugin Assets Work](https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/) | **Open**: [#20](https://github.com/stackin-io/stackin-woocommerce/issues/20) |
| Files go to `trunk`, not to a subfolder; a release is a copy of `trunk` in `tags/`, named with numbers and dots | [Using Subversion](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/) | `bin/svn-deploy.sh`; `composer publish-dry-run` proves it without a credential |
| A release can need a confirmation by e-mail | [Release Confirmation](https://developer.wordpress.org/plugins/wordpress-org/release-confirmation-emails/) | **Open**: [#21](https://github.com/stackin-io/stackin-woocommerce/issues/21) |

## Not used by the plugin

The handbook also covers shortcodes, custom post types, taxonomies, meta boxes on posts, user management, the Heartbeat API and the block directory. The plugin uses none of them. Read the chapter before adding one. Orders are not posts: read and write them through the WooCommerce CRUD API.
