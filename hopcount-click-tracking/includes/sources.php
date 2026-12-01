<?php
/**
 * Traffic sources (1.4.0): which kind of visit a click came from.
 *
 * A second hourly aggregate next to octk_clicks_hourly, keyed by link, hour,
 * channel, campaign code and entry page. No per-click rows, no visitor
 * identifiers. The base hourly counter is always written first and is never
 * affected by anything in this file.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fixed channel list. The integer is what is stored (TINYINT); 0 is never
 * stored and stands for "unattributed" in report rows.
 */
const OCTK_CHANNELS = array(
	'paid'           => 1,
	'email'          => 2,
	'organic_search' => 3,
	'social'         => 4,
	'referral'       => 5,
);

const OCTK_SOURCES_MAX_CAMPAIGNS = 25;

/**
 * Most distinct source rows (channel x campaign x entry page) one link can
 * have in one hour (a soft cap: clicks arriving at the same moment can each
 * pass it). Real traffic stays far below it; it bounds what forged
 * requests rotating the entry page can add to the table.
 */
const OCTK_SOURCES_MAX_ROWS_PER_LINK_HOUR = 50;
const OCTK_CAMPAIGN_RE           = '/^[a-z0-9_-]{1,40}$/';
const OCTK_SOURCES_PARAM_RE      = '/^[A-Za-z0-9_.-]{1,40}$/';
const OCTK_SOURCES_PARAM_DEFAULT = 'utm_campaign';

function octk_table_sources(): string {
	global $wpdb;
	return $wpdb->prefix . 'octk_clicks_sources';
}

/**
 * Channel label for screens. Slugs (the array keys of OCTK_CHANNELS, plus
 * 'unattributed') are what CSV files and URLs carry.
 */
function octk_channel_label( string $slug ): string {
	switch ( $slug ) {
		case 'paid':
			return __( 'Paid', 'hopcount-click-tracking' );
		case 'email':
			return __( 'Email', 'hopcount-click-tracking' );
		case 'organic_search':
			return __( 'Organic search', 'hopcount-click-tracking' );
		case 'social':
			return __( 'Social', 'hopcount-click-tracking' );
		case 'referral':
			return __( 'Referral', 'hopcount-click-tracking' );
		default:
			return __( 'Unattributed', 'hopcount-click-tracking' );
	}
}

/** Stored channel integer to slug; anything unknown is 'unattributed'. */
function octk_channel_slug( int $id ): string {
	$slug = array_search( $id, OCTK_CHANNELS, true );
	return is_string( $slug ) ? $slug : 'unattributed';
}

/**
 * Mode: 'off' (nothing extra recorded), 'landing' (clicks on the page the
 * visitor arrived on) or 'visit' (the source follows the visitor through
 * the tab). A missing or invalid option is 'off'.
 */
function octk_sources_mode(): string {
	$mode = get_option( 'octk_sources_mode', 'off' );
	return in_array( $mode, array( 'landing', 'visit' ), true ) ? $mode : 'off';
}

function octk_sanitize_sources_mode( $value ): string {
	return in_array( $value, array( 'landing', 'visit' ), true ) ? $value : 'off';
}

/** URL parameter that carries a campaign code. */
function octk_sources_param(): string {
	$param = get_option( 'octk_sources_param', OCTK_SOURCES_PARAM_DEFAULT );
	return ( is_string( $param ) && 1 === preg_match( OCTK_SOURCES_PARAM_RE, $param ) ) ? $param : OCTK_SOURCES_PARAM_DEFAULT;
}

function octk_sanitize_sources_param( $value ): string {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( '' === $value ) {
		return OCTK_SOURCES_PARAM_DEFAULT;
	}
	if ( 1 !== preg_match( OCTK_SOURCES_PARAM_RE, $value ) ) {
		add_settings_error( 'octk_sources_param', 'octk_bad_param', __( 'The campaign parameter may only contain letters, digits, dots, hyphens and underscores (40 at most). The default was kept.', 'hopcount-click-tracking' ) );
		return OCTK_SOURCES_PARAM_DEFAULT;
	}
	return $value;
}

