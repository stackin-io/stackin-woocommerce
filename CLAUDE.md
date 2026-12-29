# stackin-woocommerce

WordPress plugin that will issue the NF-e of paid WooCommerce orders through the Stackin API. Today it only connects the store; the plan is in [PLAN_WOOCOMMERCE.md](https://github.com/stackin-io/strategy/blob/master/integrations/woocommerce/PLAN_WOOCOMMERCE.md). The rules for code and flow are in [AGENTS.md](AGENTS.md).

## Skills

Invoke the matching skill before the task; they live in the [strategy](https://github.com/stackin-io/strategy/tree/master/.claude/skills) and [devops](https://github.com/stackin-io/devops/tree/main/.claude/skills) repos.

| Skill | Invoke before |
|---|---|
| [`stackin-context`](https://github.com/stackin-io/strategy/tree/master/.claude/skills/stackin-context) | any analysis, plan, review or audit (map of all Stackin knowledge) |
| [`fiscal-analysis`](https://github.com/stackin-io/strategy/tree/master/.claude/skills/fiscal-analysis) | analysing an NF-e/NFS-e, a fiscal rule or reference data |
| [`stackin-deploy`](https://github.com/stackin-io/strategy/tree/master/.claude/skills/stackin-deploy) | touching routing, deploy config, API base URLs or releases |
| [`stackin-onboard`](https://github.com/stackin-io/devops/tree/main/.claude/skills/stackin-onboard) | wiring this project into CI/CD |
| [`stackin-secrets`](https://github.com/stackin-io/strategy/tree/master/.claude/skills/stackin-secrets) | any command that reads, stores, moves or tests a secret |
| [`stackin-devops-context`](https://github.com/stackin-io/devops/tree/main/.claude/skills/stackin-devops-context) | anything about how Stackin runs (infra map) |

## Never write unnecessary comments in code

Applies to every repo, every language, every agent and subagent. No inline comments that
narrate what the code does, explain why a value was chosen, cite a source ("ported from
RFB", "per NT 2025.002", "see #683"), date a decision, or draw section banners. Rationale
and provenance go in the commit message and the PR body; licence notices go in a LICENSE
file. Existing short docstrings in the repo's style may stay; essays may not. A comment is
allowed only for a non-obvious invariant that the code cannot express, and that is rare.
