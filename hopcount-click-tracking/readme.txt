=== Hopcount Click Tracking ===
Contributors: aph5
Tags: outbound links, affiliate, click tracking, analytics, privacy
Requires at least: 6.5
Tested up to: 7.1
Stable tag: 1.4.0
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Counts clicks on outbound and affiliate links without redirects, cookies, per-click rows or personal data. Works behind full-page caches.

== Description ==

Hopcount Click Tracking records how often visitors click the outbound and affiliate links in your posts and pages, and shows the totals in wp-admin. It does this without redirecting or cloaking anything: your links keep their real href. If you already use cloaked links on your own site (Redirection, Pretty Links, ThirstyAffiliates, a server rule), those are followed and counted under their real destination too, best-effort.

**What it stores**

* Hourly click counts per link. That is the whole data model: no per-click rows, no IP addresses, no user agents, no referrers, no user IDs, no cookies.
* Which post each link appeared in, the destination URL and its host, and the link text (used as an automatic label).
* Optionally (traffic sources, since 1.4.0): hourly click counts per link split by channel, a campaign code from your own list, and the page the visitor arrived on. Still totals only.

With traffic sources off, there is nothing to anonymise and nothing to disclose in a privacy policy beyond "aggregate click counts are kept". With them on, see the consent question in the FAQ; the plugin adds suggested wording for the mode you use to the WordPress privacy policy guide.

**How it works**

1. When a post renders, eligible outbound links get a short server-generated token attribute. Ordinary links to your own site (and any hosts you list as internal) are skipped. A same-site link that your site answers with an off-site redirect (a cloaked affiliate link) is treated as outbound and tracked under the redirect's destination.
2. A small deferred script (about 1.1 KB compressed) sends a beacon to a REST endpoint when a link is activated, including middle-click and keyboard activation.
3. The endpoint resolves the token and increments the hourly counter.
4. If traffic sources are on, a second small script (about 2.6 KB compressed, not loaded otherwise) works out the visit's source and adds it to the beacon.

Because the token lives in the rendered HTML, the plugin keeps working behind WP Rocket, WP Super Cache, Cloudflare APO and similar full-page caches. Cached page views cost zero database queries; only the click itself reaches PHP.

**Reporting**

* Report screen with date presets or a custom range, host filter, one search box across post titles, destination URLs and labels, per-link or per-page totals, summary cards and CSV export.
* Traffic sources tab: clicks per link by channel, campaign and entry page, with its own filters and CSV export.
* Labels screen to give any destination URL a friendly name.
* Dashboard widget with the top links for today, yesterday, 7, 30 or 90 days.
* Status screen showing schema, cron and rate-limiter health.

**Operations**

* Bounded retention: hourly rows older than the configured window (default 24 months) are pruned daily.
* Layered abuse protection: the endpoint is POST-only and token-validated, an optional built-in per-IP limiter runs on your persistent object cache, an optional check refuses clicks sent from pages on other sites, and the documentation recommends a CDN or WAF rate-limiting rule.
* Uninstall keeps your data unless you opt in to deletion.
* Two filters let you grant report and label access to editors or authors.

**Compared with redirect-based link plugins**

Redirect or "cloaking" plugins route every click through your server and typically store one row per click. This plugin keeps links as real hrefs, records aggregates only, and adds no PHP work to cached page views.

== Installation ==

1. Upload the `hopcount-click-tracking` folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin. The tables and the daily retention task are created on activation.
3. Review **Click Tracking > Settings** (master switch, excluded roles, traffic sources, internal hosts, retention, rate limiting).
4. If you run a page cache, purge it once so existing posts are annotated on their next render.

= Upgrading from the pre-1.0 release =

Upload this plugin next to the old one, deactivate the old plugin first, then activate this one. Existing tables, settings and the widget preference are renamed in place automatically. Check **Click Tracking > Status** afterwards, purge your page cache, then delete the old plugin folder. Update any site code using the old filter names and any CDN or WAF rule on the old endpoint path.

== Frequently Asked Questions ==

= Does it work with caching plugins and CDNs? =

Yes, by design. The tracking token is part of the cached HTML and the click beacon goes to a REST endpoint that bypasses page caches. WP Rocket, WP Super Cache, W3 Total Cache, Cloudflare APO and similar all work. One thing to check: if an optimisation plugin delays JavaScript until the visitor interacts, exclude this plugin's scripts from that (see the question on delayed JavaScript below; WP Rocket is handled automatically).

= Does it store IP addresses or any personal data? =

No. Only hourly aggregate counts per link are stored. The optional rate limiter keeps a short-lived per-IP counter in your object cache (about two minutes; for IPv6 it is per /64 network, not per address) and never writes it to the database. The optional traffic sources feature adds a channel, a campaign code from your own list and an entry page to the hourly counts; see the next questions.