/**
 * Current campaign list: code => channel slug. Codes are lowercase
 * [a-z0-9_-]{1,40}; at most OCTK_SOURCES_MAX_CAMPAIGNS. Re-validated on
 * read so a hand-edited option can never widen what the endpoint accepts.
 *
 * @return array<string, string>
 */
function octk_sources_campaigns(): array {
	$stored = get_option( 'octk_sources_campaigns', array() );
	if ( ! is_array( $stored ) ) {
		return array();
	}
	$out = array();
	foreach ( $stored as $code => $channel ) {
		$code = (string) $code;
		if ( 1 === preg_match( OCTK_CAMPAIGN_RE, $code ) && is_string( $channel ) && isset( OCTK_CHANNELS[ $channel ] ) ) {
			$out[ $code ] = $channel;
		}
		if ( count( $out ) >= OCTK_SOURCES_MAX_CAMPAIGNS ) {
			break;
		}
	}
	return $out;
}

/**
 * Settings textarea, one campaign per line: "code" (channel paid) or
 * "code = channel". Codes are lowercased; anything that is not a valid code
 * or channel is rejected with a settings error, never altered to fit.
 *
 * @return array<string, string> code => channel slug.
 */
function octk_sanitize_sources_campaigns( $value ): array {
	// The Settings API sanitizes twice when the option is first created; the
	// second pass receives the array returned by the first.
	if ( is_array( $value ) ) {
		$lines = array();
		foreach ( $value as $code => $channel ) {
			$lines[] = $code . ' = ' . ( is_string( $channel ) ? $channel : '' );
		}
	} else {
		$lines = preg_split( '/[\r\n]+/', (string) $value );
	}

	$out = array();
	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( '' === $line ) {
			continue;
		}
		$parts   = preg_split( '/\s*[=:,]\s*|\s+/', $line, 2 );
		$code    = strtolower( trim( $parts[0] ) );
		$channel = isset( $parts[1] ) ? strtolower( trim( $parts[1] ) ) : 'paid';
		$channel = str_replace( array( ' ', '-' ), '_', $channel );
		if ( 'search' === $channel || 'organic' === $channel ) {
			$channel = 'organic_search';
		}

		if ( 1 !== preg_match( OCTK_CAMPAIGN_RE, $code ) ) {
			/* translators: %s: the rejected line as entered. */
			add_settings_error( 'octk_sources_campaigns', 'octk_bad_campaign', sprintf( __( 'Ignored invalid campaign code (use a-z, 0-9, hyphen, underscore; 40 at most): %s', 'hopcount-click-tracking' ), esc_html( $line ) ) );
			continue;
		}
		if ( ! isset( OCTK_CHANNELS[ $channel ] ) ) {
			/* translators: %s: the rejected line as entered. */
			add_settings_error( 'octk_sources_campaigns', 'octk_bad_channel', sprintf( __( 'Ignored campaign with an unknown channel (use paid, email, organic_search, social or referral): %s', 'hopcount-click-tracking' ), esc_html( $line ) ) );
			continue;
		}
		if ( ! isset( $out[ $code ] ) && count( $out ) >= OCTK_SOURCES_MAX_CAMPAIGNS ) {
			/* translators: 1: maximum number of campaigns, 2: the rejected line as entered. */
			add_settings_error( 'octk_sources_campaigns', 'octk_too_many_campaigns', sprintf( __( 'Only %1$d campaigns can be listed; ignored: %2$s', 'hopcount-click-tracking' ), OCTK_SOURCES_MAX_CAMPAIGNS, esc_html( $line ) ) );
			continue;
		}
		$out[ $code ] = $channel;
	}
	return $out;
}

/**
 * Whether a site plugin has declared that it provides window.octkSource.
 * Server-side on purpose: the listener must know before any script runs.
 */
function octk_sources_hook_declared(): bool {
	return (bool) apply_filters( 'octk_sources_hook', false );
}

/** WP Consent API category checked in the browser before a source is used. */
function octk_sources_consent_category(): string {
	$category = (string) apply_filters( 'octk_sources_consent_category', 'statistics' );
	return 1 === preg_match( '/^[a-z-]{1,40}$/', $category ) ? $category : 'statistics';
}

