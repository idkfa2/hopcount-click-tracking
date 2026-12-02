<p align="center">
  <img src="wp-org-assets/banner-1544x500.png" alt="Hopcount Click Tracking" width="772">
</p>

<p align="center">
  <a href="https://github.com/idkfa2/hopcount-click-tracking/releases/latest"><img alt="Release" src="https://img.shields.io/github/v/release/idkfa2/hopcount-click-tracking?label=release&color=1e4fb5"></a>
  <a href="https://wordpress.org/plugins/hopcount-click-tracking/"><img alt="WordPress 6.5+" src="https://img.shields.io/badge/WordPress-6.5%2B-21759b?logo=wordpress&logoColor=white"></a>
  <a href="LICENSE"><img alt="License" src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue"></a>
</p>

<h3 align="center">Find out which of your recommendations people actually click.</h3>

---

You write the reviews, the gear lists and the how-to guides, and you link to the products you recommend. But which of those links do readers actually click? Which posts send people to the shop, and which ones do they read and leave?

**Hopcount Click Tracking** answers that inside your WordPress dashboard. Your links stay exactly as you wrote them: no redirects, no cookies, and nothing about who clicked. Hopcount simply counts how often each link is clicked.

![How a click is counted: the visitor goes straight to the shop, and your dashboard adds one to that link's count](docs/how-a-click-is-counted.svg)

**On this page:** [What you get](#what-you-get) · [How it's different](#how-its-different) · [Getting started](#getting-started) · [Where did the clicks come from?](#where-did-the-clicks-come-from) · [Privacy](#privacy-in-plain-words) · [Questions](#common-questions) · [Reference](#reference)

## What you get

- **Your most-clicked links**, for the last week, month or quarter, or any dates you choose.
- **Your best-performing posts**: see which articles send the most readers on to a shop.
- **Readable names** for links, so a long affiliate URL shows up as "Trail running shoes".
- **A spreadsheet download** of anything in the report.
- **Where the clicks came from** (optional): Google, your ads, your newsletter, social media.

![The click report: every clicked link for the last 30 days, with totals at the top](wp-org-assets/screenshot-1.png)

## How it's different

Most click-tracking plugins send every click through your own site first and keep a record of each visitor. Hopcount doesn't.

| | Hopcount | Typical click-tracking plugins |
|---|---|---|
| Your links | Stay exactly as you wrote them | Rewritten to go through your site first |
| Your visitors | Nothing personal kept, no cookies | Often their IP address and browser |
| Your site's speed | One tiny script, cached pages stay cached | Every click waits for your server |
| Affiliate programmes | The real link, as programmes prefer | Some programmes don't allow disguised links |

Already using disguised links like `/go/product` from another plugin? Hopcount follows them and counts each one under the shop it really leads to.

## Getting started

1. In your WordPress admin go to **Plugins > Add New**, search for **Hopcount Click Tracking**, then install and activate it.
2. If you use a caching plugin (WP Rocket, WP Super Cache and so on) or Cloudflare, clear the cache once.
3. That's it. Clicks start arriving with your next visitors, and your dashboard shows the top links at a glance.

<p align="center"><img src="docs/dashboard-widget@2x.png" alt="Dashboard widget showing the top links of the last 7 days" width="440"></p>

**Testing it yourself?** Clicks from administrators and editors aren't counted, so your own clicks won't show up. Try a private browser window instead.

## Where did the clicks come from?

Turn on **Traffic sources** under **Click Tracking > Settings** and the report gets a second tab. It splits each link's clicks by how the reader reached your site: a search engine, a paid ad, an email, social media or another website.

![Visitors arrive from Google search, your ad or your newsletter, click a link in your post, and the Traffic sources report splits the clicks by where they came from](docs/where-clicks-come-from.svg)

**Which setting should I choose?**

| Choose | If you want | What it stores in the reader's browser |
|---|---|---|
| **Landing page only** | The source of clicks on the page people arrived on | Nothing |
| **Whole visit** | The source to follow readers to other pages too, for 30 minutes | A short note for ad and email visits, gone when the tab closes |

**Telling your ads and emails apart.** Add a short code to the link in each ad or email, for example `?utm_campaign=gear-guide`, and add `gear-guide` to the **Campaigns** list in Settings. Clicks from those readers show up as **Paid: gear-guide**.

![The Traffic sources tab: one link's clicks split into organic search, paid campaigns, email and unattributed](wp-org-assets/screenshot-2.png)

If you use a cookie banner, Hopcount can wait for consent first. In the UK and EU, "Whole visit" usually needs it. The details are in [Traffic sources in detail](#traffic-sources-in-detail).

## Privacy in plain words

- No cookies, no names, no email addresses, no IP addresses, no record of individual readers.
- Hopcount keeps a count per link per hour. With traffic sources on, it also keeps which kind of visit the clicks came from.
- It suggests wording for your privacy policy under **Settings > Privacy > Policy Guide**.
- Uninstalling keeps your numbers unless you tick the box to delete them.

## Common questions

**Will it slow down my site?**
No. It adds one small script to posts and pages, and cached pages stay cached.

**Does it change my links?**
No. Readers go straight to the link you wrote.

**Does it work with WP Rocket, Cloudflare and other caching?**
Yes, with no setup. Clear the cache once after installing.

**Are links in menus, sidebars or footers counted?**
No, only links inside your posts and pages.

**Can my authors or editors see the report?**
By default only administrators can. One line of code opens it to other roles; see [Filters and actions](#filters-and-actions).

**Can someone fake clicks?**
Any click counter can be sent fake clicks. Hopcount stores nothing personal, so the worst case is inflated numbers. If your host or Cloudflare offers a rate limit, it's worth adding one; see [Abuse protection](#abuse-protection).

**Is it GDPR friendly?**
With traffic sources off, nothing is read from or stored on the reader's device and no personal data is kept. With them on, see [Where did the clicks come from?](#where-did-the-clicks-come-from) Check with your own adviser for your situation.

**Does it work on multisite?**
Not yet.

---

**That's everything you need to use Hopcount.** [Get it from WordPress.org](https://wordpress.org/plugins/hopcount-click-tracking/) or download the [latest release](https://github.com/idkfa2/hopcount-click-tracking/releases/latest). The rest of this page is for developers and the curious.

## Reference

[How it works](#how-it-works) · [Admin screens](#admin-screens) · [Settings](#settings) · [Filters and actions](#filters-and-actions) · [Data model](#data-model) · [Traffic sources in detail](#traffic-sources-in-detail) · [Abuse protection](#abuse-protection) · [Requirements](#requirements) · [Other ways to install](#other-ways-to-install) · [Upgrading from 1.0.x](#upgrading-from-10x) · [Upgrading from the pre-1.0 release](#upgrading-from-the-pre-10-release) · [Development](#development) · [Releasing](#releasing) · [License](#license)

### How it works

1. **Annotate at render time.** When a single post or page renders, a content filter (priority 50, filterable) adds a server-generated `data-octk-token` to every eligible outbound link. Ordinary links to your own site (and any hosts you list as internal) are skipped; cloaked same-site links that redirect off-site are resolved and tracked under their destination (see [Cloaked links](#cloaked-links)). Classic editor, Gutenberg, custom HTML and shortcode-emitted links are all covered. Failures never break rendering.
2. **Beacon on activation.** A small deferred listener (about 1.1 KB gzipped) watches for click and auxclick (keyboard activation of a link fires a native click event, so it is covered too) and sends `navigator.sendBeacon` (fetch keepalive fallback) to `POST /wp-json/octk/v1/click`.
3. **Count.** The endpoint resolves the token and atomically increments an hourly aggregate. Unknown or malformed tokens are rejected cheaply, and nothing on the public side can write link metadata.

Because tokens live in the rendered HTML, cached pages keep tracking without touching the database. WP Rocket, WP Super Cache, W3 Total Cache, Cloudflare APO and similar all work with no special configuration.

#### Cloaked links

Many sites write affiliate links as `/go/product`, `/recommends/product` or a bare `/product-name` and let Redirection, Pretty Links, ThirstyAffiliates, an nginx rule or an htaccess rule send the visitor on to the merchant. Such a link looks internal, so before 1.2.0 it was never tracked. Since 1.2.0 the plugin does not read any redirect plugin's rule table; it asks the site itself:

1. Each distinct same-site link found in content gets a row in `octk_redirects` (pending) and a `(link, post)` pair in `octk_redirect_sources`.
2. A signed `HEAD` request for that path is sent to the site's own server with redirects disabled. The connection goes straight to the origin address when one can be verified (see below), so no CDN or page cache ever sees a probe. An off-site `Location` makes the link **outbound** and it is tracked under that destination, exactly like a link written out in full. On-site redirects are followed up to three hops. A normal page, a 404 or an on-site chain that never leaves makes it **internal**. Errors leave it **unknown** and it is retried later with backoff.
3. Answers are refreshed by WP-Cron: every seven days for confirmed rows, hourly (doubling to daily) for unknown ones. When a destination changes, the referencing posts are purged from the post cache and WP Rocket, and `octk_resolution_changed` fires so other caches can be purged too.

A probe never renders a page. Signed probes reaching the origin from the server's own address get an empty 204 marked `no-store`; any other signed probe gets a full page with the resolver off and `DONOTCACHEPAGE` set. Unsigned or invalid headers are ignored entirely, so nothing a visitor can send changes what is served.

**Origin route.** The plugin looks for a way to reach its own origin directly: an explicit `octk_resolve_probe_origin` filter first, then `https` and `http` to `SERVER_ADDR`, then loopback. A candidate is used only after a signed self-test proves it reaches this very WordPress install. The last candidate is `https` to `127.0.0.1:443` without certificate verification, for backends that terminate TLS with a certificate that is not publicly trusted (a Cloudflare origin certificate, for example); loopback traffic never leaves the machine. Status shows the route in use, or "using public URL" when none passed.

**Limits.** At most 3 probes and 3 seconds per uncached page view, and only for links never seen before; at most 20 probes or 20 seconds per cron run; a daily cap of 10,000 requests (every hop counts); a one-hour circuit breaker after any transport error; a hop limit of 3. Work is bounded by content, not traffic: a site with 50,000 same-site links fits the daily cap with room to spare, and a fully cached page view never touches the resolver. The Status screen reports the state, counts, probes today and the route, and has a "Clear resolution cache" button that re-checks everything (verdicts keep serving until re-confirmed).

**Turning it off.** Define `OCTK_DISABLE_RESOLVE` as `true` in `wp-config.php`, or `add_filter( 'octk_resolve_enabled', '__return_false' );`. Behaviour then matches 1.1.x and the tables are left in place.

**Site code hooks.** `octk_pre_resolve_same_site` lets a site plugin answer for a URL without any HTTP request, for redirects that live at a CDN in front of the origin:

```php
add_filter( 'octk_pre_resolve_same_site', function ( $pre, string $url ) {
    if ( str_starts_with( $url, home_url( '/go/' ) ) ) {
        return array( 'verdict' => 'outbound', 'destination_url' => my_lookup( $url ) );
    }
    return $pre; // null = not handled, probe as normal
}, 10, 2 );
```

Best-effort: the probe is an anonymous server-side `HEAD`, so redirects that depend on cookies, geography or method are not seen, and rules applied at a CDN are invisible unless answered through the filter above.

### Admin screens

- **Report**: date presets or a custom range, host filter, one search box (All: each word in the source title, destination URL or label; or narrowed to Source content or Destination; pasted URLs match), group by link or by page, summary stat cards, sortable table, per-post "See all links" pin, CSV export (with spreadsheet formula-injection guard).
- **Labels**: manual labels per destination URL, overriding the auto-captured anchor text.
- **Report > Traffic sources** tab: one row per clicked link, channel, campaign and entry page, plus an Unattributed row per link; channel and campaign filters; its own CSV export (`clicks-by-source_<from>_<to>.csv`).
- **Settings** (administrators): master switch, excluded roles, traffic sources, internal hosts, retention window, rate limiter, uninstall behaviour.
- **Status** (administrators): schema version, cron and limiter health, traffic-source mode, failure counters, environment.
- **Dashboard widget**: top links for Today / Yesterday / 7 / 30 / 90 days, per-user period preference, 5-minute cache.

| Labels | Settings | Status |
|---|---|---|
| ![Labels](wp-org-assets/screenshot-4.png) | ![Settings](wp-org-assets/screenshot-5.png) | ![Status](wp-org-assets/screenshot-6.png) |

### Settings

| Option | Default | Notes |
|---|---|---|
| Outbound click tracking | on | Master switch. When off, no links are annotated, the listener is not loaded and the endpoint returns 403 (including beacons from cached pages). |
| Excluded roles | administrator, editor | Logged-in users with these roles are never tracked and do not receive the listener. |
| Record the source of clicks | off on existing sites, Landing page only on new installs | Off, Landing page only, or Whole visit. See [Traffic sources](#traffic-sources-in-detail). |
| Campaign parameter | `utm_campaign` | URL parameter that carries a campaign code. |
| Campaigns | (empty) | One per line, `code = channel` (paid if the channel is left out). Up to 25; codes are lowercase `a-z 0-9 - _`, 40 characters at most. Only listed codes are ever recorded. |
| Additional internal hosts | (empty) | Extra hostnames treated as internal, one per line. Your own site host and its www/non-www alias are always internal. |
| Keep hourly counts for | 24 months | 1 to 120. A daily cron prunes older rows from both hourly tables (traffic-source rows first). |
| Rate limiting | off | Per-IP fixed window on the persistent object cache; 60 clicks/minute by default. Fails open when the cache is unavailable. |
| On uninstall | keep data | Opt in to drop the tables and options when the plugin is deleted. |

### Filters and actions

| Filter | Default | Purpose |
|---|---|---|
| `octk_report_capability` | `manage_options` | Who can view the Report, dashboard widget and CSV export. |
| `octk_label_capability` | `manage_options` | Who can manage Labels. |
| `octk_internal_hosts` | option value | Programmatically add internal hosts. |
| `octk_content_filter_priority` | `50` | Priority of the `the_content` annotation filter. |
| `octk_click_allowed` | `true` | Veto a click from the endpoint (custom limiters). |
| `octk_generic_anchor_texts` | built-in list | Anchor texts ("click here", "buy now", ...) not used as auto labels. |
| `octk_public_token_hex` | generated | Override token generation. |
| `octk_migrations` | built-in | Extend the schema migration list. |
| `octk_resolve_enabled` | `true` | Turn same-site redirect resolution off (also the `OCTK_DISABLE_RESOLVE` constant). |
| `octk_pre_resolve_same_site` | `null` | Answer for a same-site URL without a probe: `array( 'verdict' => 'outbound', 'destination_url' => ... )` or `array( 'verdict' => 'internal' )`. |
| `octk_resolve_ttl` | 7 days / backoff | Seconds until a row is re-checked, given the verdict and attempt count. |
| `octk_resolve_daily_cap` | `10000` | Maximum probe requests per UTC day. |
| `octk_resolve_probe_origin` | `null` | Explicit origin route `array( 'scheme' => 'http', 'host' => '10.0.0.5', 'port' => 80 )`, tried first. |
| `octk_resolve_probe_sslverify` | `true` | Verify the origin certificate on `https` origin candidates. |
| `octk_sources_hook` | `false` | Return true when your site code provides `window.octkSource` (see [Traffic sources](#traffic-sources-in-detail)). |
| `octk_sources_consent_category` | `statistics` | WP Consent API category checked before a source is used. |
| `octk_sources_consent_expected` | WP Consent API active | Return true when a consent tool will define `window.octkConsent()`: until its script has loaded, consent counts as pending instead of granted. |
| `octk_check_origin` | `false` | Refuse clicks sent from pages on other sites (see [Abuse protection](#abuse-protection)). |
| `octk_allowed_origins` | home and site URL | Origins allowed when the check is on; add a `www` alias or a separate front end here. |
| `octk_origin_allowed` | decision | Final say on one request: `( bool $allowed, ?string $origin, ?string $sec_fetch_site )`. |
| `octk_rate_limit_ipv6_prefix` | `64` | Prefix length the built-in limiter keys IPv6 addresses on (32 to 128). |
| `octk_export_snapshot` | `true` | Read all CSV export rows from one consistent database snapshot. Return false where `START TRANSACTION` is unsafe or unsupported (e.g. read/write-splitting proxies); the export then reads in batches without one. |

Actions:

- `octk_resolution_changed( string $url, array $old, array $new, int[] $post_ids )` fires when a same-site link's tracked destination changes, after the post cache and WP Rocket have been purged, so CDN purges can hook in.
- `octk_sources_settings_changed` fires when the traffic-source mode, parameter or campaign list changes (after `rocket_clean_domain()` where WP Rocket is present), so other page caches can be purged.
- `octk_registration_failed` fires when a page render could not register its links (the page is then marked `DONOTCACHEPAGE`).

Example: let editors and authors see reports and manage labels.

```php
add_filter( 'octk_report_capability', fn() => 'edit_published_posts' );
add_filter( 'octk_label_capability', fn() => 'edit_published_posts' );
```

### Data model

Six tables under your database prefix:

| Table | Contents |
|---|---|
| `octk_links` | One row per (source post, destination URL): token, destination host, auto-captured label, destination hash. |
| `octk_clicks_hourly` | Click counts per link per UTC hour. |
| `octk_clicks_sources` | Click counts per link per UTC hour, channel, campaign code and entry page (only when traffic sources are on). Never more than the hourly count for the same link and hour. |
| `octk_label_overrides` | Manual labels per exact destination URL. |
| `octk_redirects` | One row per distinct same-site link: verdict (pending, outbound, internal, unknown), resolved destination, check times, claim and generation bookkeeping. |
| `octk_redirect_sources` | Which posts reference each same-site link, for cache purges when a destination changes. |

No IP addresses, user agents, referrer URLs, user IDs or cookies are stored. The optional rate limiter keeps a short-lived counter (about two minutes) per IPv4 address or IPv6 /64 network in your object cache only and never writes it to the database. Uninstall keeps your data unless you opt in to deletion.

### Traffic sources in detail

Since 1.4.0 the plugin can record which kind of visit a click came from. The existing hourly counter is written exactly as before; when the visit's source is known, a second hourly total is kept per link, channel, campaign and entry page. Clicks without a known source are "unattributed", and attributed plus unattributed always equals the click report's total.

| Mode | What it does | Stored on the visitor's device |
|---|---|---|
| Off | Nothing extra. Existing sites update to this. | Nothing |
| Landing page only | Attributes clicks on the page the visitor arrived on. New installs start here. | Nothing |
| Whole visit | Also carries the source to later pages in the same tab, for up to 30 minutes of inactivity (checked when a page loads). | One `sessionStorage` key, only for paid, email and listed-campaign visits |

**How the source is chosen**, once per page view, when the page loads:

1. A listed campaign code in the configured parameter (compared in lowercase). Its channel comes from your list.
2. `gclid`, `gbraid`, `wbraid`, `msclkid`, or `utm_medium` of `cpc`, `ppc` or `paid`: paid. `utm_medium` of `email` or `newsletter`: email.
3. The referrer: a search engine is organic search, a social site (or `fbclid`) is social, any other external site is referral. Your own site, its `www` form and the hosts under Settings > Additional internal hosts are not external.

Only codes on your list are ever put in the request or stored. The server applies the current settings to every click, so pages cached before a settings change cannot record something the settings no longer allow; clear your page cache after a change so pages pick up the new settings.

**Limits.** Archive and home page landings are unattributed (the script only loads on single posts and pages). Browsers that strip ad click IDs leave such a visit to be classified by its referrer (organic search or social, not paid); a campaign code in your own parameter is not stripped. A link opened in a new tab (middle-click, ctrl-click, `target="_blank"`) normally gets no copy of the tab's storage, so whole-visit attribution does not follow into that tab.

**Consent.** With the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) active, a source is used only after consent to the `statistics` category (filter `octk_sources_consent_category`), including waiting while the consent type is still undefined, and is dropped on withdrawal. Any other consent tool can define `window.octkConsent()` (return true or false) and dispatch `octk:consent-change` on `document` when the answer changes. Without consent the click is counted with no source. If your consent tool's script loads late (for example it is delayed until the first interaction), consent counts as pending until it has loaded: this is automatic with the WP Consent API, and for other tools return true from the `octk_sources_consent_expected` filter. With no consent tool present the configured mode simply runs, so choose the mode with your visitors' jurisdiction in mind: whole-visit storage generally needs consent in the UK and EU.

**Site hook.** A site that already works out the visit's source in its own script (for example to tag affiliate links) can hand its answer to the plugin, so the tag on the link and the recorded campaign always agree:

```php
add_filter( 'octk_sources_hook', '__return_true' );
```

```js
// A function or a plain value. Computed once per page view by your script.
window.octkSource = function () {
	return { channel: 'paid', campaign: 'spring-sale', entry: 123 }; // use this
	// return false;             // not a paid visit: the plugin detects other channels only
	// return { cleared: true }; // unattributed
};
```

With the filter on, your script owns storage and expiry and the plugin never reads or writes `sessionStorage`; if `window.octkSource` is still undefined when a link is clicked, or it throws, the click is counted with no source. Without the filter, `window.octkSource` is ignored. The script that defines it must not be delayed until interaction.

**Delayed JavaScript.** The plugin's scripts are excluded from WP Rocket's "Delay JavaScript execution" automatically. In other optimisers, exclude `hopcount-click-tracking/js/` and the inline script containing `octkConfig`.

### Abuse protection

The endpoint is public by design (it has to work from cached pages), so anyone can POST to it. The worst a flood can do is inflate counts for links whose tokens the attacker has seen; nothing is stored per request and unknown tokens are rejected with a cheap 4xx. Still, put a limit in front of it. Layers, outermost first:

1. **Rate limit at the edge (recommended).** The built-in limiter is off by default and fails open, so an edge rule is the primary defence.
   - **Cloudflare (free plan includes one rate-limiting rule):** Security > WAF > Rate limiting rules > Create rule. Expression: `URI Path equals /wp-json/octk/v1/click` and `Request Method equals POST`. Characteristic: IP. Rate: 10 requests per 10 seconds. Action: Block for 10 seconds. Real visitors never get near that; a script does within a second.
   - **Other CDNs and WAFs** (Fastly, Bunny, Sucuri, hosting-provider firewalls): the same rule expressed in their terms - match the path and method, key on client IP, block or challenge above roughly 1 request per second.
2. **No CDN? Limit at the web server.** Any server can do this without extra plugins:
   - **nginx:** in the `http` block `limit_req_zone $binary_remote_addr zone=octk:1m rate=1r/s;` then inside the server block `location = /wp-json/octk/v1/click { limit_req zone=octk burst=10 nodelay; try_files $uri /index.php?$args; }`.
   - **Apache:** `mod_ratelimit` cannot count requests, so use `mod_evasive` or `mod_security` with a rule on that path, or ask your host to add one.
   - **Managed hosts** (Kinsta, WP Engine, SiteGround, Cloudways and similar) usually expose a per-path rate limit or a firewall rule in their control panel; the numbers above apply.
3. **Built-in per-IP limiter** (Settings > Rate limiting): a fixed window on your persistent object cache, 60 clicks per minute per IP by default. IPv6 visitors are counted per /64 network (filter `octk_rate_limit_ipv6_prefix`), since one visitor can change address freely inside theirs. Use it as a second layer when you have Redis or Memcached; it fails open when the cache is unavailable, which is why it is not the first line.
4. **Origin check (optional, since 1.4.0):** `add_filter( 'octk_check_origin', '__return_true' );` refuses clicks that a browser sends from a page on another site, before any counting and before the rate limiter. It uses the `Sec-Fetch-Site` and `Origin` headers: same-origin requests pass; same-site and cross-site requests pass only from an origin on the allowed list (your home and site URL; add a `www` alias or a separate front end with `octk_allowed_origins`); requests with neither header (non-browser clients) pass. It stops other people's pages inflating your counts through their visitors; it does not stop a script that forges headers, so it does not replace a rate limit. One case to know: an allowed alias that serves pages with `Referrer-Policy: no-referrer` sends `Origin: null` and is refused.
5. **Always on:** token syntax validation, POST-only, cheap 4xx for unknown tokens, master switch (403s every beacon, including from cached pages), bounded counters, and no writes to link metadata from the public side.

### Requirements

- WordPress 6.5 or newer, single site (multisite is refused at activation)
- PHP 8.0 or newer
- Optional: a persistent object cache (for example Redis) if you enable the built-in rate limiter

### Other ways to install

**From WordPress.org**

1. In wp-admin go to **Plugins > Add New** and search for "Hopcount Click Tracking".
2. Install and activate.

**From a release zip**

1. Download `hopcount-click-tracking-x.y.z.zip` from the [latest release](https://github.com/idkfa2/hopcount-click-tracking/releases/latest).
2. In wp-admin go to **Plugins > Add New > Upload Plugin**, upload the zip and activate.

**From source**

1. Copy the `hopcount-click-tracking/` folder into `wp-content/plugins/`.
2. Activate **Hopcount Click Tracking**.

Tables and the daily retention cron are created on activation; schema migrations run automatically on load. Visit **Click Tracking > Settings** to review the defaults.

Links are registered the first time a post renders uncached, so if you run a page cache, purge it once after activation to pick up existing content.

### Upgrading from 1.0.x

Version 1.1.0 changed only the plugin name and folder: `outbound-click-tracking` became `hopcount-click-tracking`. Nothing in the code prefix, hooks, tables, options or REST route changed, so no data migration runs. Deactivate the old folder, upload the new one, activate it, and delete the old folder. Settings, labels and click counts are all preserved.

### Upgrading from the pre-1.0 release

Version 1.0.0 renamed the plugin (slug, prefix, hooks and REST route) to `octk_`. Existing data is adopted automatically on the first load: tables, options, the retention cron, transients and the dashboard widget preference are renamed in place. Nothing is copied and nothing is deleted.

1. Back up the database.
2. Upload the new `hopcount-click-tracking/` folder next to the old one.
3. Deactivate **Click Tracking** (the old plugin). The migration refuses to run while it is active.
4. Activate **Hopcount Click Tracking**. Check **Click Tracking > Status**: "Legacy data migration" should read "not needed or complete".
5. Purge any page cache, then delete the old plugin folder (its uninstall routine keeps data by default).
6. Update anything that referenced the old names: filters in site code, and any CDN or WAF rule on the old endpoint path (now `/wp-json/octk/v1/click`).

If the migration finds a problem it shows an admin notice with the reason and retries on every page load; tracking and reports stay paused until it completes.

### Development

Requires Docker and Node 20 (`.nvmrc`).

```sh
npm install
npx wp-env start                       # dev site on localhost:8888, tests on 8889
docker run --rm -v "$PWD/tests":/app -w /app composer:2 install
npx wp-env run tests-cli --env-cwd=octk-tests vendor/bin/phpunit
npm run test:js                        # browser scripts (node --test + jsdom)
npx wp-env run cli wp plugin check hopcount-click-tracking --categories=plugin_repo
```

Layout: `hopcount-click-tracking/` is the plugin and the only folder that ships; `tests/` is the PHPUnit suite (runs inside the wp-env tests container) and `tests/js/` the tests for the two browser scripts; `wp-org-assets/` holds the WordPress.org banner, icon and screenshots (SVN `assets/`, not part of the plugin).

### Releasing

Tag `vX.Y.Z` and build the distributable zip from the tag:

```sh
mkdir -p build
git archive --format=zip --prefix=hopcount-click-tracking/ \
  --output=build/hopcount-click-tracking-X.Y.Z.zip vX.Y.Z:hopcount-click-tracking
```

The zip contains a single `hopcount-click-tracking/` root with `hopcount-click-tracking.php` and `readme.txt` directly inside it (dot-files are excluded via `export-ignore`). Attach it to the GitHub release.

### License

GPL-2.0-or-later. See [LICENSE](LICENSE).

