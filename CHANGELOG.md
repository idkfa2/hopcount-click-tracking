# Changelog

## 1.4.0 - 2026-12-01

Traffic sources:

- New optional second aggregate, `octk_clicks_sources` (schema version 4): `link_id, bucket_start_utc, channel, campaign, entry_id, hits`, primary key on all but `hits`. The base hourly counter is written first and exactly as before; the source row is written after it, in the same UTC bucket. A failed source write is logged, counted on the Status screen and never fails the click.
- Channels are a fixed list (`paid`, `email`, `organic_search`, `social`, `referral`). Campaign codes come from a Settings list of up to 25 (`code = channel`), lowercase `[a-z0-9_-]{1,40}`; the Settings field rejects anything else and nothing unlisted is ever sent or stored. The entry page is a post ID.
- Modes (Settings > Traffic sources): Off, Landing page only, Whole visit. Existing installs upgrade to Off; new installs start on Landing page only. "New" means no `octk_schema_version`, no legacy version marker and no existing tables under either prefix, decided and persisted once before any adoption or DDL.
- The endpoint takes optional fields `ch`, `cmp`, `entry`, outside the REST args schema, and enforces the current settings on every beacon: Off ignores them; a campaign is kept only if on the current list and its channel always comes from that list; Landing page only keeps the fields only when `entry` is missing or is the clicked link's own page; Whole visit validates `entry` as a published, publicly viewable post, else 0. Pages cached before a settings change therefore stay correct without a settings revision.
- Browser side: the detection is a second script, `js/sources.js` (about 2.6 KB gzipped), enqueued only when a mode is on; `js/listener.js` (about 1.1 KB) asks it for the fields at send time. One source value per page view, decided at load: listed campaign in the configured parameter, then `gclid` / `gbraid` / `wbraid` / `msclkid` / `utm_medium` (paid, email), then the referrer (organic search, social, referral; a referrer from a host listed under Settings > Internal hosts is not a new arrival). Whole visit keeps `{channel, campaign, entry, ts}` in one `sessionStorage` key for listed campaigns, paid and email only; expiry (30 minutes since the last page view) is checked at page load; a new arrival replaces or clears it.
- Consent: follows the WP Consent API contract (`waitfor_consent_hook` and `wp_consent_type_defined` for the pending state, `wp_has_consent( 'statistics' )` at load and before every beacon, `wp_listen_for_consent_change` for withdrawal), or `window.octkConsent()` plus an `octk:consent-change` event. Without consent: base token only, no detection, no storage. When a consent tool is expected (`octk_sources_consent_expected`, true by default when the WP Consent API plugin is active) but its script has not loaded yet, consent counts as pending, not granted. Suggested privacy policy text per mode via `wp_add_privacy_policy_content()`.
- Site hook: with the `octk_sources_hook` filter returning true (`octkConfig.hook`), `window.octkSource` (function or value) owns the answer and all storage: an object `{channel, campaign, entry}` is used, `false` means "not paid" (the plugin detects non-paid channels only and ignores listed paid codes), `{cleared: true}` means unattributed, and undefined at click time or a throw means base token only. Without the filter `window.octkSource` is ignored.
- Report: a "Traffic sources" tab (`group=source`) with rows per clicked link x channel x campaign x entry page and one Unattributed row per link (base minus all attributed clicks, per link-hour, floored at zero, computed before any channel or campaign filter). Channel and campaign filters; the campaign list comes from codes present in the data for the range. CSV: `clicks-by-source_<from>_<to>.csv`, columns `clicked_on_post_id, clicked_on_title, clicked_on_url, destination_host, destination_url, label, channel, campaign, entry_post_id, entry_title, entry_url, clicks, last_activity_utc, last_activity_site_tz`; HTTP 503 when requested while the v4 table is unavailable. Link and page exports, their file names, headers and the `(export aborted` / `(export truncated` rows are unchanged.
- One link can have about 50 distinct source rows (channel x campaign x entry page) per hour; a click beyond that is still counted but stays unattributed. The check is a plain read rather than a locking one, so clicks arriving at the same moment can each pass it and go slightly over; a locking check made simultaneous clicks deadlock and lose their source. This bounds what forged requests rotating the entry page can add to the table.
- A change to the mode, or to the parameter or campaign list while a mode is on, calls `rocket_clean_domain()` when present and fires `octk_sources_settings_changed` (once per request). Nothing is purged while the mode is off, or by the first Settings save that only stores the defaults.
- Retention, the uninstall opt-in and the Status screen cover the new table.