/**
 * Whether the page will carry a consent tool the browser script must wait
 * for. True when the WP Consent API plugin is active; a site using another
 * tool through window.octkConsent() returns true from the filter. Without
 * this the script cannot tell "no consent tool" from "tool not loaded yet"
 * (for example a consent script delayed until the first interaction).
 */
function octk_sources_consent_expected(): bool {
	return (bool) apply_filters( 'octk_sources_consent_expected', function_exists( 'wp_has_consent' ) );
}

/* ---------------------------------------------------------------------- */
/* Schema v4                                                               */
/* ---------------------------------------------------------------------- */

function octk_schema_v4_ready( bool $recheck = false ): bool {
	static $ready = null;
	if ( null !== $ready && ! $recheck ) {
		return $ready;
	}
	global $wpdb;
	$suppress = $wpdb->suppress_errors( true );
	$probe    = $wpdb->query( $wpdb->prepare( 'SELECT link_id, bucket_start_utc, channel, campaign, entry_id, hits FROM %i LIMIT 1', octk_table_sources() ) );
	$wpdb->suppress_errors( $suppress );
	$ready = false !== $probe;
	return $ready;
}

/**
 * v4: the sources aggregate. One row per link, hour, channel, campaign and
 * entry page. Idempotent (IF NOT EXISTS); no campaigns table.
 */
function octk_migration_4(): bool {
	global $wpdb;

	$charset_collate = $wpdb->get_charset_collate();

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $charset_collate is wpdb::get_charset_collate(); the table name is prepared.
	$ok = false !== $wpdb->query( $wpdb->prepare(
		"CREATE TABLE IF NOT EXISTS %i (
			link_id BIGINT UNSIGNED NOT NULL,
			bucket_start_utc DATETIME NOT NULL,
			channel TINYINT UNSIGNED NOT NULL,
			campaign VARCHAR(40) NOT NULL DEFAULT '',
			entry_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (link_id, bucket_start_utc, channel, campaign, entry_id),
			KEY bucket_start_utc (bucket_start_utc)
		) ENGINE=InnoDB {$charset_collate}",
		octk_table_sources()
	) );
	if ( ! $ok ) {
		octk_log( 'migration 4: creating sources table failed: ' . $wpdb->last_error );
		return false;
	}
	return octk_schema_v4_ready( true );
}

/**
 * Mode for an install that has never had the setting. New installs start
 * on landing-page-only; anything that looks like an existing install starts
 * off. "Existing" includes the adoption crash window, where both version
 * markers are gone but the tables are still there.
 */
function octk_sources_default_mode( bool $has_marker, bool $has_tables ): string {
	return ( $has_marker || $has_tables ) ? 'off' : 'landing';
}

/**
 * Decide and persist the default mode once, before any adoption or DDL can
 * change what "existing" looks like. True when the option is in place.
 */
function octk_sources_default_decide(): bool {
	if ( false !== get_option( 'octk_sources_mode', false ) ) {
		return true;
	}
	global $wpdb;

	$has_marker = false !== get_option( 'octk_schema_version', false ) || false !== get_option( 'flhct_schema_version', false );
	$has_tables = false;
	if ( ! $has_marker ) {
		foreach ( array( 'octk_', 'flhct_' ) as $prefix ) {
			foreach ( OCTK_LEGACY_TABLES as $suffix ) {
				if ( octk_base_table_exists( $wpdb->prefix . $prefix . $suffix ) ) {
					$has_tables = true;
					break 2;
				}
			}
		}
	}

	$mode = octk_sources_default_mode( $has_marker, $has_tables );
	add_option( 'octk_sources_mode', $mode );
	return get_option( 'octk_sources_mode', false ) === $mode;
}

/* ---------------------------------------------------------------------- */
/* Endpoint side                                                           */
/* ---------------------------------------------------------------------- */

/**
 * Whether a post can be an entry page: published and publicly viewable.
 * get_post() is object-cached, so repeat beacons for one entry are cheap.
 */