= Is it GDPR friendly? =

There are no cookies, no personal data and no per-visitor records. With traffic sources off, nothing is read from or stored on the visitor's device. With traffic sources on, see "Do traffic sources need a consent banner?" below. Always check with your own adviser for your specific situation.

= Can it tell me which kind of visit a click came from? =

Yes, since 1.4.0, under **Click Tracking > Settings > Traffic sources**. Each click can be counted against a channel (paid, email, organic search, social or referral), a campaign code from a list you set, and the page the visitor arrived on. Clicks with no known source are shown as Unattributed, so the totals always add up to the click counts you already have. Only hourly totals are stored; there are still no per-click rows and no visitor identifiers.

There are three modes:

* **Off.** Nothing extra is recorded. This is what existing sites get when they update.
* **Landing page only.** Records the source for clicks on the page a visitor arrives on. A script reads the page address and the referrer in the browser and stores nothing on the visitor's device. New installs start here.
* **Whole visit.** Also carries the source to later pages in the same browser tab, for up to 30 minutes of inactivity. It keeps one value in the tab's session storage, and only for paid, email and listed-campaign visits.

How the channel is chosen, in order: a campaign code you have listed (in the URL parameter you choose, `utm_campaign` by default); `gclid`, `gbraid`, `wbraid`, `msclkid` or `utm_medium` of cpc, ppc or paid for paid; `utm_medium` of email or newsletter for email; then the referrer for organic search, social and referral. Only campaign codes on your list are ever sent or stored; any other value of the parameter is ignored.

Known limits: archive and home page landings are unattributed. Some browsers remove ad click IDs from links, and such a visit is then counted from its referrer (organic search or social) instead of paid; a campaign code in your own parameter avoids this. A link opened in a new tab does not carry a whole-visit source into that tab.

= Do traffic sources need a consent banner? =

That depends on the mode and on where your visitors are; check with your own adviser. With traffic sources **off**, the plugin reads and stores nothing on the visitor's device. **Landing page only** reads the page address and referrer in the browser and stores nothing on the device. **Whole visit** keeps one value in the tab's session storage, which in the UK and EU generally needs the visitor's consent.

If the WP Consent API plugin is active, the source is only used once the visitor has consented to the `statistics` category (changeable with the `octk_sources_consent_category` filter), and it is dropped if consent is withdrawn. Other consent tools can define `window.octkConsent()` returning true or false, and dispatch an `octk:consent-change` event on `document` when the answer changes; with such a tool, also return true from the `octk_sources_consent_expected` filter so the plugin waits for the tool's script to load. Without consent the click is still counted, with no source.

The browser sends its usual `Referer` header with the click request, and your server's access logs record page addresses as they do for any request. That is outside this plugin.

= My optimisation plugin delays JavaScript. Does that matter? =

Yes. A script that is delayed until the visitor's first interaction can miss the very click it should count, and the traffic source is worked out when the script loads. WP Rocket's "Delay JavaScript execution" is handled automatically from 1.4.0. In other optimisers (LiteSpeed Cache, Perfmatters, Flying Scripts and similar), exclude `hopcount-click-tracking/js/` and the inline script containing `octkConfig` from delaying. Deferring is fine.

= Does it change my links or redirect visitors? =

No. Links keep their original href. The plugin only adds a data attribute at render time.

= What counts as an outbound link? =

Any link in post or page content whose host is not your site (including its www and non-www forms) and not in your internal-hosts list. Links elsewhere in the theme (menus, widgets, footers) are not tracked.

= I use cloaked links like /go/product or /recommends/product. Are they counted? =

Yes, since 1.2.0. The plugin sends a small signed request for each same-site link to your own server, with redirects disabled, and reads the answer. If the answer is a redirect to another host, the link is tracked under that destination, exactly like a link written out in full, so the host filter, labels and grouping all work. If the answer is a normal page, a 404 or an on-site redirect, the link stays untracked. Redirects made by Redirection, Pretty Links, ThirstyAffiliates, your web server or your host all look the same to this check. Answers are kept in a small table and re-checked about once a week by WP-Cron. It is best-effort: redirects that depend on cookies, geography or the request method are not seen, and redirect rules applied at a CDN in front of your origin are not visible to it.

= Will the redirect check slow my site down or overload the server? =

No. Work is bounded by content, not by traffic: one row per distinct same-site link, checked about once a week. An uncached page view checks at most three never-seen links with a three-second budget; everything else is done by cron in small batches. Any transport error pauses all checks for an hour, there is a daily cap of 10,000 requests, and the Status screen shows the state. Fully cached page views never touch it. To turn the feature off entirely, define the constant `OCTK_DISABLE_RESOLVE` as true or return false from the `octk_resolve_enabled` filter; behaviour then matches 1.1.x.

