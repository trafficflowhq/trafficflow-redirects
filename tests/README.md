# Tests

| Layer | Tool | Folder | Command | Runs against |
| --- | --- | --- | --- | --- |
| Unit | Pest | `tests/Unit/` | `composer test:php` | PHP only, WordPress stubbed in `tests/wp-stubs.php` |
| PHP integration | Pest | `tests/Integration/` | `composer test:integration` | wp-env site, over HTTP and WP-CLI |
| JS E2E | Playwright, `@wordpress/e2e-test-utils-playwright`, `@axe-core/playwright` | `tests/e2e/` | `pnpm test:e2e` | wp-env site, in Chromium |

GitHub Actions: workflow `Test`, jobs «Unit tests (Pest)», «PHP integration (Pest, wp-env)» and «JS E2E (Playwright, wp-env)».

## The test site

`.wp-env.json`: WordPress 7.1.5, PHP 8.3, WooCommerce 11.3.1, Polylang 3.9.2, at `http://localhost:8888`. The plugin loads as a must-use plugin, as in kingnature and Lenn & Lucy.

- `tests/wp-env/mu-plugins/shop.php` makes it one install with two domains, like the shops: `localhost:8888` stands for the first domain, `127.0.0.1:8888` for the second; both count as own hosts. It also stores rules for the tests (`tf_test_set_rules()`, REST `PUT /tf-test/v1/rules`).
- `tests/wp-env/seed.php` sets up permalinks, Polylang (`de` default, `en` under `/en/`), the products `emu-oel` (de), `emu-oil` (en), a draft product, the page `kontakt`, and the user `editor`. Passwords: `password`. Run it again any time; it removes all rules.

After switching branches, restart wp-env: Docker keeps single-file mounts of the old checkout.

```bash
pnpm wp-env stop
```

```bash
pnpm wp-env start
```

## What is covered

### Unit

Cleaning of typed paths and URLs, errors and warnings of the form, matching and following rules (umlauts, `%xx`, `$1`, loops, chains), query strings, list search, filters, sorting, bulk actions, last used, rules per page and hideable columns of Screen Options, «Test a URL» input, import and export parsing. Cleanup: the advice for a `?` source, chains that start at a pattern, the target check (each end asked once, missing and moved targets, answers such as 401 listed apart), the fix plan (sources cut at `?`, chains pointed at their end with the query string kept, loops, 410 ends and taken paths left to a person, nothing deleted), unused rules (never used, last used, added recently, days counted), the rules that become chains with a new rule and pointing them at its target.

### PHP integration

- Front end (`FrontEndTest.php`): 301, 302, 307 and 410 with the header `X-TrafficFlow-Redirect` on both domains, trailing slash, the visitor's query string kept and the target's own one preferred, `$1`, switched-off rules, rules without the enabled flag, umlauts and encoded paths, the homepage never redirected, WooCommerce products in both Polylang languages, last used noted, both options without autoload.
- Admin page (`AdminTest.php`): admins only (an editor gets 403), or the capability a site names, a pasted URL of either domain saved as a path, errors (query string, another domain, a path already redirected), warnings and «Save anyway» with the primary button first, «Save and update» for rules that would become chains, the «Problems» view with the reason under the source, the «Not used for» filter and its hint while «Last used» has counted fewer days, the edit panel of a rule without the enabled flag, the switch, bulk enable, disable and delete with the confirm screen, search for `%C3%B6`, «Test a URL», German for a `de_DE` user, Screen Options (20 rules per page by default, saved per user, invalid numbers ignored, unticked columns hidden, Source never).
- WP-CLI (`CliTest.php`): `list` with search, filters and sorting, `export`, `import` with and without `--dry-run`, `check` with and without problems, its exit code, `check --targets` with a missing page, `fix` with and without `--dry-run` (chains, a `?` source, a path another rule redirects), `delete` by ID with `--dry-run` and `--yes` and `--unused` (refused while «Last used» has counted too few days), `list --unused`.

### JS E2E

`redirects.spec.js`: add a rule and refresh without a second copy, refuse a broken rule with the typed values kept, warn and save only with «Save anyway» (Enter does not confirm), edit from the row by keyboard, sort, filter and search, the switch, Screen Options (hide a column, 2 rules per page, and back), bulk delete with the confirm screen, single delete with the browser's question, «Test a URL» by keyboard, «Save and update» by keyboard, the «Problems» view and the «Not used for» filter. axe (WCAG 2.0–2.2 A and AA) on the list, the form with errors and with warnings (also with «Save and update»), the «Problems» view, the «Not used for» filter, the confirm screen and the test result.

## Not covered yet

- Page cache: that a cached page is never redirected and its visits are not counted. The shops' caches are not in wp-env.
- Mobile viewport and screen readers by hand; axe finds only part of the WCAG failures.
- The upgrade from 1.x: taking over the old option `kingnature_redirects` has no test.
- Two visits at the same moment writing «Last used» (a known, accepted race).