function octk_valid_entry_post( int $post_id ): bool {
	if ( $post_id <= 0 ) {
		return false;
	}
	$post = get_post( $post_id );
	return $post instanceof WP_Post && 'publish' === $post->post_status && is_post_publicly_viewable( $post );
}

/**
 * Turn the optional beacon fields into what may be stored, enforcing the
 * CURRENT settings on every beacon. Pages cached before a settings change
 * keep sending what their old config told them to; this is what keeps them
 * correct. Returns null when nothing is to be stored (the base click is
 * recorded either way).
 *
 * - Off: every field ignored.
 * - Campaign: kept only if on the current list; its channel always comes
 *   from the current list, never from the browser.
 * - Channel: kept only if in the fixed list.
 * - Landing page only: fields kept only when `entry` is missing or is the
 *   page the clicked link is on. Stops a page cached in whole-visit mode
 *   from recording a carried source as a landing.
 * - Whole visit: `entry` must be a published, public post, else 0.
 *
 * @param mixed $ch    Raw channel field.
 * @param mixed $cmp   Raw campaign field.
 * @param mixed $entry Raw entry-page field.
 * @return array{channel: int, campaign: string, entry_id: int}|null
 */
function octk_normalize_source( $ch, $cmp, $entry, int $link_source_id ): ?array {
	$mode = octk_sources_mode();
	if ( 'off' === $mode ) {
		return null;
	}

	$campaign = '';
	$channel  = '';
	if ( is_string( $cmp ) && '' !== $cmp ) {
		$code      = strtolower( $cmp );
		$campaigns = octk_sources_campaigns();
		if ( 1 === preg_match( OCTK_CAMPAIGN_RE, $code ) && isset( $campaigns[ $code ] ) ) {
			$campaign = $code;
			$channel  = $campaigns[ $code ];
		}
	}
	if ( '' === $channel && is_string( $ch ) && isset( OCTK_CHANNELS[ $ch ] ) ) {
		$channel = $ch;
	}
	if ( '' === $channel ) {
		return null;
	}

	$entry_given = null !== $entry && '' !== $entry;
	$entry_id    = ( is_scalar( $entry ) && 1 === preg_match( '/^[0-9]{1,18}$/', (string) $entry ) ) ? (int) $entry : -1;

	if ( 'landing' === $mode ) {
		if ( $entry_given && $entry_id !== $link_source_id ) {
			return null;
		}
		$entry_id = $link_source_id;
	} elseif ( ! octk_valid_entry_post( $entry_id ) ) {
		$entry_id = 0;
	}

	return array(
		'channel'  => OCTK_CHANNELS[ $channel ],
		'campaign' => $campaign,
		'entry_id' => max( 0, $entry_id ),
	);
}

/**
 * Add one click to the sources aggregate. Called only after the base
 * increment succeeded, with the same bucket. A failure is logged and
 * counted; the caller still reports success.
 *
 * @param array{channel: int, campaign: string, entry_id: int} $source
 */
function octk_record_source( int $link_id, string $bucket, array $source ): bool {
	global $wpdb;

	// No schema-version check here: a missing table makes the UPDATE fail,
	// which is counted below, and the cached option can lag the database.

	$table    = octk_table_sources();
	$suppress = $wpdb->suppress_errors( true );

	// The usual case after the first click of an hour: the row exists.
	$result = $wpdb->query(
		$wpdb->prepare(
			'UPDATE %i SET hits = hits + 1 WHERE link_id = %d AND bucket_start_utc = %s AND channel = %d AND campaign = %s AND entry_id = %d',
			$table,
			$link_id,
			$bucket,
			$source['channel'],
			$source['campaign'],
			$source['entry_id']
		)
	);
	if ( 0 === $result ) {
		// New combination for this link and hour: insert it unless the link
		// already has its fill of rows for the hour, in which case the click
		// simply stays unattributed. The count is a plain read in its own
		// statement, not a subquery of the INSERT: INSERT ... SELECT takes
		// shared next-key locks on the range it counts, and two clicks
		// inserting into the same range then deadlock (measured: about one
		// pair in eight). So the cap is soft: clicks arriving together can
		// each pass it, going over by at most their number less one.
		// ON DUPLICATE KEY covers a concurrent request inserting the same row.
		$rows = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE link_id = %d AND bucket_start_utc = %s',
				$table,
				$link_id,
				$bucket
			)
		);
		if ( null === $rows ) {
			$result = false;
		} elseif ( (int) $rows >= OCTK_SOURCES_MAX_ROWS_PER_LINK_HOUR ) {
			$result = 0;
		} else {
			$result = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (link_id, bucket_start_utc, channel, campaign, entry_id, hits)
					VALUES (%d, %s, %d, %s, %d, 1)
					ON DUPLICATE KEY UPDATE hits = hits + 1',
					$table,
					$link_id,
					$bucket,
					$source['channel'],
					$source['campaign'],
					$source['entry_id']
				)
			);
		}
	}
	$wpdb->suppress_errors( $suppress );

	if ( false === $result ) {
		octk_log( 'source increment failed: ' . $wpdb->last_error );
		octk_counter_bump( 'source_write' );
		return false;
	}
	return $result > 0;
}

