# stackin-woocommerce

WordPress plugin that will issue the NF-e of paid WooCommerce orders through the Stackin API. Today it connects the store and reports its orders to the Stackin panel; the [issues](https://github.com/stackin-io/stackin-woocommerce/issues) track what comes next. The rules for code and flow are in [AGENTS.md](AGENTS.md).

## Never write unnecessary comments in code

Applies to every repo, every language, every agent and subagent. No inline comments that
narrate what the code does, explain why a value was chosen, cite a source ("ported from
RFB", "per NT 2025.002", "see #683"), date a decision, or draw section banners. Rationale
and provenance go in the commit message and the PR body; licence notices go in a LICENSE
file. Existing short docstrings in the repo's style may stay; essays may not. A comment is
allowed only for a non-obvious invariant that the code cannot express, and that is rare.