= Which users are tracked? =

Visitors and logged-in users whose role is not in the excluded-roles list (administrators and editors by default).

= Can editors or authors see the report? =

Yes, by adding two filters in a small site plugin or your theme's functions.php:

`add_filter( 'octk_report_capability', fn() => 'edit_published_posts' );`
`add_filter( 'octk_label_capability', fn() => 'edit_published_posts' );`

= Does it support multisite? =

Not yet. Activation on a multisite network is refused.

= What happens on uninstall? =

Data is kept by default. Tick the option on the Settings screen if you want the tables and settings removed when the plugin is deleted.

== Screenshots ==

1. Report: the most-clicked links for the chosen period, with totals at the top.
2. Traffic sources: one link's clicks split by search, paid campaigns, email and unattributed visits.
3. Dashboard widget with the top links for the selected period.
4. Labels: readable names for destination URLs.
5. Settings: tracking, traffic sources, internal hosts, retention, rate limiting and uninstall behaviour.
6. Status: schema, cron, limiter and traffic-source health, plus failure counters.

== Changelog ==

= 1.4.0 =
* New: traffic sources. Each click can be counted against a channel (paid, email, organic search, social, referral), a campaign code from a list you set, and the page the visitor arrived on. Three modes under Settings: Off, Landing page only, Whole visit. Existing sites update with it off; new installs start on Landing page only. Hourly totals only, in one new table (schema version 4).
* New "Traffic sources" tab on the Report, with channel and campaign filters, an Unattributed row per link so totals always match the click report, and its own CSV export. Existing reports, the widget and existing CSV exports are unchanged.
* Consent: works with the WP Consent API, or with a `window.octkConsent()` function from any other consent tool. Without consent the click is still counted, with no source. Suggested privacy policy wording is added to the WordPress privacy guide.
* New optional check that refuses clicks sent from pages on other sites (filter `octk_check_origin`, off by default).
* The built-in rate limiter now counts IPv6 visitors per /64 network, so one visitor cannot get round it by changing address.
* Fixed: a search containing "&", "#", "+" or percent-encoded characters (any pasted affiliate URL) was altered in the Export CSV link, the column sort links, "See all links", "Clear filter" and "Search All", so the CSV could contain rows the screen did not show.
* Fixed: if registering new links failed during a page view (for example two visitors opening a just-published post at the same moment), the page could be cached without tracking and its clicks went uncounted until the next purge. The plugin now retries, picks up what the other request saved, asks page caches not to store a page it could not finish, and shows a count of such failures on the Status screen.
* Fixed: a double-click on a link was counted twice.
* Fixed: data retention could remove part of the oldest day the Report still offers, and could be up to three days out at the end of a month.
* Fixed: a fatal error when another plugin fired `save_post` with only one argument.
* Fixed: the dashboard widget could cut a long post title in the middle of a character code.
* The plugin's scripts are excluded from WP Rocket's "Delay JavaScript execution" automatically.
* New filters `octk_sources_hook`, `octk_sources_consent_category`, `octk_sources_consent_expected`, `octk_check_origin`, `octk_allowed_origins`, `octk_origin_allowed`, `octk_rate_limit_ipv6_prefix`; new actions `octk_sources_settings_changed`, `octk_registration_failed`.
* Frontend scripts change, so purge your page cache after updating.

= 1.3.2 =
* CSV export reads every matching row from one consistent view of the database. Before, an export of more than 1,000 rows was read in pieces, and a click (or a title or label edit, or the retention cleanup) landing between two pieces could repeat one row and leave out another. Row order and click totals now reflect the moment the export started; post titles and links are current.
* Large exports keep memory use low: rows are held in a temporary file while the export is prepared.
* If the report query fails part-way, the export now says so instead of ending early as if there were no more rows. The Report table shows its error message in the same case instead of an empty page.

= 1.3.1 =
* The Report's host filter is now a text box with suggestions (the most-clicked hosts in the selected range). The old drop-down listed only the first 200 hosts alphabetically, so busy hosts late in the alphabet could not be chosen, and a host outside that list was lost when the form was submitted again. Any host can be typed, and a pasted URL is reduced to its host.
* CSV export: source titles are plain text. "&" no longer appears as "&#038;", and curly quotes are real characters. The spreadsheet formula guard still applies.
* Cloaked-link checks: old daily request counters are now cleaned up, not just yesterday's; a redirect that sends the Location header twice now uses the first value instead of the text "Array"; ordinary page views no longer run two database checks looking for a probe signature they do not carry.