/* ---------------------------------------------------------------------- */
/* Front end                                                               */
/* ---------------------------------------------------------------------- */

/**
 * Extra listener config when a source mode is on. Per page, so it is safe
 * in cached HTML: `post` is the page being viewed.
 *
 * @return array<string, mixed> Empty when the mode is off.
 */
function octk_sources_listener_config(): array {
	$mode = octk_sources_mode();
	if ( 'off' === $mode ) {
		return array();
	}
	$config = array(
		'sources'   => $mode,
		'param'     => octk_sources_param(),
		'campaigns' => (object) octk_sources_campaigns(),
		'post'      => (int) get_queried_object_id(),
		'hook'      => octk_sources_hook_declared(),
	);
	$category = octk_sources_consent_category();
	if ( 'statistics' !== $category ) {
		$config['consent'] = $category;
	}
	// A consent tool is expected: until its script has loaded the browser
	// treats consent as pending, not as granted.
	if ( octk_sources_consent_expected() ) {
		$config['wait'] = true;
	}
	// Other hosts that belong to this site (Settings > Internal hosts): a
	// referrer from one of them is not a new arrival.
	$hosts = array_values( array_diff( octk_internal_hosts(), octk_site_hosts() ) );
	if ( ! empty( $hosts ) ) {
		$config['hosts'] = array_slice( $hosts, 0, 50 );
	}
	return $config;
}

/**
 * Settings changed: pages cached with the old config keep working (the
 * endpoint enforces the current settings), but purge what we can so they
 * pick up the new ones. Other caches hook octk_sources_settings_changed.
 */
