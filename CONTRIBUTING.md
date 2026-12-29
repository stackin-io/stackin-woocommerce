# Contributing

## Setup

You need PHP 8.1 or later and Composer.

```bash
composer install
composer build
```

`composer prefix` writes `vendor-prefixed/`, the copy of the Stackin SDK and its dependencies that the plugin loads. Run it after every dependency change; without it the plugin only shows a notice. `composer build` does the same and writes the installable package to `build/`.

## Flow

1. Start a `<kind>/<issue>[-slug]` branch from `develop`, such as `feature/42-settings`.
2. Commit with [Conventional Commits](https://www.conventionalcommits.org/): `feat(settings): store the connection`.
3. Open one pull request per issue into `develop`, with `Closes #42` in the body.

The code rules are in [AGENTS.md](AGENTS.md).
