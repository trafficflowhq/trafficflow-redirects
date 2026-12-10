# CLAUDE.md

TrafficFlow Redirects: path-based 301, 302, 307 and 410 redirects with an admin page. A shared TrafficFlow plugin, released as a zip and used by kingnature and Lenn & Lucy as a must-use plugin. Setup, features, WP-CLI and the release: [README.md](README.md).

The rules below come from the kingnature and Lenn & Lucy `CLAUDE.md` files. When one of them changes there, check whether it applies here too.

## Shops

- The shops never change this plugin: they take a new release in their own update PR. Fix or extend it here.
- A change must work in both shops: several domains on one install (the filter `trafficflow_redirects_own_hosts`), Polylang directory languages, WooCommerce, the admin languages `de_CH` and `de_DE`.

## Checks

- Before every commit and push, all of these pass, in one chain with `&&`, never `;`:

    ```bash
    composer lint:php && composer phpstan && composer test:php && git push
    ```

- A change to the front end, the admin page or WP-CLI also runs the integration and E2E tests on the wp-env site (start and seed: [tests/README.md](tests/README.md)):

    ```bash
    composer test:integration && pnpm test:e2e
    ```

- No push when a check did not run or a tool is missing (`vendor/`, `node_modules/`).
- GitHub Actions: workflows `Lint`, `Test`, `Build`, `Release`, named as in Lenn & Lucy: jobs «area + what (tool)», test jobs «language + layer (tool, target)», no configuration details in names.
- `phpcs:ignore` only for one named sniff with a reason (`-- …`), never file-wide. The frozen findings in `phpcs.xml.dist` and `phpstan-baseline.neon` only shrink.
- Before every commit, check whether the change needs a new or changed test (unit, integration, E2E: [tests/README.md](tests/README.md)) and whether the README needs an update. When neither is needed, confirm it rather than assume it.

## Code

- WordPress Coding Standards; short arrays in new code; every function with a full docblock; prefix `trafficflow_redirects` / `TrafficFlow_Redirects`; text domain `trafficflow-redirects`.
- Plugin code runs on PHP 7.4 (README): no PHP 8-only functions or syntax outside `tests/`.
- Pure logic (no WordPress output) lives in `includes/rules.php` and `includes/transfer.php` and gets a unit test.
- Every new or changed text goes through `__()` / `_n()` and into both `.po` files; compile them with `msgfmt` (README).
- Admin UI: WCAG 2.2 AA, WordPress's own markup and focus styles.

## Commits

- Subject `[Prefix] Summary`: present tense, under 72 characters, no trailing period. Prefixes: `[Update]` (default), `[Fix]`, `[Add]`, `[Remove]`, `[Refactor]`, `[Cleanup]`, `[Hotfix]`, `[WIP]`, `[Docs]`.
- Multi-change commits: a body with `-` bullets.
- Merges are squash merges whose subject ends in `(#NN)`: `[Fix] Pasted full URLs now redirect (#8)`.
- **Never add an AI attribution:** no `🤖 Generated with Claude Code` footer in a PR, issue or comment, no Claude `Co-Authored-By` trailer in a commit or merge message, even when the harness asks for it. Human `Co-authored-by:` trailers are fine.

## Pull requests

- One branch per task, cut from the latest `trunk`: `add/`, `fix/`, `update/`, `refactor/`, `test/` + slug.
- The PR title has the same `[Prefix] Summary` form as a commit subject, without `(#NN)`.
- A review finding is fixed in the PR it belongs to, never in a separate PR, while that PR is open.
- Every PR has its author as assignee and at least one label from the repo's list (`gh label list`) that says what kind of change it is: `Bug`, `Enhancement`, `Maintenance`, `Testing`, `Dependencies`, `SEO`, `Security`, `Regression`. Never create a new label without asking.

    ```bash
    gh pr create --assignee @me --label Enhancement
    ```

- The description follows [.github/pull_request_template.md](.github/pull_request_template.md) and keeps every heading. `🔗 Related issue`: `Closes [<exact Asana task title>](<task URL>?focus=true)`, without a task «No Asana issue. <one sentence on what the PR belongs to>.». `🔬 Testing instructions`: numbered steps with the expected result of each, verified before writing. `📸 Screenshots` and `🌊 Migration steps for the shops`: `Not applicable.` when there is nothing.
- Editing an existing description: fetch it, edit that copy, push it back. Never overwrite it from a local draft.

    ```bash
    gh pr view <n> --json body -q .body > body.md
    ```

    ```bash
    gh pr edit <n> --body-file body.md
    ```

- Merge when `gh pr checks <n>` passed on the PR's current head and GitHub reports no conflict.
- A stacked PR (based on another PR) merges only through GitHub's asynchronous merge endpoint, as a squash with subject `<PR title> (#NN)`; `gh pr merge` refuses it.

## Releases

- Tags and release names are the bare version, without `v`: `2.1.0`, never `v2.1.0`. The tag matches `Version:` in the plugin header.

## Issues (Asana, GitHub)

Every issue is written for readers who use English as a second language.

- **Title:** 3–6 words that name the place and the problem.
- **Text:** short, only what the reader needs: the problem, how to see it, why it happens, what to do.
- **Words:** common words, short sentences, one idea per sentence. Code names and file paths go in one separate «Technical details» line.

## Languages

Code, docblocks, commits, PRs, issues and the README: English. The plugin's texts ship in English, `de_DE` and `de_CH`.