function octk_sources_settings_changed(): void {
	// Once per request: a Settings save can change all three options.
	if ( did_action( 'octk_sources_settings_changed' ) ) {
		return;
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	do_action( 'octk_sources_settings_changed' );
}

/**
 * The parameter or campaign list changed (or was first saved). Front-end
 * output only depends on them while a mode is on, so nothing is purged
 * while it is off. A first save that stores the default changes nothing
 * either: the Settings API creates both options on any save of the screen.
 *
 * @param string $option Option name (add_option_* passes it first).
 * @param mixed  $value  New value on add; unused on update.
 */
function octk_sources_detail_changed( $option = '', $value = null ): void {
	if ( 'off' === octk_sources_mode() ) {
		return;
	}
	if ( 'add_option_octk_sources_param' === current_action() && OCTK_SOURCES_PARAM_DEFAULT === $value ) {
		return;
	}
	if ( 'add_option_octk_sources_campaigns' === current_action() && array() === $value ) {
		return;
	}
	octk_sources_settings_changed();
}
// update_option_* only fires on a real change. The mode option is created by
// the migration (no purge wanted then), so only its updates are watched.
add_action( 'update_option_octk_sources_mode', 'octk_sources_settings_changed', 10, 0 );
add_action( 'update_option_octk_sources_param', 'octk_sources_detail_changed', 10, 0 );
add_action( 'update_option_octk_sources_campaigns', 'octk_sources_detail_changed', 10, 0 );
add_action( 'add_option_octk_sources_param', 'octk_sources_detail_changed', 10, 2 );
add_action( 'add_option_octk_sources_campaigns', 'octk_sources_detail_changed', 10, 2 );

/**
 * Suggested privacy policy text, worded for the current mode.
 */
add_action( 'admin_init', 'octk_register_privacy_content' );
function octk_register_privacy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	$text = '<p>' . esc_html__( 'This site counts clicks on links to other websites. Counts are stored as hourly totals per link. No cookies are set, and no IP address, user agent or visitor identifier is stored with a click.', 'hopcount-click-tracking' ) . '</p>';

	$mode = octk_sources_mode();
	if ( 'off' !== $mode ) {
		$text .= '<p>' . esc_html__( 'To show which kind of visit a click came from (for example an advertisement, a search engine or a newsletter), a script on the page reads the page address and the address of the referring page in your browser. Only a general category, a campaign code from a short list set by the site owner, and the page you arrived on are added to the hourly totals.', 'hopcount-click-tracking' ) . '</p>';
	}
	if ( 'visit' === $mode ) {
		$text .= '<p>' . esc_html__( 'For visits from advertisements, newsletters and listed campaigns, that category is kept in your browser tab (session storage) for up to 30 minutes of inactivity so that clicks on later pages of the same visit are counted with it. It is removed when the tab is closed. It is not a cookie and is never sent to other sites.', 'hopcount-click-tracking' ) . '</p>';
	}
	wp_add_privacy_policy_content( __( 'Hopcount Click Tracking', 'hopcount-click-tracking' ), wp_kses_post( $text ) );
}

/* ---------------------------------------------------------------------- */
/* Failure counters (Status screen)                                        */
/* ---------------------------------------------------------------------- */

const OCTK_COUNTERS = array( 'registration', 'source_write' );

/**
 * Count one failure. Must stay cheap during the bursts it measures: one
 * non-autoloaded option per counter holding "count:first:last", bumped by a
 * single atomic UPDATE. No read-modify-write through update_option(), which
 * loses counts under concurrency.
 */
function octk_counter_bump( string $name ): void {
	global $wpdb;
	if ( ! in_array( $name, OCTK_COUNTERS, true ) ) {
		return;
	}
	$option = 'octk_fail_' . $name;
	$now    = time();
	$sql    = $wpdb->prepare(
		"UPDATE %i SET option_value = CONCAT(
			CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) + 1, ':',
			SUBSTRING_INDEX(SUBSTRING_INDEX(option_value, ':', 2), ':', -1), ':',
			%d
		) WHERE option_name = %s",
		$wpdb->options,
		$now,
		$option
	);

	$suppress = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	$updated = $wpdb->query( $sql );
	if ( 0 === $updated ) {
		// First failure: create the row. INSERT IGNORE, not add_option(): core's
		// insert overwrites on a duplicate key, which would drop a count when
		// two requests fail at once. The loser of that race counts itself with
		// the UPDATE instead.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$wpdb->options,
				$option,
				"1:{$now}:{$now}"
			)
		);
		if ( 0 === $inserted ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
			$wpdb->query( $sql );
		}
	}
	$wpdb->suppress_errors( $suppress );
}

/**
 * @return array{count: int, first: int, last: int}
 */
function octk_counter_get( string $name ): array {
	global $wpdb;
	// Straight from the database, never through get_option(): the bump
	// writes with plain SQL, and a cached copy (or a cached "no such
	// option") from another request could otherwise hide failures until the
	// next cache flush. Only the Status screen reads this.
	$raw   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'octk_fail_' . $name ) );
	$parts = array_map( 'intval', array_pad( explode( ':', $raw ), 3, 0 ) );
	return array(
		'count' => max( 0, $parts[0] ),
		'first' => max( 0, $parts[1] ),
		'last'  => max( 0, $parts[2] ),
	);
}

function octk_counters_reset(): void {
	foreach ( OCTK_COUNTERS as $name ) {
		delete_option( 'octk_fail_' . $name );
	}
}