Hardening:

- Optional origin check on the click endpoint (filter `octk_check_origin`, off by default), run after the master switch and before the rate limiter and any write. `Sec-Fetch-Site: same-origin` or `none` passes; `same-site` and `cross-site` pass only with an `Origin` on the allowed list; a missing or unknown `Sec-Fetch-Site` falls back to `Origin` (allowed, missing or `null` pass); an `Origin` that is present but empty, malformed or multiple is refused. Allowed origins are the configured home and site URLs plus `octk_allowed_origins`, compared as exact scheme, host and effective port. `octk_origin_allowed` filters the decision.
- Built-in limiter: native IPv6 is keyed on its /64 (`octk_rate_limit_ipv6_prefix`, 32 to 128), IPv4-mapped IPv6 as the IPv4 address, keys built from `inet_pton()` bytes. An invalid `REMOTE_ADDR` fails open.
- Registration: a failed batch insert no longer returns early. It is retried once on a deadlock, then the reselect picks up rows a concurrent request inserted and the per-identity retry registers the rest. The per-identity retry stops at the first statement that fails, so a database that is refusing writes costs a page view three statements, not one per link. If links are still unregistered after a query failure, the render defines `DONOTCACHEPAGE`, sends no-cache headers while headers can still be sent (for CDNs that cache HTML by header), fires `octk_registration_failed` and increments a Status-screen counter.
- Status failure counters (registration, source writes): one non-autoloaded option each, `count:first:last`, incremented with a single SQL `UPDATE`; reset button.
- Listener: a second mouse click on the same link, either as part of the same click sequence (`event.detail > 1`) or within one second, is not sent. A link's first click is always sent, even when it arrives with `detail > 1` because something else was clicked at the same spot just before. Keyboard activation and middle-click are unchanged.
- Retention: the cutoff is the start of the oldest kept day in the site timezone, with the month offset taken from the 1st (`octk_retention_first_day()`, shared with the Report's earliest custom date). The sources table is pruned first, and the hourly table only once the sources table is clear of expired rows. If the sources table exists but cannot be read, the hourly table waits for the next run.
- `save_post` callbacks accept a call with the post ID alone.
- Report links: values are percent-encoded before `add_query_arg()` in the Export CSV link and in the sort, "See all links", "Clear filter" and "Search All" links (`octk_report_link()`), which were built from raw `$_GET`. A search containing `&`, `#`, `+` or `%XX` used to arrive altered, so the CSV could differ from the screen.
- Dashboard widget: post titles are decoded before they are measured and shortened.
- `rocket_delay_js_exclusions`: the plugin's scripts and inline config are excluded from WP Rocket's Delay JavaScript execution.
- Frontend scripts change: purge the page cache after updating.

## 1.3.2 - 2026-10-13

- CSV export: every batch query runs inside one `START TRANSACTION WITH CONSISTENT SNAPSHOT` (REPEATABLE READ), so a click, a title or label edit that changes which rows match, or a retention prune committed by another request between two 1,000-row OFFSET batches can no longer repeat one row and skip another. On a copy of FLH's data, 50 links gaining clicks between the two batches of a 1,210-row export produced 24 repeated (and 24 missing) rows without the snapshot and none with it.
- The export is now two phases. Selection (`octk_export_select()`) runs only raw SQL inside the snapshot and spools the raw rows to `php://temp/maxmemory:2MB`, so memory stays bounded at any export size and no snapshot-era post data reaches a persistent object cache. Formatting (`octk_export_csv_write()`) runs after `COMMIT`, reads the spool back in batches and resolves titles and permalinks with the usual APIs: the row set, order and totals are frozen at the snapshot, displayed titles and permalinks are current. The transaction no longer covers the download itself.
- Selection happens before any response header: a failed query or temp spool (open or write) ends in an error page, not a partial file. `COMMIT` and closing the spool are in `finally` blocks.
- Without a snapshot the export behaves as before: when the new filter `octk_export_snapshot` returns false (for example behind a read/write-splitting database proxy), when the database refuses one, or when a transaction is already open on the connection. `SET TRANSACTION` fails in that last case, and `START TRANSACTION` is then never issued, because it would silently commit the open transaction.
- `OCTK_Reporting::query_rows()` and `export_rows()` now treat a query error as a failure. `wpdb::get_results()` answers a failed query with an empty array, so a failed export batch used to end the file early as if no rows were left, and a failed Report query showed an empty table.

## 1.3.1 - 2026-10-13

- Report host filter: a free-text input with `<datalist>` suggestions replaces the drop-down. The drop-down took the first 200 hosts alphabetically (`SELECT DISTINCT ... ORDER BY destination_host LIMIT 200`), so on a site with more hosts the busiest ones could be unreachable, and a `host` value outside the list had no `<option>` and was dropped when the form was submitted again. Suggestions are the hosts clicked in the selected range, most-clicked first, up to 500 (`OCTK_Reporting::hosts( $start_utc, $end_utc )`); the input always keeps the chosen host. A pasted URL is reduced to its host; other non-hostname input is ignored as before.
- CSV export: `source_title` is decoded from HTML (`get_the_title()` returns texturized HTML such as `&#038;` and `&#8217;`) before the formula-injection guard, in both link and page exports.
- Resolver: when the day's probe counter is created, every older `octk_resolve_daily_YYYYMMDD` option is deleted, not only yesterday's (a day without probes used to strand its predecessor).
- Resolver: a redirect with a repeated `Location` header was cast to the string `"Array"` before the array check; the first value is now used.
- Resolver: `octk_verify_probe_header()` checks for a well-formed header before `octk_resolve_enabled()`, so requests without a probe header (every ordinary page view, from `template_redirect`) skip the two table readiness queries.

## 1.3.0 - 2026-09-28

- Report search has a new default mode, **All**: every search word must appear in the source post title (published only), the destination URL or the resolved label, and different words may match in different places ("joe rogan hone" = Hone links on Joe Rogan posts). It joins published titles in the report query, so it has no 100-post cap. **Source content** and **Destination** keep their previous behaviour; `search_in` now defaults to `all`.
- The search value is no longer passed through `sanitize_text_field()`, which stripped `%XX` octets and made pasted affiliate URLs unmatchable. Searches over 2048 characters (the `destination_url` column size) are refused with a notice, and the CSV export answers them with HTTP 400 instead of exporting unfiltered rows.
- Search folding now also covers `&amp;`, `&#038;`, `&#039;`, `&#8211;`, `&#8212;`, `&#8216;`, `&#8217;` and `&quot;`, applied in the same order to the search text and to titles and labels (`&amp;` last). Other entities stay literal on both sides.
- Empty Source content or Destination searches show how many clicks the same search matches in All, with a link.
- **Group by: Page** rolls the table up to one row per source post (matching links, clicks, last activity), with sorting, pagination and CSV export (`clicks-by-page_<from>_<to>.csv`, columns `source_post_id, source_title, source_url, links, clicks, last_activity_utc, last_activity_site_tz`). Link-mode CSV columns are unchanged. "See all links" from a page row keeps the search.
- Destination URLs are displayed percent-decoded and middle-truncated, wrapping only at the omitted middle; links, tooltips and CSV keep the stored URL. The host filter is capped at 220px so the filter bar fits on one row.

## 1.2.0 - 2026-09-14

- Cloaked same-site links (`/go/product`, `/recommends/product`, bare `/product-name` created by Redirection, Pretty Links, ThirstyAffiliates or a server rule) are now tracked under their real destination. The plugin asks its own server where each same-site link goes with a signed `HEAD` request that never renders a page, and stores the answer in two new tables, `octk_redirects` and `octk_redirect_sources` (schema version 3). Discovery happens at render, on save and by an upgrade backfill; answers are refreshed weekly by WP-Cron with backoff for errors. A changed destination purges the referencing posts (post cache, WP Rocket) and fires `octk_resolution_changed`.
- Probes reach the origin directly when a signed self-test proves a route (explicit filter, `SERVER_ADDR`, loopback), so no CDN or page cache ever sees one; otherwise the public URL is used and the origin renders the page with the resolver off and `DONOTCACHEPAGE` set. Unsigned or invalid probe headers are ignored entirely.
- Ceilings: 3 probes and 3 s per uncached render (never-seen links only), 20 probes or 20 s per cron run, a 10,000-request daily cap, a one-hour circuit breaker after any transport error, a 3-hop limit. Kill switch: `OCTK_DISABLE_RESOLVE` or filter `octk_resolve_enabled`.
- Status screen: resolution state, counts by verdict, probes today, probe route and cron rows, plus a "Clear resolution cache" button (bumps the generation and rotates the signing secret; verdicts keep serving until re-confirmed).
- New filters `octk_resolve_enabled`, `octk_pre_resolve_same_site`, `octk_resolve_ttl`, `octk_resolve_daily_cap`, `octk_resolve_probe_origin`, `octk_resolve_probe_sslverify`; new action `octk_resolution_changed`; new public REST route `GET /wp-json/octk/v1/probe-selftest` (404 unless signed).
- Frontend output changes on pages that contain cloaked links: purge the page cache after updating.

## 1.1.1 - 2026-09-09

- Every SQL statement, including schema migrations, legacy adoption (RENAME/DROP), status counts and the report queries, now goes through `wpdb::prepare()` with `%i` identifier placeholders for table names. The report sort is chosen by array lookup from four complete `ORDER BY` literals instead of substituting whitelisted fragments into the query. No behaviour change; addresses the WordPress.org plugin review (unsafe SQL calls, review R hopcount-click-tracking/aph5/31Aug26/T2 9Sep26).

## 1.1.0 - 2026-09-03

- Renamed to **Hopcount Click Tracking**: slug and text domain `hopcount-click-tracking`, main file `hopcount-click-tracking/hopcount-click-tracking.php`. The code prefix `octk_`, all hooks, table names, options, the REST route and the link attribute are unchanged, so existing data and site code carry over. Upgrading is a folder swap: deactivate the `outbound-click-tracking` folder, upload `hopcount-click-tracking`, activate.
- Source repository is now https://github.com/idkfa2/hopcount-click-tracking; `Plugin URI` updated.

## 1.0.1 - 2026-08-29

- Legacy adoption hardening: option and user-meta copies are verified before the legacy sources are deleted, the cron clear is checked, and `octk_schema_version` 2 is recorded only after the migrated tables pass the v2 probe (a malformed overrides table refuses adoption; an absent one lands at version 1 and migration 2 builds it).
- Source now lives in the public repository https://github.com/idkfa2/outbound-click-tracking; `Plugin URI` updated.
- Test suite runs on WordPress 7.1.

## 1.0.0 - 2026-08-29

First WordPress.org release.

- Renamed to **Outbound Click Tracking**: slug and text domain `outbound-click-tracking`, code prefix `octk_`. Main file is now `outbound-click-tracking/outbound-click-tracking.php`.
- Existing pre-1.0 installs are migrated automatically on first load: tables, options, cron, transients and the widget preference are renamed in place (no copy, no data loss). The migration refuses to run while the old plugin is still active and reports problems as an admin notice and on the Status page.
- **Breaking:** no aliases for the pre-1.0 names. Filters are now `octk_report_capability`, `octk_label_capability`, `octk_internal_hosts`, `octk_content_filter_priority`, `octk_click_allowed`, `octk_generic_anchor_texts`, `octk_public_token_hex`, `octk_migrations`; the REST route is `POST /wp-json/octk/v1/click`; the link attribute is `data-octk-token`. Update site code and any CDN/WAF rule that named the old path.
- All user-facing strings are translatable (text domain `outbound-click-tracking`).
- Admin CSS and the report-page script are now enqueued through the WordPress script/style API instead of inline echoes.
- Added `readme.txt`, `license.txt` and Plugin Check compliance annotations.
- Uninstall now also removes the per-user dashboard widget preference.

## 0.6.0 - 2026-08-29

- Dashboard widget now lists the top 10 links (was 5).

## 0.5.1 - 2026-08-29

- De-branded for general use: plugin name is now "Click Tracking", no site-specific strings, comments or defaults. Slug, text domain, option names, tables and REST route are unchanged, so existing installs upgrade in place.
- CSV export filename is now `clicks_<from>_<to>.csv`.
- Excluded-roles default centralised in a single default function.
- Added README, LICENSE and this changelog.

## 0.5.0 - 2026-08-14

- Report: per-post "See all links" row action pins the report to one source post (`source_id`), kept across filter submissions and CSV export.

## 0.4.0 - 2026-08-14

- Report: search rework. Source mode matches published post titles only; destination mode matches URL or resolved label. Word-based, any order, typographic dashes and quotes folded on both sides.
- Removed the "Last activity" summary card.

## 0.3.2 - 2026-08-12

- Security hardening: source search limited to published posts, Status page locked to `manage_options`, `noreferrer` on admin destination links, uninstall drops rate-limit options.

## 0.3.x and earlier - 2026-08-10 to 2026-08-11

- Initial release: render-time token annotation, deferred beacon listener, REST click endpoint, hourly aggregates, Report/Labels/Settings/Status screens, dashboard widget, retention cron, optional per-IP rate limiter, CSV export, label overrides.
