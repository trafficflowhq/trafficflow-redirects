# TrafficFlow Redirects

[![Test](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/test.yml/badge.svg?branch=trunk)](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/test.yml?query=branch%3Atrunk)
[![Lint](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/lint.yml/badge.svg?branch=trunk)](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/lint.yml?query=branch%3Atrunk)
[![Build](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/build.yml/badge.svg?branch=trunk)](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/build.yml?query=branch%3Atrunk)
[![Release](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/release.yml/badge.svg)](https://github.com/trafficflowhq/trafficflow-redirects/actions/workflows/release.yml)

Path-based 301, 302, 307 and 410 redirects with an admin page, for every domain of one WordPress install.

Plugin folder, text domain and release zip: `trafficflow-redirects`.

## Requirements

- WordPress 6.5+
- PHP 7.4+

## Features

- **Path-based rules:** a rule matches the request path, so it works on every domain the install serves.
- **Exact paths and regular expressions:** a regex target may use back-references such as `$1`.
- **410 Gone:** leave the target empty and choose `410`.
- **Query string kept:** a redirect keeps the request's query string, such as `utm_*` or `gclid`, unless the target has one of its own. A site turns this off with `add_filter( 'trafficflow_redirects_keep_query', '__return_false' );`.
- **Admin page:** `Tools` → `Redirects` (administrators, or the capability a site names) lists the rules one line each: search, sort by every column, filter by state, status, type and «Not used for» 30 to 365 days, switch a rule on or off, and Enable, Disable or Delete many at once. Screen Options set, per user, which columns show (all but Source) and how many rules a page lists (20 by default). «Add redirect» and «Edit» open a compact panel above the list.
- **Checks before saving:** the form refuses rules that cannot work (loops, invalid patterns, a `?` in the source, the homepage, another domain, a path that a rule already redirects) and warns about risky ones (chains, a target that answers 404, 410 or a redirect, a source that hides a published page), with «Save anyway». When other rules redirect to the source of the new rule, they would become chains: «Save and update» saves the rule and points them straight at its target, each keeping its own query string.
- **Problems view:** the list's «Problems» view shows the rules the check finds (loops, chains, rules that never match, broken patterns), each with the reason and what to do under its source.
- **Pasted URLs:** a full URL of the site becomes its path; umlauts and encoded paths match either way.
- **Last used:** each rule notes the day it last redirected a visitor, at most one write per rule and day. Page cache hits are not counted.
- **Test a URL:** shows every redirect a visitor of an address goes through, and where they end up.
- **WP-CLI:** list, export, import, check, fix and delete, see below.
- **Languages:** English, German (`de_DE`, `de_CH`).

The rules live in the option `trafficflow_redirects`, so each site keeps its own list. Every redirect the plugin sends carries the header `X-TrafficFlow-Redirect` (`redirect`, or `gone` for a 410).

### Who manages redirects

Only users with `manage_options` open `Tools` → `Redirects`. A site lets another capability manage them:

```php
add_filter( 'trafficflow_redirects_capability', fn () => 'manage_seo' );
```

### Several domains

A shop that serves more than one domain from one install names the others, so a pasted full URL of any of them becomes a path:

```php
add_filter(
	'trafficflow_redirects_own_hosts',
	function ( $hosts ) {
		$hosts[] = 'example.de';
		return $hosts;
	}
);
```

`www.` is ignored. Without the filter only the host of `home_url()` counts as the site's own.

## WP-CLI

The commands live under `wp tf redirects`, in the `wp tf` namespace that every TrafficFlow plugin shares. Every command explains its options with `wp help tf redirects <command>`.

List the rules, here the 410 rules as CSV:

```bash
wp tf redirects list --status=410 --format=csv
```

Find loops, chains, rules that never match and broken patterns. Exits with 1 when it finds one:

```bash
wp tf redirects check
```

`--targets` also asks the site for the address each rule ends at: `target missing` (no page, 404 or 410) or `target redirects` (WordPress sends it on, often to a guess in another language). It makes one request per address, so it takes about a minute for 1,000 rules. Behind a login or basic auth the site answers 401; the command then says how many addresses it could not check. Run it on the live site:

```bash
wp tf redirects check --targets --format=csv > problems.csv
```

Repair what needs no choice: a source with `?` or `#` becomes its path, and a chain points straight at its end, keeping the query string a visitor arrives with. Nothing is deleted. Loops, chains that end in a 410, and a `?` source whose path another rule redirects are listed as `skip` for a person to decide. Redirects WordPress makes on its own are not followed: a chain whose end is a missing or moved page points at that end, as visitors land there today. Set the right target of such an end rule first, then run `fix`. With `--dry-run` it only shows what it would do:

```bash
wp tf redirects fix --dry-run
```

```bash
wp tf redirects fix
```

Delete rules by ID. It lists them and asks before it deletes; `--yes` skips the question, `--dry-run` only lists them:

```bash
wp tf redirects delete 12 15
```

List or delete the rules no visitor used for 90 days. «Last used» counts from the first visit it noted (the date under the list), so `delete --unused` refuses while it has counted fewer days than asked; `list --unused` only warns. Rules added in that time are kept (rules saved since 2.4.0 store the day they were added). Take an export first:

```bash
wp tf redirects export > redirects-before-cleanup.json
```

```bash
wp tf redirects list --unused=90
```

```bash
wp tf redirects delete --unused=90
```

Export all rules, as JSON (every detail) or CSV:

```bash
wp tf redirects export > redirects.json
```

```bash
wp tf redirects export --format=csv > redirects.csv
```

Import rules from the JSON of an export or from CSV with a header row (`source`, `target`, `status`, `regex`, `enabled`). With `--dry-run` it only shows what it would do:

```bash
wp tf redirects import redirects.csv --dry-run
```

```bash
wp tf redirects import redirects.csv
```

Each row is cleaned and checked like the admin form. A row whose path a rule already redirects is skipped: an import never changes a stored rule.

## Update from 1.x

Version 2.0.0 uses neutral names, so the plugin carries no shop name:

| 1.x | 2.0.0 |
| --- | --- |
| Functions `kn_redirects_*`, constants `KN_REDIRECTS_*` | `trafficflow_redirects_*`, `TRAFFICFLOW_REDIRECTS_*` |
| Option `kn_redirects` | `trafficflow_redirects` |
| Filter `kn_redirects_keep_query` | `trafficflow_redirects_keep_query` |
| Header `X-KN-Redirect` (`kn-redirect`, `kn-410`) | `X-TrafficFlow-Redirect` (`redirect`, `gone`) |
| Admin page `tools.php?page=kn-redirects` | `tools.php?page=trafficflow-redirects` |
| Yoast import (admin button, `wp kn redirects import`) | removed |
| Filter `kn_redirects_own_domains` (Yoast import only) | removed |

The first request after the update copies the rules from `kn_redirects` into `trafficflow_redirects`. The old option stays, so the site can go back to 1.x with its rules. Rules added after the update exist only in the new option. A shop that calls the old functions or filters changes them in the same update PR.

## Development

Lint rules, tests and the release come from the [Dev Toolbox](https://github.com/trafficflowhq/trafficflow-dev-toolbox) at `2.2.0`.

```bash
composer install
```

```bash
composer lint:php && composer phpstan && composer test:php
```

### Tests

Three layers, all run by the workflow `Test` on every PR. What each covers, and what is still missing: [tests/README.md](tests/README.md).

- **Unit** (Pest, `tests/Unit/`): rules, cleaning, checks, list, CLI helpers, without WordPress.
- **PHP integration** (Pest, `tests/Integration/`): real requests to a wp-env site with WooCommerce and Polylang on two hosts: redirects, the admin page with logins and nonces, WP-CLI.
- **JS E2E** (Playwright with `@wordpress/e2e-test-utils-playwright`, `tests/e2e/`): the admin page in Chromium, keyboard and axe (WCAG 2.2 AA).

The integration and E2E tests need Docker and the wp-env site:

```bash
pnpm install
```

```bash
pnpm wp-env start
```

```bash
pnpm wp-env run cli wp eval-file wp-content/mu-plugins/trafficflow-redirects/tests/wp-env/seed.php
```

```bash
composer test:integration
```

```bash
pnpm exec playwright install chromium
```

```bash
pnpm test:e2e
```

The code came from the kingnature repo as «kingnature Redirects» 1.0.0, in the folder `kingnature-redirects`. Its lint findings from that day are frozen, so only new code must pass every rule: per rule in `phpcs.xml.dist` and in `phpstan-baseline.neon`. When you fix a finding, remove it from the frozen list.

After a string change, update the `.po` files in `languages/` and compile both:

```bash
msgfmt -c -o languages/trafficflow-redirects-de_DE.mo languages/trafficflow-redirects-de_DE.po
```

```bash
msgfmt -c -o languages/trafficflow-redirects-de_CH.mo languages/trafficflow-redirects-de_CH.po
```

The texts address no one directly («Quellpfad eingeben.»), so they fit WordPress' `de_DE` (du) and `de_CH` (Sie). `de_CH` differs only in `ss` for `ß` and «» quotes.

## Release

1. Raise `Version:` in the plugin header in a PR.
2. After the merge, tag the merge commit with the same version, without a `v` in front:

    ```bash
    git tag 2.1.0
    ```

    ```bash
    git push origin 2.1.0
    ```

    Tags up to `v2.0.1` still carry the `v`; from `2.1.0` on they don't.

3. The release workflow builds `trafficflow-redirects.zip` and attaches it to the GitHub release. Each shop takes it in its own update PR. Never change the plugin inside a shop repo.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