= 1.3.0 =
* Report search now looks everywhere by default: the new "All" mode matches each word against the source post title, the destination URL or the link label, so "hone" finds every Hone Health link and "joe rogan hone" finds the Hone links on Joe Rogan posts. "Source content" and "Destination" remain as narrower options.
* A full affiliate URL pasted into the search box now matches. Previously the percent-encoded parts (%3A, %2F) were stripped before searching. Searches longer than 2048 characters are refused rather than shortened.
* "&amp;" and common numeric entities in post titles and labels now match what you type ("R&D" finds a title stored as "R&amp;D").
* When a Source content or Destination search finds nothing but "All" would, the Report says how many clicks match and links there.
* New "Group by: Page" option totals the matching links on each post (links, clicks, last activity). "See all links" on a page row opens the links behind that total. CSV export follows the grouping (page exports have their own file name and columns; link exports are unchanged).
* Destination URLs in the Report are shown decoded and shortened in the middle, so links that differ only at the end can be told apart.

= 1.2.0 =
* Cloaked links on your own site (for example /go/product or /recommends/product created by Redirection, Pretty Links, ThirstyAffiliates or a server rule) are now tracked under their real destination. The plugin asks your own server where the link goes, with a signed request that never renders a page, and records the answer in two new tables (schema version 3). Answers are refreshed weekly by WP-Cron and are bounded by a per-render budget, a per-run budget, a daily cap and a circuit breaker.
* Status screen: new rows for the resolution state, counts, probes today, the probe route and the cron, plus a "Clear resolution cache" button.
* New filters `octk_resolve_enabled`, `octk_pre_resolve_same_site`, `octk_resolve_ttl`, `octk_resolve_daily_cap`, `octk_resolve_probe_origin`, `octk_resolve_probe_sslverify`; new action `octk_resolution_changed`; new constant `OCTK_DISABLE_RESOLVE`.
* Frontend output changes on pages that contain cloaked links, so purge your page cache after updating.

= 1.1.1 =
* Every database query now passes table names through wpdb::prepare() (%i placeholders) and the report sort clause is chosen from a fixed list of complete ORDER BY strings. No behaviour change; addresses the WordPress.org plugin review feedback.

= 1.1.0 =
* Renamed to Hopcount Click Tracking (slug and text domain `hopcount-click-tracking`). Code prefix, hooks, tables, options and the REST route are unchanged, so existing data and site code carry over.

= 1.0.1 =
* Legacy data adoption now verifies every copied option and user preference before removing the source, checks that the old cron hook was cleared, and records the schema version only after the migrated tables pass the structure probe.
* Plugin URI points at the public GitHub repository.

= 1.0.0 =
* First WordPress.org release. Pre-1.0 installs are migrated automatically on first load.
* Breaking: all hooks, the REST route and the link attribute now use the `octk` prefix.
* All strings are translatable.
* Admin styles and scripts use the WordPress enqueue API.

= 0.6.0 =
* Dashboard widget lists the top 10 links.

= 0.5.x =
* De-branded for general use; CSV export filename includes the date range; documentation added.

= 0.3.x to 0.4.x =
* Report search rework, per-post link pinning, security hardening.

= 0.1.0 to 0.3.1 =
* Initial private releases: token annotation, beacon listener, REST endpoint, hourly aggregates, Report, Labels, Settings and Status screens, dashboard widget, retention, rate limiter, CSV export.

== Upgrade Notice ==

= 1.4.0 =
Adds optional traffic sources (off on existing sites), fixes report links that altered searches containing "&", and several smaller fixes. Adds one table. Purge your page cache after updating.

= 1.3.2 =
CSV exports over 1,000 rows no longer repeat or skip rows when clicks arrive mid-export. Admin only; no cache purge needed.

= 1.3.1 =
Report host filter reaches every host, CSV titles are plain text, and small cloaked-link fixes. No cache purge needed.

= 1.3.0 =
Report search covers titles, destinations and labels by default, pasted URLs match, and results can be totalled per page. Admin screens only; no cache purge needed.

= 1.2.0 =
Cloaked same-site links are now tracked under their real destination. Adds two tables and a WP-Cron job; purge your page cache after updating so the new tokens appear.

= 1.1.0 =
Plugin folder renamed to hopcount-click-tracking. Deactivate the old folder, upload the new one, activate. Data and settings are preserved.

= 1.0.1 =
Hardening of the pre-1.0 data migration. No functional changes for fresh installs.

= 1.0.0 =
Renamed plugin. Deactivate the pre-1.0 plugin before activating this one; data migrates automatically. Site code using the old filter names and any rate-limit rule on the old endpoint path must be updated.
