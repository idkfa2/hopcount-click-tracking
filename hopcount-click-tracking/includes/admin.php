<?php
/**
 * Admin UI (scope §8): Click Tracking menu with Report / Settings / Status.
 * Server-rendered, filter state in the URL, single shared capability filter,
 * assets none (no JS/CSS needed for v1 screens).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function octk_report_capability(): string {
	return (string) apply_filters( 'octk_report_capability', 'manage_options' );
}

/**
 * Small shared styles and the report-page range toggle, registered as
 * empty-src handles with inline content and enqueued on plugin screens only
 * (no assets load outside them - scope §8).
 */
add_action( 'admin_enqueue_scripts', 'octk_admin_enqueue_assets' );
function octk_admin_enqueue_assets( string $hook_suffix ): void {
	$screens = array( 'octk-report', 'octk-labels', 'octk-settings', 'octk-status' );
	$page    = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection only.
	if ( ! in_array( $page, $screens, true ) ) {
		return;
	}

	wp_register_style( 'octk-admin', false, array(), OCTK_VERSION );
	wp_add_inline_style( 'octk-admin', octk_admin_inline_css() );
	wp_enqueue_style( 'octk-admin' );

	if ( 'octk-report' === $page ) {
		wp_register_script( 'octk-admin', false, array(), OCTK_VERSION, true );
		wp_add_inline_script( 'octk-admin', '(function(){var r=document.getElementById("octk-range"),s=document.getElementById("octk-custom-dates");if(!r||!s){return;}function t(){s.style.display="custom"===r.value?"":"none";}r.addEventListener("change",t);t();})();' );
		wp_enqueue_script( 'octk-admin' );
	}
}

function octk_admin_inline_css(): string {
	return '.octk-cards{display:flex;gap:12px;flex-wrap:wrap;margin:16px 0}
	.octk-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 20px;min-width:150px;box-shadow:0 1px 1px rgba(0,0,0,.04)}
	.octk-card-value{font-size:20px;font-weight:600;line-height:1.4}
	.octk-card-label{color:#646970;margin-top:2px}
	.octk-filters{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0}
	.octk-url{color:#787c82;font-size:12px;overflow-wrap:anywhere}
	.octk-nowrap{white-space:nowrap}
	.octk-filters #octk-host{max-width:220px}
	.octk-table td{vertical-align:top}
	.octk-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:8px;vertical-align:baseline}
	.octk-dot-ok{background:#00a32a}
	.octk-dot-warn{background:#dba617}
	.octk-dot-info{background:#c3c4c7}';
}

/**
 * Kept as a no-op hook point for callers that printed styles inline before
 * 1.0.0; styles now enqueue via octk_admin_enqueue_assets().
 */
function octk_admin_styles(): void {}

add_action( 'admin_menu', 'octk_register_admin_menu' );
function octk_register_admin_menu(): void {
	$cap = octk_report_capability();
	add_menu_page( __( 'Hopcount Click Tracking', 'hopcount-click-tracking' ), __( 'Click Tracking', 'hopcount-click-tracking' ), $cap, 'octk-report', 'octk_render_report_page', 'dashicons-chart-bar', 58 );
	add_submenu_page( 'octk-report', __( 'Hopcount Click Tracking', 'hopcount-click-tracking' ), __( 'Report', 'hopcount-click-tracking' ), $cap, 'octk-report', 'octk_render_report_page' );
	add_submenu_page( 'octk-report', __( 'Link Labels', 'hopcount-click-tracking' ), __( 'Labels', 'hopcount-click-tracking' ), octk_label_capability(), 'octk-labels', 'octk_render_labels_page' );
	add_submenu_page( 'octk-report', __( 'Click Tracking Settings', 'hopcount-click-tracking' ), __( 'Settings', 'hopcount-click-tracking' ), 'manage_options', 'octk-settings', 'octk_render_settings_page' );
	// Status stays admin-only regardless of the report-cap filter: it prints
	// WP/PHP/DB versions, which non-admin roles have no need to see.
	add_submenu_page( 'octk-report', __( 'Click Tracking Status', 'hopcount-click-tracking' ), __( 'Status', 'hopcount-click-tracking' ), 'manage_options', 'octk-status', 'octk_render_status_page' );
}

add_filter( 'plugin_action_links_' . plugin_basename( OCTK_PLUGIN_FILE ), static function ( array $links ): array {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=octk-report' ) ) . '">' . esc_html__( 'View report', 'hopcount-click-tracking' ) . '</a>' );
	return $links;
} );

/* ---------------------------------------------------------------------- */
/* Report                                                                  */
/* ---------------------------------------------------------------------- */

/**
 * Post IDs whose TITLE contains the needle. Deliberately not WP_Query 's':
 * content search matches nearly every post for topical terms, which made
 * the old Source filter appear to do nothing. Published only: the report cap
 * can be remapped below manage_options via the octk_report_capability
 * filter, so draft/private titles must not be discoverable. Every search word must appear in the title, in any order
 * (OCTK_Reporting::search_tokens), with typographic dashes and quotes
 * folded to keyboard forms on both sides so a pasted texturized title
 * still matches.
 *
 * @return int[] Up to MAX_SOURCE_IDS + 1 ids, newest first (the extra row
 *               signals capping to the caller).
 */
function octk_search_source_titles( string $needle ): array {
	global $wpdb;

	$types  = OCTK_Reporting::title_post_types();
	$tokens = OCTK_Reporting::search_tokens( $needle );
	if ( empty( $types ) || empty( $tokens ) ) {
		return array();
	}
	// Placeholder lists only: one %s per post type, one "<constant REPLACE()
	// expression> LIKE %s" per search token. Every value is passed to prepare().
	$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
	$title_expr   = OCTK_Reporting::fold_sql( 'post_title' );
	$token_where  = implode( ' AND ', array_fill( 0, count( $tokens ), "{$title_expr} LIKE %s" ) );
	$likes        = array_map( static fn( $t ) => '%' . $wpdb->esc_like( $t ) . '%', $tokens );

	$ids = $wpdb->get_col(
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders / $token_where are placeholder lists built above; all values are prepared.
		$wpdb->prepare(
			"SELECT ID FROM %i
			WHERE post_status = 'publish' AND post_type IN ({$placeholders})
			AND {$token_where}
			ORDER BY post_date DESC LIMIT %d",
			array_merge( array( $wpdb->posts ), $types, $likes, array( OCTK_Reporting::MAX_SOURCE_IDS + 1 ) )
		)
	);
	return array_map( 'intval', is_array( $ids ) ? $ids : array() );
}

/**
 * Validate GET params into a report request. Invalid values fall back safely.
 *
 * search_in defaults to 'all' (title, URL or label, per word). source_id
 * is the exact-post pin set by the "See all links" row action; it wins over
 * a source-mode text search (the pin is more specific), while an all- or
 * destination-mode search still combines with it. An overlong search is
 * reported in search_error ('too_long') and must not be treated as "no
 * search" by callers.
 *
 * @return array{args: array, preset: string, from: string, to: string, search: string, search_in: string, search_error: string, group: string, source_id: int, capped: bool}
 */
function octk_report_request(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters in GET.
	$preset  = in_array( $_GET['range'] ?? '', array( '7', '30', '90', 'custom' ), true ) ? $_GET['range'] : '30';
	$tz      = wp_timezone();
	$today   = new DateTimeImmutable( 'today', $tz );

	if ( 'custom' === $preset ) {
		$from_raw = sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) );
		$to_raw   = sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) );
		$from     = DateTimeImmutable::createFromFormat( 'Y-m-d', $from_raw, $tz ) ?: $today->modify( '-29 days' );
		$to       = DateTimeImmutable::createFromFormat( 'Y-m-d', $to_raw, $tz ) ?: $today;
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		// Bound the custom range to retained data.
		$min = octk_retention_first_day( $today );
		if ( $from < $min ) {
			$from = $min;
		}
	} else {
		$from = $today->modify( '-' . ( (int) $preset - 1 ) . ' days' );
		$to   = $today;
	}

	$start_utc = $from->setTime( 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	$end_utc   = $to->setTime( 0, 0 )->modify( '+1 day' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

	$host = octk_sanitize_report_host( sanitize_text_field( wp_unslash( $_GET['host'] ?? '' ) ) );

	$search       = octk_sanitize_search( wp_unslash( $_GET['search'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- octk_sanitize_search() sanitizes.
	$search_error = '';
	if ( mb_strlen( $search ) > OCTK_Reporting::SEARCH_MAX ) {
		// Rejected, never shortened: callers must show an error (Report) or
		// refuse (CSV), not fall back to unfiltered results.
		$search       = '';
		$search_error = 'too_long';
	}
	$search_in = sanitize_key( wp_unslash( $_GET['search_in'] ?? '' ) );
	$search_in = in_array( $search_in, array( 'source', 'destination' ), true ) ? $search_in : 'all';
	$group     = sanitize_key( wp_unslash( $_GET['group'] ?? '' ) );
	$group     = in_array( $group, array( 'page', 'source' ), true ) ? $group : 'link';
	// Traffic-source view filters (1.4.0); ignored by the other groupings.
	$channel  = '';
	$campaign = '';
	if ( 'source' === $group ) {
		$channel  = sanitize_key( wp_unslash( $_GET['channel'] ?? '' ) );
		$channel  = ( isset( OCTK_CHANNELS[ $channel ] ) || 'unattributed' === $channel ) ? $channel : '';
		$campaign = strtolower( sanitize_text_field( wp_unslash( $_GET['campaign'] ?? '' ) ) );
		$campaign = ( 1 === preg_match( OCTK_CAMPAIGN_RE, $campaign ) ) ? $campaign : '';
	}
	$source_id = max( 0, (int) ( $_GET['source_id'] ?? 0 ) );

	$source_ids         = ( $source_id > 0 ) ? array( $source_id ) : null;
	$destination_search = '';
	$all_search         = '';
	$capped             = false;
	if ( '' !== $search ) {
		if ( 'all' === $search_in ) {
			// Reporting joins published titles itself; no ID list, no cap.
			$all_search = $search;
		} elseif ( 'destination' === $search_in ) {
			// Reporting matches this against destination URL and label,
			// folding typographic characters on both sides itself.
			$destination_search = $search;
		} elseif ( null === $source_ids ) {
			$source_ids = octk_search_source_titles( $search );
			$capped     = count( $source_ids ) > OCTK_Reporting::MAX_SOURCE_IDS;
			if ( $capped ) {
				$source_ids = array_slice( $source_ids, 0, OCTK_Reporting::MAX_SOURCE_IDS );
			}
			if ( empty( $source_ids ) ) {
				$source_ids = array( 0 ); // No match: force an empty result, not an unfiltered one.
			}
		}
	}

	if ( '' !== $search_error ) {
		// Belt and braces: even a caller that ignores search_error gets an
		// empty result, never an unfiltered one.
		$source_ids = array( 0 );
	}

	$per_page = (int) ( $_GET['per_page'] ?? 25 );
	if ( ! in_array( $per_page, OCTK_Reporting::PER_PAGE_CHOICES, true ) ) {
		$per_page = 25;
	}

	$args = array(
		'start_utc'          => $start_utc,
		'end_utc'            => $end_utc,
		'host'               => $host,
		'source_ids'         => $source_ids,
		'destination_search' => $destination_search,
		'all_search'         => $all_search,
		'group'              => $group,
		'channel'            => $channel,
		'campaign'           => $campaign,
		'orderby'            => sanitize_key( $_GET['orderby'] ?? 'clicks' ),
		'order'              => sanitize_key( $_GET['order'] ?? 'desc' ),
		'page'               => max( 1, (int) ( $_GET['paged'] ?? 1 ) ),
		'per_page'           => $per_page,
	);
	// phpcs:enable

	return array(
		'args'      => $args,
		'preset'    => $preset,
		'from'      => $from->format( 'Y-m-d' ),
		'to'        => $to->format( 'Y-m-d' ),
		'search'       => $search,
		'search_in'    => $search_in,
		'search_error' => $search_error,
		'group'        => $group,
		'source_id'    => $source_id,
		'capped'       => $capped,
		'channel'      => $channel,
		'campaign'     => $campaign,
	);
}

/**
 * A Report URL carrying the current filters with some changed (1.4.0).
 * Every value is percent-encoded here because add_query_arg() does not
 * encode: without this a search containing "&", "#", "+" or "%XX" (any
 * pasted affiliate URL) arrived altered at the next screen or in the CSV.
 * $_GET is slashed by WordPress, so it is unslashed first.
 *
 * @param array<string, string|int|false> $changes Keys to set; false removes a key.
 * @param string                          $base    Target URL; the Report screen by default.
 * @return string Unescaped URL; callers esc_url() it.
 */
function octk_report_link( array $changes = array(), string $base = '' ): string {
	$params = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only report filters, re-encoded for a URL and re-validated by octk_report_request() when followed.
	foreach ( wp_unslash( $_GET ) as $key => $value ) {
		if ( is_string( $key ) && is_scalar( $value ) && 1 === preg_match( '/^[a-z_]{1,20}$/', $key ) ) {
			$params[ $key ] = (string) $value;
		}
	}
	// A rejected (overlong) search is never echoed back, in links either.
	if ( isset( $params['search'] ) && mb_strlen( $params['search'] ) > OCTK_Reporting::SEARCH_MAX ) {
		unset( $params['search'] );
	}
	foreach ( $changes as $key => $value ) {
		if ( false === $value ) {
			unset( $params[ $key ] );
		} else {
			$params[ $key ] = (string) $value;
		}
	}
	if ( '' === $base ) {
		$params = array_merge( array( 'page' => 'octk-report' ), $params );
		$base   = admin_url( 'admin.php' );
	}
	return add_query_arg( array_map( 'rawurlencode', $params ), $base );
}

/**
 * Clean the raw search box value without destroying pasted URLs:
 * sanitize_text_field() strips %XX octets, which made an encoded affiliate
 * URL unmatchable. No entity decoding here either; the one fold
 * (OCTK_Reporting::fold_needle(), applied in search_tokens()) handles
 * entities identically on both sides. The result only ever reaches
 * prepared LIKE values (via esc_like) and escaped output.
 *
 * @param mixed $raw Raw, unslashed GET value.
 */
function octk_sanitize_search( $raw ): string {
	if ( ! is_string( $raw ) ) {
		return '';
	}
	// Invalid UTF-8 empties the search (iconv //IGNORE is not portable).
	$value = wp_check_invalid_utf8( $raw );
	$value = wp_strip_all_tags( $value );
	$value = preg_replace( '/\s+/u', ' ', $value );
	return trim( is_string( $value ) ? $value : '' );
}

/**
 * Args for the empty-result hint: the same range, host and explicit pin,
 * with the search re-run in all mode. The reporting layer never reads
 * search_in, so the args are rebuilt: destination_search cleared and
 * title-derived source_ids (including the array( 0 ) no-match sentinel)
 * dropped, keeping only the "See all links" pin.
 */
function octk_report_all_args( array $request ): array {
	$args                       = $request['args'];
	$args['all_search']         = $request['search'];
	$args['destination_search'] = '';
	$args['source_ids']         = ( $request['source_id'] > 0 ) ? array( (int) $request['source_id'] ) : null;
	return $args;
}

/**
 * Destination URL for display: percent-decoded so the part that tells
 * links apart is readable (affiliate URLs carry the target encoded), then
 * shortened in the middle so the distinguishing tail stays visible. Falls
 * back to the raw URL when decoding yields invalid UTF-8. Display only:
 * links, tooltips and CSV keep the stored URL. Callers escape.
 */
function octk_display_url( string $url ): string {
	return implode( '…', octk_display_url_parts( $url ) );
}

/**
 * octk_display_url() as parts: array( $url ) when short enough, else
 * array( $head, $tail ) around the omitted middle.
 *
 * @return string[]
 */
function octk_display_url_parts( string $url ): array {
	$decoded = rawurldecode( $url );
	if ( '' === wp_check_invalid_utf8( $decoded ) ) {
		$decoded = $url;
	}
	if ( mb_strlen( $decoded ) <= 90 ) {
		return array( $decoded );
	}
	return array( mb_substr( $decoded, 0, 52 ), mb_substr( $decoded, -35 ) );
}

function octk_render_report_page(): void {
	if ( ! current_user_can( octk_report_capability() ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hopcount-click-tracking' ) );
	}

	octk_admin_styles();
	echo '<div class="wrap"><h1>' . esc_html__( 'Hopcount Click Tracking', 'hopcount-click-tracking' ) . '</h1>';
	echo '<p>' . esc_html__( 'Clicks on outbound HTTP(S) links rendered inside post and page content. Menus, widgets, headers, and footers are not covered.', 'hopcount-click-tracking' ) . '</p>';

	if ( ! OCTK_Reporting::schema_ready() ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The tracking tables are unavailable.', 'hopcount-click-tracking' ) . ' ' . sprintf(
			/* translators: %s: link to the Status page (anchor text "Status page"). */
			esc_html__( 'Visit the %s.', 'hopcount-click-tracking' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=octk-status' ) ) . '">' . esc_html__( 'Status page', 'hopcount-click-tracking' ) . '</a>'
		) . '</p></div></div>';
		return;
	}
	if ( ! octk_enabled() ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Tracking is currently disabled. Existing data is shown below; no new clicks are being recorded.', 'hopcount-click-tracking' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=octk-settings' ) ) . '">' . esc_html__( 'Settings', 'hopcount-click-tracking' ) . '</a></p></div>';
	}

	$request = octk_report_request();
	octk_report_tabs( $request );

	if ( '' !== $request['search_error'] ) {
		// Never fall back to unfiltered results for a rejected search.
		octk_report_filters_form( $request );
		echo '<div class="notice notice-error"><p>' . sprintf(
			/* translators: %d: maximum search length in characters. */
			esc_html__( 'Search is too long (max %d characters).', 'hopcount-click-tracking' ),
			(int) OCTK_Reporting::SEARCH_MAX
		) . '</p></div></div>';
		return;
	}

	if ( 'source' === $request['group'] ) {
		octk_render_source_view( $request );
		echo '</div>';
		return;
	}

	$summary = OCTK_Reporting::summary( $request['args'] );
	$result  = OCTK_Reporting::query_rows( $request['args'] );

	octk_report_filters_form( $request );

	if ( $request['source_id'] > 0 ) {
		// "See all links" pin: not visible in the form controls, so announce
		// it and offer a one-click way out (Reset also clears it).
		$pin_post  = get_post( $request['source_id'] );
		/* translators: %d: post ID. */
		$pin_title = $pin_post ? get_the_title( $pin_post ) : sprintf( __( '(deleted post #%d)', 'hopcount-click-tracking' ), (int) $request['source_id'] );
		$clear_url = octk_report_link( array( 'source_id' => false, 'paged' => false ) );
		echo '<div class="notice notice-info"><p>' . sprintf(
			/* translators: %s: post title. */
			esc_html__( 'Showing all links for: %s', 'hopcount-click-tracking' ),
			'<strong>' . esc_html( $pin_title ) . '</strong>'
		) . ' &nbsp;<a href="' . esc_url( $clear_url ) . '">' . esc_html__( 'Clear filter', 'hopcount-click-tracking' ) . '</a></p></div>';
	}

	if ( $request['capped'] ) {
		echo '<div class="notice notice-info"><p>' . sprintf(
			/* translators: %d: maximum number of source posts included. */
			esc_html__( 'Source search matched too many posts; only the newest %d are included. Narrow your search.', 'hopcount-click-tracking' ),
			(int) OCTK_Reporting::MAX_SOURCE_IDS
		) . '</p></div>';
	}

	if ( null === $result || null === $summary ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The report query failed.', 'hopcount-click-tracking' ) . ' ' . sprintf(
			/* translators: %s: link to the Status page (anchor text "Status page"). */
			esc_html__( 'Check the %s.', 'hopcount-click-tracking' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=octk-status' ) ) . '">' . esc_html__( 'Status page', 'hopcount-click-tracking' ) . '</a>'
		) . '</p></div></div>';
		return;
	}

	octk_report_summary_row( $summary );

	if ( $result->total > 0 ) {
		echo '<p><a class="button" href="' . esc_url( octk_export_url( $request ) ) . '">' . esc_html__( 'Export CSV', 'hopcount-click-tracking' ) . '</a> ';
		echo '<span class="description">' . esc_html__( 'Exports every row matching the current filters and date range (not just this page).', 'hopcount-click-tracking' ) . '</span></p>';
	}

	if ( 0 === $result->total ) {
		$counts = OCTK_Reporting::status_counts();
		if ( 0 === $counts->links ) {
			echo '<p>' . esc_html__( 'No outbound links have been registered yet. Links register the first time a post renders uncached with tracking enabled.', 'hopcount-click-tracking' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No clicks match the selected filters. Try a wider date range or clear the filters.', 'hopcount-click-tracking' ) . '</p>';
			octk_report_all_hint( $request );
		}
		echo '</div>';
		return;
	}

	octk_report_table( $result, $request );
	echo '</div>';
}

/**
 * Report tabs (1.4.0): the click report, and the traffic-source view.
 */
function octk_report_tabs( array $request ): void {
	$on_sources = 'source' === $request['group'];
	// From the sources tab, back to the click report; on the click report
	// the tab keeps the current grouping (link or page).
	$clicks_url = $on_sources
		? octk_report_link( array( 'group' => false, 'channel' => false, 'campaign' => false, 'paged' => false, 'orderby' => false, 'order' => false ) )
		: octk_report_link( array( 'paged' => false ) );
	$source_url = octk_report_link( array( 'group' => 'source', 'paged' => false, 'orderby' => false, 'order' => false ) );
	echo '<h2 class="nav-tab-wrapper">';
	echo '<a class="nav-tab' . ( $on_sources ? '' : ' nav-tab-active' ) . '" href="' . esc_url( $clicks_url ) . '">' . esc_html__( 'Clicks', 'hopcount-click-tracking' ) . '</a>';
	echo '<a class="nav-tab' . ( $on_sources ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $source_url ) . '">' . esc_html__( 'Traffic sources', 'hopcount-click-tracking' ) . '</a>';
	echo '</h2>';
}

/**
 * Link to a post by title, or the stored URL / a placeholder when the post
 * is gone. Returns escaped HTML.
 */
function octk_report_post_cell( int $post_id, string $fallback_url = '' ): string {
	$post = get_post( $post_id );
	if ( $post ) {
		return '<a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
	}
	/* translators: %d: post ID. */
	return esc_html( $fallback_url ?: sprintf( __( '(deleted post #%d)', 'hopcount-click-tracking' ), $post_id ) ) . ' <em>' . esc_html__( '(deleted)', 'hopcount-click-tracking' ) . '</em>';
}

/**
 * Traffic-source view (1.4.0): one row per clicked link, channel, campaign
 * and entry page, plus an "Unattributed" row per link for the clicks no
 * source accounts for. The caller has printed the page header and tabs.
 */
function octk_render_source_view( array $request ): void {
	$status_link = '<a href="' . esc_url( admin_url( 'admin.php?page=octk-status' ) ) . '">' . esc_html__( 'Status page', 'hopcount-click-tracking' ) . '</a>';

	if ( ! OCTK_Reporting::sources_ready() ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The traffic-source table is unavailable.', 'hopcount-click-tracking' ) . ' ' . sprintf(
			/* translators: %s: link to the Status page (anchor text "Status page"). */
			esc_html__( 'Visit the %s.', 'hopcount-click-tracking' ),
			$status_link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		) . '</p></div>';
		return;
	}

	echo '<p>' . esc_html__( 'Which kind of visit each click came from. "Clicked-on page" is the page the link is on; "Entry page" is the page the visitor arrived on. Clicks with no known source are shown as Unattributed.', 'hopcount-click-tracking' ) . '</p>';

	if ( 'off' === octk_sources_mode() ) {
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Traffic sources are switched off, so new clicks are all unattributed.', 'hopcount-click-tracking' );
		if ( current_user_can( 'manage_options' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=octk-settings' ) ) . '">' . esc_html__( 'Settings', 'hopcount-click-tracking' ) . '</a>';
		}
		echo '</p></div>';
	}

	$args   = $request['args'];
	$result = OCTK_Reporting::query_source_rows( $args );
	$totals = OCTK_Reporting::source_totals( $args );

	octk_report_filters_form( $request );

	if ( null === $result || null === $totals ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The report query failed.', 'hopcount-click-tracking' ) . ' ' . sprintf(
			/* translators: %s: link to the Status page (anchor text "Status page"). */
			esc_html__( 'Check the %s.', 'hopcount-click-tracking' ),
			$status_link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		) . '</p></div>';
		return;
	}

	if ( 0 === $result->total ) {
		echo '<p>' . esc_html__( 'No clicks match the selected filters. Try a wider date range or clear the filters.', 'hopcount-click-tracking' ) . '</p>';
		return;
	}

	echo '<p class="octk-source-totals">' . esc_html( sprintf(
		/* translators: 1: attributed clicks, 2: unattributed clicks (both formatted numbers). */
		__( 'Clicks in this view: %1$s attributed, %2$s unattributed.', 'hopcount-click-tracking' ),
		number_format_i18n( $totals->attributed ),
		number_format_i18n( $totals->unattributed )
	) ) . '</p>';

	echo '<p><a class="button" href="' . esc_url( octk_export_url( $request ) ) . '">' . esc_html__( 'Export CSV', 'hopcount-click-tracking' ) . '</a> ';
	echo '<span class="description">' . esc_html__( 'Exports every row matching the current filters and date range (not just this page).', 'hopcount-click-tracking' ) . '</span></p>';

	// Batch post lookup for both post columns: no per-row get_post() N+1.
	$ids = array();
	foreach ( $result->rows as $row ) {
		$ids[] = (int) $row->source_id;
		$ids[] = (int) $row->entry_id;
	}
	$ids = array_values( array_filter( array_unique( $ids ) ) );
	if ( function_exists( '_prime_post_caches' ) && ! empty( $ids ) ) {
		_prime_post_caches( $ids, false, false );
	}

	$sort_link = static function ( string $key, string $label ) use ( $args ): string {
		$order = ( $args['orderby'] === $key && 'desc' === $args['order'] ) ? 'asc' : 'desc';
		$url   = octk_report_link( array( 'orderby' => $key, 'order' => $order, 'paged' => 1 ) );
		$mark  = $args['orderby'] === $key ? ( 'desc' === $args['order'] ? ' &#9660;' : ' &#9650;' ) : '';
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . $mark . '</a>';
	};

	echo '<table class="widefat striped octk-table octk-source-table">';
	echo '<thead><tr>';
	echo '<th scope="col">' . esc_html__( 'Clicked-on page', 'hopcount-click-tracking' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Destination', 'hopcount-click-tracking' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Channel', 'hopcount-click-tracking' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Campaign', 'hopcount-click-tracking' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Entry page', 'hopcount-click-tracking' ) . '</th>';
	echo '<th scope="col" style="text-align:right;">' . $sort_link( 'clicks', __( 'Clicks', 'hopcount-click-tracking' ) ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '<th scope="col">' . $sort_link( 'last_activity', __( 'Last activity', 'hopcount-click-tracking' ) ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '</tr></thead><tbody>';

	foreach ( $result->rows as $row ) {
		$channel      = octk_channel_slug( (int) $row->channel );
		$unattributed = 'unattributed' === $channel;

		$label = isset( $row->label ) && is_string( $row->label ) && '' !== $row->label ? $row->label : (string) $row->destination_host;
		$parts = octk_display_url_parts( (string) $row->destination_url );
		$url   = esc_html( $parts[0] );
		if ( isset( $parts[1] ) ) {
			$url .= '…<wbr><span class="octk-nowrap">' . esc_html( $parts[1] ) . '</span>';
		}
		$destination = '<a href="' . esc_url( $row->destination_url ) . '" rel="noopener noreferrer nofollow" target="_blank" title="' . esc_attr( $row->destination_url ) . '"><strong>' . esc_html( $label ) . '</strong></a>'
			. '<br /><span class="octk-url">' . $url . '</span>';

		if ( $unattributed ) {
			$entry = '';
		} elseif ( (int) $row->entry_id > 0 ) {
			$entry = octk_report_post_cell( (int) $row->entry_id );
		} else {
			$entry = '<em>' . esc_html__( 'Unknown', 'hopcount-click-tracking' ) . '</em>';
		}

		printf(
			'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td style="text-align:right;">%s</td><td>%s</td></tr>',
			octk_report_post_cell( (int) $row->source_id, (string) $row->source_url ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
			$destination, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			$unattributed ? '<em>' . esc_html( octk_channel_label( $channel ) ) . '</em>' : esc_html( octk_channel_label( $channel ) ),
			esc_html( (string) $row->campaign ),
			$entry, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_html( number_format_i18n( (int) $row->clicks ) ),
			esc_html( octk_format_bucket( (string) $row->last_bucket ) )
		);
	}
	echo '</tbody></table>';

	$total_pages = (int) ceil( $result->total / max( 1, (int) $args['per_page'] ) );
	if ( $total_pages > 1 ) {
		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo paginate_links( array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'base'    => add_query_arg( 'paged', '%#%' ),
			'format'  => '',
			'current' => $args['page'],
			'total'   => $total_pages,
		) );
		echo '</div></div>';
	}
}

/**
 * Empty result in source or destination mode: if the same search in All
 * mode (same range, host and pin) finds clicks, say how many and link there.
 * Silent otherwise, since the range, host or pin is then the cause.
 */
function octk_report_all_hint( array $request ): void {
	if ( '' === $request['search'] || 'all' === $request['search_in'] ) {
		return;
	}
	$all = OCTK_Reporting::summary( octk_report_all_args( $request ) );
	if ( null === $all || $all->clicks <= 0 ) {
		return;
	}
	$url = octk_report_link( array( 'search_in' => 'all', 'paged' => false ) );
	if ( 'destination' === $request['search_in'] ) {
		/* translators: %s: number of clicks, formatted. */
		$text = _n( 'No matches in destinations. %s click matches in All.', 'No matches in destinations. %s clicks match in All.', $all->clicks, 'hopcount-click-tracking' );
	} else {
		/* translators: %s: number of clicks, formatted. */
		$text = _n( 'No matches in source content. %s click matches in All.', 'No matches in source content. %s clicks match in All.', $all->clicks, 'hopcount-click-tracking' );
	}
	echo '<div class="notice notice-info octk-all-hint"><p>' . esc_html( sprintf( $text, number_format_i18n( $all->clicks ) ) )
		. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Search All', 'hopcount-click-tracking' ) . '</a></p></div>';
}

/**
 * admin-post.php URL carrying the current report filters, nonce-signed.
 * per_page/paged are omitted deliberately - the export is unpaginated.
 */
function octk_export_url( array $request ): string {
	$params = array(
		'action' => 'octk_export_csv',
		'range'  => $request['preset'],
	);
	if ( 'custom' === $request['preset'] ) {
		$params['from'] = $request['from'];
		$params['to']   = $request['to'];
	}
	if ( '' !== $request['args']['host'] ) {
		$params['host'] = $request['args']['host'];
	}
	if ( '' !== $request['search'] ) {
		$params['search']    = $request['search'];
		$params['search_in'] = $request['search_in'];
	}
	if ( ! empty( $request['source_id'] ) ) {
		$params['source_id'] = (int) $request['source_id'];
	}
	$group = $request['group'] ?? 'link';
	if ( 'page' === $group || 'source' === $group ) {
		$params['group'] = $group;
	}
	if ( 'source' === $group ) {
		if ( '' !== ( $request['channel'] ?? '' ) ) {
			$params['channel'] = $request['channel'];
		}
		if ( '' !== ( $request['campaign'] ?? '' ) ) {
			$params['campaign'] = $request['campaign'];
		}
	}
	$params['orderby'] = $request['args']['orderby'];
	$params['order']   = $request['args']['order'];

	// Encoded here: add_query_arg() does not encode values (see octk_report_link()).
	$params = array_map( 'rawurlencode', array_map( 'strval', $params ) );

	return wp_nonce_url( add_query_arg( $params, admin_url( 'admin-post.php' ) ), 'octk_export_csv' );
}

/**
 * Host filter value from free text: lowercase hostname, or '' (all hosts).
 * A pasted URL is reduced to its host; anything else that is not a
 * hostname is dropped.
 */
function octk_sanitize_report_host( string $raw ): string {
	$host = strtolower( trim( $raw ) );
	if ( false !== strpos( $host, '/' ) ) {
		$url  = 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#', $host ) ? $host : 'http://' . ltrim( $host, '/' );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	}
	return 1 === preg_match( '/^[a-z0-9.-]+$/', $host ) ? $host : '';
}

function octk_report_filters_form( array $request ): void {
	$hosts = OCTK_Reporting::hosts( $request['args']['start_utc'], $request['args']['end_utc'] );
	echo '<form method="get" class="octk-filters">';
	echo '<input type="hidden" name="page" value="octk-report" />';
	if ( $request['source_id'] > 0 ) {
		// Keep the "See all links" pin across range/host/per-page changes.
		printf( '<input type="hidden" name="source_id" value="%d" />', (int) $request['source_id'] );
	}

	echo '<label for="octk-range">' . esc_html__( 'Range', 'hopcount-click-tracking' ) . '</label> <select name="range" id="octk-range">';
	$ranges = array(
		'7'      => __( 'Last 7 days', 'hopcount-click-tracking' ),
		'30'     => __( 'Last 30 days', 'hopcount-click-tracking' ),
		'90'     => __( 'Last 90 days', 'hopcount-click-tracking' ),
		'custom' => __( 'Custom', 'hopcount-click-tracking' ),
	);
	foreach ( $ranges as $value => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $request['preset'], $value, false ), esc_html( $label ) );
	}
	echo '</select>';

	echo '<span id="octk-custom-dates">';
	printf( '<input type="date" name="from" value="%s" aria-label="%s" /> &ndash; ', esc_attr( 'custom' === $request['preset'] ? $request['from'] : '' ), esc_attr__( 'From date', 'hopcount-click-tracking' ) );
	printf( '<input type="date" name="to" value="%s" aria-label="%s" />', esc_attr( 'custom' === $request['preset'] ? $request['to'] : '' ), esc_attr__( 'To date', 'hopcount-click-tracking' ) );
	echo '</span>';
	// The range toggle script is enqueued via octk_admin_enqueue_assets().

	// Free text with suggestions: any host can be typed, and the chosen one
	// stays in the input whatever the suggestions for this range are.
	printf(
		'<label for="octk-host">%s</label> <input type="search" name="host" id="octk-host" list="octk-host-list" value="%s" placeholder="%s" autocomplete="off" spellcheck="false" /><datalist id="octk-host-list">',
		esc_html__( 'Host', 'hopcount-click-tracking' ),
		esc_attr( $request['args']['host'] ),
		esc_attr__( 'All hosts', 'hopcount-click-tracking' )
	);
	foreach ( $hosts as $host ) {
		printf( '<option value="%s"></option>', esc_attr( $host ) );
	}
	echo '</datalist> ';

	echo '<label for="octk-search-in">' . esc_html__( 'Search', 'hopcount-click-tracking' ) . '</label> <select name="search_in" id="octk-search-in" aria-label="' . esc_attr__( 'Search in', 'hopcount-click-tracking' ) . '">';
	$search_ins = array(
		'all'         => __( 'All', 'hopcount-click-tracking' ),
		'source'      => __( 'Source content', 'hopcount-click-tracking' ),
		'destination' => __( 'Destination', 'hopcount-click-tracking' ),
	);
	foreach ( $search_ins as $value => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $request['search_in'], $value, false ), esc_html( $label ) );
	}
	echo '</select> ';
	printf(
		'<input type="search" name="search" id="octk-search" value="%s" placeholder="%s" aria-label="%s" /> ',
		esc_attr( $request['search'] ),
		esc_attr__( 'Contains&hellip;', 'hopcount-click-tracking' ),
		esc_attr__( 'Search text', 'hopcount-click-tracking' )
	);

	if ( 'source' === $request['group'] ) {
		// Traffic-source tab: fixed grouping, plus its own two filters.
		echo '<input type="hidden" name="group" value="source" />';

		echo '<label for="octk-channel">' . esc_html__( 'Channel', 'hopcount-click-tracking' ) . '</label> <select name="channel" id="octk-channel">';
		printf( '<option value="">%s</option>', esc_html__( 'All', 'hopcount-click-tracking' ) );
		foreach ( array_merge( array_keys( OCTK_CHANNELS ), array( 'unattributed' ) ) as $slug ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $slug ), selected( $request['channel'], $slug, false ), esc_html( octk_channel_label( $slug ) ) );
		}
		echo '</select> ';

		// Codes present in the data for this range, so a code since removed
		// from Settings can still be picked. The chosen one is always listed.
		$campaigns = OCTK_Reporting::sources_ready() ? OCTK_Reporting::source_campaigns( $request['args']['start_utc'], $request['args']['end_utc'] ) : array();
		if ( '' !== $request['campaign'] && ! in_array( $request['campaign'], $campaigns, true ) ) {
			$campaigns[] = $request['campaign'];
		}
		echo '<label for="octk-campaign">' . esc_html__( 'Campaign', 'hopcount-click-tracking' ) . '</label> <select name="campaign" id="octk-campaign">';
		printf( '<option value="">%s</option>', esc_html__( 'All', 'hopcount-click-tracking' ) );
		foreach ( $campaigns as $code ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $request['campaign'], $code, false ), esc_html( $code ) );
		}
		echo '</select> ';
	} else {
		echo '<label for="octk-group">' . esc_html__( 'Group by', 'hopcount-click-tracking' ) . '</label> <select name="group" id="octk-group">';
		$groups = array(
			'link' => __( 'Link', 'hopcount-click-tracking' ),
			'page' => __( 'Page', 'hopcount-click-tracking' ),
		);
		foreach ( $groups as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $request['group'], $value, false ), esc_html( $label ) );
		}
		echo '</select> ';
	}

	echo '<label for="octk-per-page">' . esc_html__( 'Show', 'hopcount-click-tracking' ) . '</label> <select name="per_page" id="octk-per-page">';
	foreach ( OCTK_Reporting::PER_PAGE_CHOICES as $choice ) {
		printf( '<option value="%d"%s>%d</option>', (int) $choice, selected( (int) $request['args']['per_page'], $choice, false ), (int) $choice ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- integer constants.
	}
	echo '</select>';

	submit_button( __( 'Filter', 'hopcount-click-tracking' ), 'secondary', '', false );
	$reset_url = admin_url( 'source' === $request['group'] ? 'admin.php?page=octk-report&group=source' : 'admin.php?page=octk-report' );
	echo ' <a class="button" href="' . esc_url( $reset_url ) . '">' . esc_html__( 'Reset', 'hopcount-click-tracking' ) . '</a>';
	echo '</form>';
}

function octk_report_summary_row( $summary ): void {
	// No "last activity" card: the site gets clicks around the clock, so it
	// only ever restated the current hour (removed 0.4.0 on user request).
	$cards = array(
		array( number_format_i18n( $summary->clicks ), __( 'Total clicks', 'hopcount-click-tracking' ) ),
		array( number_format_i18n( $summary->identities ), __( 'Clicked links', 'hopcount-click-tracking' ) ),
		array( number_format_i18n( $summary->sources ), __( 'Source posts', 'hopcount-click-tracking' ) ),
	);
	echo '<div class="octk-cards">';
	foreach ( $cards as $card ) {
		printf(
			'<div class="octk-card"><div class="octk-card-value">%s</div><div class="octk-card-label">%s</div></div>',
			esc_html( $card[0] ),
			esc_html( $card[1] )
		);
	}
	echo '</div>';
}

/**
 * Present an hourly UTC bucket in the site timezone, labelled as a bucket.
 */
function octk_format_bucket( string $bucket_start_utc ): string {
	$start = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $bucket_start_utc, new DateTimeZone( 'UTC' ) );
	if ( false === $start ) {
		return $bucket_start_utc;
	}
	$local = $start->setTimezone( wp_timezone() );
	return $local->format( 'j M Y, H:00' ) . '–' . $local->modify( '+1 hour' )->format( 'H:00' );
}

function octk_report_table( $result, array $request ): void {
	$args = $request['args'];

	// Batch post lookup: no per-row get_post() N+1 (scope §8).
	$ids = array_unique( array_map( static fn( $r ) => (int) $r->source_id, $result->rows ) );
	if ( function_exists( '_prime_post_caches' ) && ! empty( $ids ) ) {
		_prime_post_caches( $ids, false, false );
	}

	$sort_link = static function ( string $key, string $label ) use ( $args ): string {
		$order = ( $args['orderby'] === $key && 'desc' === $args['order'] ) ? 'asc' : 'desc';
		$url   = octk_report_link( array( 'orderby' => $key, 'order' => $order, 'paged' => 1 ) );
		$mark  = $args['orderby'] === $key ? ( 'desc' === $args['order'] ? ' &#9660;' : ' &#9650;' ) : '';
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . $mark . '</a>';
	};

	$by_page = 'page' === ( $request['group'] ?? 'link' );

	echo '<table class="widefat striped octk-table">';
	if ( $by_page ) {
		echo '<colgroup><col /><col style="width:80px" /><col style="width:80px" /><col style="width:190px" /></colgroup>';
	} else {
		echo '<colgroup><col style="width:30%" /><col /><col style="width:80px" /><col style="width:190px" /></colgroup>';
	}
	echo '<thead><tr>';
	echo '<th scope="col">' . esc_html__( 'Source content', 'hopcount-click-tracking' ) . '</th>';
	if ( $by_page ) {
		echo '<th scope="col" style="text-align:right;">' . esc_html__( 'Links', 'hopcount-click-tracking' ) . '</th>';
	} else {
		echo '<th scope="col">' . esc_html__( 'Destination', 'hopcount-click-tracking' ) . '</th>';
	}
	echo '<th scope="col" style="text-align:right;">' . $sort_link( 'clicks', __( 'Clicks', 'hopcount-click-tracking' ) ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '<th scope="col">' . $sort_link( 'last_activity', __( 'Last activity', 'hopcount-click-tracking' ) ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '</tr></thead><tbody>';

	foreach ( $result->rows as $row ) {
		$post = get_post( (int) $row->source_id );
		if ( $post ) {
			$source = '<a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
		} else {
			// Deleted source: fall back to stored metadata (scope §8).
			/* translators: %d: post ID. */
			$source = esc_html( $row->source_url ?: sprintf( __( '(deleted post #%d)', 'hopcount-click-tracking' ), (int) $row->source_id ) ) . ' <em>' . esc_html__( '(deleted)', 'hopcount-click-tracking' ) . '</em>';
		}

		if ( $by_page ) {
			// Drill into the links behind this page's total: keep the search
			// (so the same links show) and range/host/sort, back to link rows.
			$pin_url = octk_report_link( array(
				'source_id' => (int) $row->source_id,
				'paged'     => false,
				'group'     => 'link',
			) );
		} else {
			// Pin the report to this exact post; drops any text search (the pin
			// replaces it) but keeps range/host/sort.
			$pin_url = octk_report_link( array(
				'source_id' => (int) $row->source_id,
				'paged'     => false,
				'search'    => false,
				'search_in' => false,
			) );
		}
		$source .= '<div class="row-actions"><a href="' . esc_url( $pin_url ) . '">' . esc_html__( 'See all links', 'hopcount-click-tracking' ) . '</a></div>';

		if ( $by_page ) {
			printf(
				'<tr><td>%s</td><td style="text-align:right;">%s</td><td style="text-align:right;">%s</td><td>%s</td></tr>',
				$source, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( number_format_i18n( (int) $row->links ) ),
				esc_html( number_format_i18n( (int) $row->clicks ) ),
				esc_html( octk_format_bucket( $row->last_bucket ) )
			);
			continue;
		}

		// A shortened URL may only wrap at its middle ellipsis: the tail (the
		// part that tells links apart) is kept on one line, not split at a
		// hyphen or mid-word. Both parts are escaped.
		$parts        = octk_display_url_parts( (string) $row->destination_url );
		$dest_display = esc_html( $parts[0] );
		if ( isset( $parts[1] ) ) {
			$dest_display .= '…<wbr><span class="octk-nowrap">' . esc_html( $parts[1] ) . '</span>';
		}
		$label        = isset( $row->label ) && is_string( $row->label ) && '' !== $row->label ? $row->label : null;

		if ( null !== $label ) {
			// Stacked (link-labels plan): label bold, host + URL always visible beneath.
			$origin_mark = ( 'manual' === ( $row->label_origin ?? '' ) ) ? ' <em class="octk-url">' . esc_html__( '(edited)', 'hopcount-click-tracking' ) . '</em>' : '';
			$destination = '<a href="' . esc_url( $row->destination_url ) . '" rel="noopener noreferrer nofollow" target="_blank" title="' . esc_attr( $row->destination_url ) . '"><strong>' . esc_html( $label ) . '</strong></a>' . $origin_mark
				. '<br /><span class="octk-url">' . esc_html( $row->destination_host ) . ' · ' . $dest_display . '</span>';
		} else {
			$destination = '<a href="' . esc_url( $row->destination_url ) . '" rel="noopener noreferrer nofollow" target="_blank" title="' . esc_attr( $row->destination_url ) . '"><strong>' . esc_html( $row->destination_host ) . '</strong></a>'
				. '<br /><span class="octk-url">' . $dest_display . '</span>';
		}

		if ( current_user_can( octk_label_capability() ) ) {
			$rename_url   = octk_labels_page_url( array( 'dest' => rawurlencode( $row->destination_url ) ) );
			$destination .= '<div class="row-actions"><a href="' . esc_url( $rename_url ) . '">' . esc_html__( 'Rename', 'hopcount-click-tracking' ) . '</a></div>';
		}

		printf(
			'<tr><td>%s</td><td>%s</td><td style="text-align:right;">%s</td><td>%s</td></tr>',
			$source,       // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			$destination,  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_html( number_format_i18n( (int) $row->clicks ) ),
			esc_html( octk_format_bucket( $row->last_bucket ) )
		);
	}
	echo '</tbody></table>';

	$total_pages = (int) ceil( $result->total / max( 1, (int) $args['per_page'] ) );
	if ( $total_pages > 1 ) {
		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo paginate_links( array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'base'    => add_query_arg( 'paged', '%#%' ),
			'format'  => '',
			'current' => $args['page'],
			'total'   => $total_pages,
		) );
		echo '</div></div>';
	}
}

/* ---------------------------------------------------------------------- */
/* Settings                                                                */
/* ---------------------------------------------------------------------- */

add_action( 'admin_init', 'octk_register_settings' );
function octk_register_settings(): void {
	register_setting( 'octk_settings', 'octk_enabled', array( 'sanitize_callback' => static fn( $v ) => '1' === $v ? '1' : '0' ) );
	register_setting( 'octk_settings', 'octk_excluded_roles', array( 'sanitize_callback' => 'octk_sanitize_roles' ) );
	register_setting( 'octk_settings', 'octk_internal_hosts', array( 'sanitize_callback' => 'octk_sanitize_internal_hosts' ) );
	register_setting( 'octk_settings', 'octk_retention_months', array( 'sanitize_callback' => static fn( $v ) => max( 1, min( 120, absint( $v ) ) ) ) );
	register_setting( 'octk_settings', 'octk_rate_limit', array( 'sanitize_callback' => static fn( $v ) => '1' === $v ? '1' : '0' ) );
	register_setting( 'octk_settings', 'octk_rate_limit_per_minute', array( 'sanitize_callback' => static fn( $v ) => max( 1, min( 1000, absint( $v ) ) ) ) );
	register_setting( 'octk_settings', 'octk_uninstall_delete', array( 'sanitize_callback' => static fn( $v ) => '1' === $v ? '1' : '0' ) );
	register_setting( 'octk_settings', 'octk_sources_mode', array( 'sanitize_callback' => 'octk_sanitize_sources_mode' ) );
	register_setting( 'octk_settings', 'octk_sources_param', array( 'sanitize_callback' => 'octk_sanitize_sources_param' ) );
	register_setting( 'octk_settings', 'octk_sources_campaigns', array( 'sanitize_callback' => 'octk_sanitize_sources_campaigns' ) );
}

function octk_sanitize_roles( $value ): array {
	if ( ! is_array( $value ) ) {
		return array();
	}
	$valid = array_keys( wp_roles()->roles );
	return array_values( array_intersect( array_map( 'sanitize_key', $value ), $valid ) );
}

/**
 * Textarea, one host per line. Hostnames only - never URL/SQL fragments (§9).
 */
function octk_sanitize_internal_hosts( $value ): array {
	// The Settings API sanitizes twice when an option is first created
	// (update_option, then add_option); the second pass receives the array
	// returned by the first. Re-join so both passes agree.
	if ( is_array( $value ) ) {
		$value = implode( "\n", array_map( 'strval', $value ) );
	}
	$hosts = array();
	foreach ( preg_split( '/[\r\n]+/', (string) $value ) as $line ) {
		$host = strtolower( trim( $line ) );
		if ( '' === $host ) {
			continue;
		}
		if ( 1 === preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) && strlen( $host ) <= 255 ) {
			$hosts[] = $host;
		} else {
			/* translators: %s: the rejected hostname as entered. */
			add_settings_error( 'octk_internal_hosts', 'octk_bad_host', sprintf( __( 'Ignored invalid hostname: %s', 'hopcount-click-tracking' ), esc_html( $line ) ) );
		}
	}
	return array_values( array_unique( $hosts ) );
}

function octk_render_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hopcount-click-tracking' ) );
	}

	$enabled   = octk_enabled();
	$excluded  = get_option( 'octk_excluded_roles', octk_default_excluded_roles() );
	$hosts     = get_option( 'octk_internal_hosts', array() );
	$retention = octk_retention_months();
	$uninstall = '1' === get_option( 'octk_uninstall_delete', '0' );

	settings_errors();
	echo '<div class="wrap"><h1>' . esc_html__( 'Click Tracking Settings', 'hopcount-click-tracking' ) . '</h1><form method="post" action="options.php">';
	settings_fields( 'octk_settings' );

	echo '<h2>' . esc_html__( 'Tracking', 'hopcount-click-tracking' ) . '</h2><table class="form-table" role="presentation">';
	echo '<tr><th scope="row">' . esc_html__( 'Outbound click tracking', 'hopcount-click-tracking' ) . '</th><td><label><input type="checkbox" name="octk_enabled" value="1"' . checked( $enabled, true, false ) . ' /> ' . esc_html__( 'Enabled', 'hopcount-click-tracking' ) . '</label>';
	echo '<p class="description">' . esc_html__( 'When disabled, the endpoint stops recording immediately, even from still-cached pages.', 'hopcount-click-tracking' ) . '</p></td></tr>';

	echo '<tr><th scope="row">' . esc_html__( 'Exclude clicks from roles', 'hopcount-click-tracking' ) . '</th><td>';
	foreach ( wp_roles()->roles as $slug => $role ) {
		printf(
			'<label style="margin-right:1em;"><input type="checkbox" name="octk_excluded_roles[]" value="%s"%s /> %s</label>',
			esc_attr( $slug ),
			checked( in_array( $slug, (array) $excluded, true ), true, false ),
			esc_html( translate_user_role( $role['name'] ) )
		);
	}
	echo '<p class="description">' . esc_html__( 'Implemented by not loading the tracking listener for these logged-in users. Requires the full-page cache to bypass logged-in visitors.', 'hopcount-click-tracking' ) . '</p></td></tr>';

	$rl         = octk_rate_limit_enabled();
	$rl_per_min = octk_rate_limit_per_minute();
	echo '<tr><th scope="row">' . esc_html__( 'Rate limiting', 'hopcount-click-tracking' ) . '</th><td><label><input type="checkbox" name="octk_rate_limit" value="1"' . checked( $rl, true, false ) . ' /> ' . esc_html__( 'Limit clicks per visitor IP', 'hopcount-click-tracking' ) . '</label> ';
	printf(
		'<input type="number" name="octk_rate_limit_per_minute" value="%d" min="1" max="1000" style="width:5em;" aria-label="%s" /> %s',
		(int) $rl_per_min,
		esc_attr__( 'Clicks per minute', 'hopcount-click-tracking' ),
		esc_html__( 'clicks/minute', 'hopcount-click-tracking' )
	);
	echo '<p class="description">' . esc_html__( 'Requires a persistent object cache (e.g. Redis). Fails open: if the cache is unavailable, clicks are recorded without limiting.', 'hopcount-click-tracking' ) . '</p></td></tr>';
	echo '</table>';

	$source_mode  = octk_sources_mode();
	$source_modes = array(
		'off'     => array( __( 'Off', 'hopcount-click-tracking' ), __( 'Clicks are counted without a source.', 'hopcount-click-tracking' ) ),
		'landing' => array( __( 'Landing page only', 'hopcount-click-tracking' ), __( 'Records the source for clicks on the page a visitor arrives on. Reads the page address and the referrer in the browser; stores nothing on the visitor\'s device.', 'hopcount-click-tracking' ) ),
		'visit'   => array( __( 'Whole visit', 'hopcount-click-tracking' ), __( 'Also carries the source to later pages in the same browser tab, for up to 30 minutes of inactivity. Keeps one value in the tab\'s session storage for paid, email and listed-campaign visits; in the UK and EU this generally needs the visitor\'s consent.', 'hopcount-click-tracking' ) ),
	);
	echo '<h2>' . esc_html__( 'Traffic sources', 'hopcount-click-tracking' ) . '</h2>';
	echo '<p>' . esc_html__( 'Shows which kind of visit each click came from: paid, email, organic search, social or referral. Only hourly totals are stored.', 'hopcount-click-tracking' ) . '</p>';
	echo '<table class="form-table" role="presentation">';
	echo '<tr><th scope="row">' . esc_html__( 'Record the source of clicks', 'hopcount-click-tracking' ) . '</th><td><fieldset>';
	foreach ( $source_modes as $value => $text ) {
		printf(
			'<label><input type="radio" name="octk_sources_mode" value="%s"%s /> <strong>%s</strong></label><p class="description" style="margin:0 0 10px 24px;">%s</p>',
			esc_attr( $value ),
			checked( $source_mode, $value, false ),
			esc_html( $text[0] ),
			esc_html( $text[1] )
		);
	}
	echo '</fieldset></td></tr>';

	printf(
		'<tr><th scope="row"><label for="octk_sources_param">%s</label></th><td><input type="text" id="octk_sources_param" name="octk_sources_param" value="%s" class="regular-text code" spellcheck="false" />',
		esc_html__( 'Campaign parameter', 'hopcount-click-tracking' ),
		esc_attr( octk_sources_param() )
	);
	echo '<p class="description">' . esc_html__( 'The URL parameter that carries a campaign code, for example utm_campaign.', 'hopcount-click-tracking' ) . '</p></td></tr>';

	$campaign_lines = array();
	foreach ( octk_sources_campaigns() as $code => $channel ) {
		$campaign_lines[] = $code . ' = ' . $channel;
	}
	printf(
		'<tr><th scope="row"><label for="octk_sources_campaigns">%s</label></th><td><textarea id="octk_sources_campaigns" name="octk_sources_campaigns" rows="6" cols="45" class="code" spellcheck="false" placeholder="spring-sale = paid">%s</textarea>',
		esc_html__( 'Campaigns', 'hopcount-click-tracking' ),
		esc_textarea( implode( "\n", $campaign_lines ) )
	);
	echo '<p class="description">' . esc_html( sprintf(
		/* translators: %d: maximum number of campaigns. */
		__( 'One per line, as "code = channel" (channel is paid, email, organic_search, social or referral; paid if left out). Up to %d. Only codes listed here are ever recorded; any other value of the parameter is ignored.', 'hopcount-click-tracking' ),
		OCTK_SOURCES_MAX_CAMPAIGNS
	) ) . '</p>';
	echo '<p class="description">' . esc_html__( 'Clear your page cache after changing these so pages use the new settings.', 'hopcount-click-tracking' ) . '</p></td></tr>';
	echo '</table>';

	echo '<h2>' . esc_html__( 'Internal destinations', 'hopcount-click-tracking' ) . '</h2><table class="form-table" role="presentation">';
	echo '<tr><th scope="row">' . esc_html__( 'Additional internal hosts', 'hopcount-click-tracking' ) . '</th><td>';
	printf( '<textarea name="octk_internal_hosts" rows="4" cols="45" placeholder="links.example.com">%s</textarea>', esc_textarea( implode( "\n", (array) $hosts ) ) );
	echo '<p class="description">' . esc_html__( 'One hostname per line. The site host and its www alias are always internal. Matching links are never annotated or recorded. Purge page caches after changing.', 'hopcount-click-tracking' ) . '</p></td></tr>';
	echo '</table>';

	echo '<h2>' . esc_html__( 'Data retention', 'hopcount-click-tracking' ) . '</h2><table class="form-table" role="presentation">';
	printf(
		'<tr><th scope="row"><label for="octk_retention_months">%s</label></th><td><input type="number" id="octk_retention_months" name="octk_retention_months" value="%d" min="1" max="120" /> %s',
		esc_html__( 'Keep hourly counts for', 'hopcount-click-tracking' ),
		(int) $retention,
		esc_html__( 'months', 'hopcount-click-tracking' )
	);
	echo '<p class="description">' . esc_html__( 'Counts are stored as hourly aggregate buckets, not individual events. Lowering retention removes older buckets at the next scheduled cleanup.', 'hopcount-click-tracking' ) . '</p></td></tr>';
	echo '</table>';

	echo '<h2>' . esc_html__( 'Uninstall', 'hopcount-click-tracking' ) . '</h2><table class="form-table" role="presentation">';
	echo '<tr><th scope="row">' . esc_html__( 'On uninstall', 'hopcount-click-tracking' ) . '</th><td><label><input type="checkbox" name="octk_uninstall_delete" value="1"' . checked( $uninstall, true, false ) . ' /> ' . esc_html__( 'Delete all tracking data when the plugin is uninstalled', 'hopcount-click-tracking' ) . '</label>';
	echo '<p class="description">' . esc_html__( 'Off by default: uninstalling preserves data. Deactivating never deletes data.', 'hopcount-click-tracking' ) . '</p></td></tr>';
	echo '</table>';

	submit_button();
	echo '</form></div>';
}

/* ---------------------------------------------------------------------- */
/* Status                                                                  */
/* ---------------------------------------------------------------------- */

/**
 * Legacy adoption failed or is still pending: say so loudly, because the
 * debug log is invisible on production and the Report would otherwise be
 * silently empty.
 */
add_action( 'admin_notices', 'octk_adoption_notice' );
function octk_adoption_notice(): void {
	if ( ! current_user_can( 'manage_options' ) || ! octk_adoption_pending() ) {
		return;
	}
	$reason = (string) get_transient( OCTK_ADOPT_ERROR );
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Hopcount Click Tracking:', 'hopcount-click-tracking' ) . '</strong> '
		. esc_html__( 'existing click data has not been migrated yet', 'hopcount-click-tracking' )
		. ( '' !== $reason ? ' (' . esc_html( $reason ) . ')' : '' )
		. '. ' . esc_html__( 'Tracking and reports are paused until this is resolved; the migration retries on every page load.', 'hopcount-click-tracking' )
		. '</p></div>';
}

function octk_render_status_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hopcount-click-tracking' ) );
	}

	global $wpdb;

	// v1 tables drive the counts; the v2 row below reports label objects separately.
	$schema_ready = octk_tables_exist();
	$counts       = $schema_ready ? OCTK_Reporting::status_counts() : null;
	$next_run     = wp_next_scheduled( OCTK_RETENTION_HOOK );
	$routes       = rest_get_server()->get_routes( 'octk/v1' );

	$schema_ok = (int) get_option( 'octk_schema_version', 0 ) === OCTK_SCHEMA_VERSION;
	$route_ok  = isset( $routes['/octk/v1/click'] );
	$rl_active = octk_rate_limit_enabled() && wp_using_ext_object_cache();
	$v2_ok     = octk_schema_v2_ready();
	$v3_ok     = octk_schema_v3_ready();
	$v4_ok     = octk_schema_v4_ready();

	$source_modes  = array(
		'off'     => __( 'Off', 'hopcount-click-tracking' ),
		'landing' => __( 'Landing page only', 'hopcount-click-tracking' ),
		'visit'   => __( 'Whole visit', 'hopcount-click-tracking' ),
	);
	$failure_row = static function ( string $name ): array {
		$counter = octk_counter_get( $name );
		if ( 0 === $counter['count'] ) {
			return array( 'ok', __( 'None recorded', 'hopcount-click-tracking' ) );
		}
		return array(
			'warn',
			sprintf(
				/* translators: 1: number of failures, 2: date of the first one, 3: date and time of the latest one. */
				__( '%1$s since %2$s, last %3$s', 'hopcount-click-tracking' ),
				number_format_i18n( $counter['count'] ),
				wp_date( 'j M Y', $counter['first'] ),
				wp_date( 'j M Y, H:i', $counter['last'] )
			),
		);
	};
	$registration_failures = $failure_row( 'registration' );
	$source_failures       = $failure_row( 'source_write' );
	$origin_check          = octk_origin_check_enabled();

	// Origin route discovery runs from here or from cron, never from render.
	if ( octk_resolve_enabled() && null === octk_probe_origin() ) {
		octk_probe_origin_ensure();
	}
	$resolve      = octk_resolve_status();
	$resolve_next = wp_next_scheduled( OCTK_RESOLVE_HOOK );

	// state: ok (green) / warn (amber) / info (neutral fact).
	$rows = array(
		array( 'info', __( 'Plugin version', 'hopcount-click-tracking' ), OCTK_VERSION ),
		array(
			$schema_ok ? 'ok' : 'warn',
			__( 'Database schema version', 'hopcount-click-tracking' ),
			sprintf(
				/* translators: 1: installed schema version, 2: expected schema version. */
				__( '%1$s (expected %2$s)', 'hopcount-click-tracking' ),
				(string) get_option( 'octk_schema_version', '0' ),
				(string) OCTK_SCHEMA_VERSION
			),
		),
		array(
			octk_adoption_pending() ? 'warn' : 'ok',
			__( 'Legacy data migration', 'hopcount-click-tracking' ),
			octk_adoption_pending()
				/* translators: %s: failure reason recorded by the migration. */
				? sprintf( __( 'pending: %s', 'hopcount-click-tracking' ), (string) get_transient( OCTK_ADOPT_ERROR ) ?: __( 'not yet attempted', 'hopcount-click-tracking' ) )
				: __( 'not needed or complete', 'hopcount-click-tracking' ),
		),
		array( $schema_ready ? 'ok' : 'warn', __( 'Tracking tables', 'hopcount-click-tracking' ), $schema_ready ? __( 'Present', 'hopcount-click-tracking' ) : __( 'Missing - needs attention', 'hopcount-click-tracking' ) ),
		array( $v2_ok ? 'ok' : 'warn', __( 'Label schema (v2 objects)', 'hopcount-click-tracking' ), $v2_ok ? __( 'Present', 'hopcount-click-tracking' ) : __( 'Missing - needs attention', 'hopcount-click-tracking' ) ),
		array( octk_enabled() ? 'ok' : 'warn', __( 'Tracking', 'hopcount-click-tracking' ), octk_enabled() ? __( 'Enabled', 'hopcount-click-tracking' ) : __( 'Disabled', 'hopcount-click-tracking' ) ),
		array( $route_ok ? 'ok' : 'warn', __( 'REST click route', 'hopcount-click-tracking' ), $route_ok ? __( 'Registered', 'hopcount-click-tracking' ) : __( 'Not registered - needs attention', 'hopcount-click-tracking' ) ),
		array(
			$next_run ? 'ok' : 'warn',
			__( 'Retention cleanup', 'hopcount-click-tracking' ),
			$next_run
				/* translators: %s: formatted date/time of the next scheduled run. */
				? sprintf( __( 'Scheduled; next run %s', 'hopcount-click-tracking' ), octk_format_bucket( gmdate( 'Y-m-d H:i:s', $next_run ) ) )
				: __( 'Not scheduled - needs attention', 'hopcount-click-tracking' ),
		),
		array( 'info', __( 'Registered link identities (approx.)', 'hopcount-click-tracking' ), $counts ? number_format_i18n( $counts->links ) : __( 'n/a', 'hopcount-click-tracking' ) ),
		array( 'info', __( 'Aggregate buckets (approx.)', 'hopcount-click-tracking' ), $counts ? number_format_i18n( $counts->buckets ) : __( 'n/a', 'hopcount-click-tracking' ) ),
		array( 'info', __( 'Latest activity bucket', 'hopcount-click-tracking' ), $counts && $counts->last_bucket ? octk_format_bucket( $counts->last_bucket ) : __( 'None', 'hopcount-click-tracking' ) ),
		array( 'info', __( 'Persistent object cache', 'hopcount-click-tracking' ), wp_using_ext_object_cache() ? __( 'Detected', 'hopcount-click-tracking' ) : __( 'Not detected', 'hopcount-click-tracking' ) ),
		array(
			octk_rate_limit_enabled() && ! $rl_active ? 'warn' : 'info',
			__( 'Rate limiter', 'hopcount-click-tracking' ),
			$rl_active
				/* translators: %d: allowed clicks per minute per IP address. */
				? sprintf( __( 'Built-in limiter active (%d/min per IP, fail-open)', 'hopcount-click-tracking' ), (int) octk_rate_limit_per_minute() )
				: ( octk_rate_limit_enabled() ? __( 'Enabled but inactive - no persistent object cache (fail-open)', 'hopcount-click-tracking' ) : __( 'Allow-all default (put a CDN/WAF rate limit in front)', 'hopcount-click-tracking' ) ),
		),
		array( $v3_ok ? 'ok' : 'warn', __( 'Redirect schema (v3 objects)', 'hopcount-click-tracking' ), $v3_ok ? __( 'Present', 'hopcount-click-tracking' ) : __( 'Missing - needs attention', 'hopcount-click-tracking' ) ),
		array(
			in_array( $resolve['state'], array( 'working', 'disabled' ), true ) ? ( 'working' === $resolve['state'] ? 'ok' : 'info' ) : 'warn',
			__( 'Same-site redirect resolution', 'hopcount-click-tracking' ),
			$resolve['detail'],
		),
		array(
			'info',
			__( 'Resolved same-site links', 'hopcount-click-tracking' ),
			sprintf(
				/* translators: 1: outbound count, 2: internal count, 3: pending count, 4: unknown count, 5: rows due for a check. */
				__( '%1$s outbound, %2$s internal, %3$s pending, %4$s unknown; %5$s due', 'hopcount-click-tracking' ),
				number_format_i18n( $resolve['counts']['outbound'] ),
				number_format_i18n( $resolve['counts']['internal'] ),
				number_format_i18n( $resolve['counts']['pending'] ),
				number_format_i18n( $resolve['counts']['unknown'] ),
				number_format_i18n( $resolve['due'] )
			),
		),
		array(
			'info',
			__( 'Probes today', 'hopcount-click-tracking' ),
			/* translators: 1: probes made today, 2: daily cap. */
			sprintf( __( '%1$s of %2$s', 'hopcount-click-tracking' ), number_format_i18n( $resolve['today'] ), number_format_i18n( $resolve['cap'] ) ),
		),
		array( 'info', __( 'Probe route', 'hopcount-click-tracking' ), $resolve['origin'] ),
		array(
			$resolve_next ? 'ok' : ( 'disabled' === $resolve['state'] ? 'info' : 'warn' ),
			__( 'Redirect resolution cron', 'hopcount-click-tracking' ),
			$resolve_next
				? sprintf(
					/* translators: 1: next scheduled run, 2: last run or "never". */
					__( 'Scheduled; next run %1$s; last run %2$s', 'hopcount-click-tracking' ),
					octk_format_bucket( gmdate( 'Y-m-d H:i:s', $resolve_next ) ),
					$resolve['last_run'] ? octk_format_bucket( gmdate( 'Y-m-d H:i:s', $resolve['last_run'] ) ) : __( 'never', 'hopcount-click-tracking' )
				)
				: __( 'Not scheduled - needs attention', 'hopcount-click-tracking' ),
		),
		array( $v4_ok ? 'ok' : 'warn', __( 'Traffic-source schema (v4 objects)', 'hopcount-click-tracking' ), $v4_ok ? __( 'Present', 'hopcount-click-tracking' ) : __( 'Missing - needs attention', 'hopcount-click-tracking' ) ),
		array( 'info', __( 'Traffic sources', 'hopcount-click-tracking' ), $source_modes[ octk_sources_mode() ] ),
		array( 'info', __( 'Site source hook (octk_sources_hook)', 'hopcount-click-tracking' ), octk_sources_hook_declared() ? __( 'Declared: the site provides window.octkSource', 'hopcount-click-tracking' ) : __( 'Not declared', 'hopcount-click-tracking' ) ),
		array( 'info', __( 'Traffic-source buckets (approx.)', 'hopcount-click-tracking' ), $counts && isset( $counts->source_buckets ) ? number_format_i18n( $counts->source_buckets ) : __( 'n/a', 'hopcount-click-tracking' ) ),
		array(
			'info',
			__( 'Origin check on the click endpoint', 'hopcount-click-tracking' ),
			$origin_check
				/* translators: %s: comma-separated list of allowed origins. */
				? sprintf( __( 'On; allowed: %s', 'hopcount-click-tracking' ), implode( ', ', octk_allowed_origins() ) )
				: __( 'Off (octk_check_origin filter)', 'hopcount-click-tracking' ),
		),
		array( $registration_failures[0], __( 'Link registration failures', 'hopcount-click-tracking' ), $registration_failures[1] ),
		array( $source_failures[0], __( 'Traffic-source write failures', 'hopcount-click-tracking' ), $source_failures[1] ),
		array( 'info', __( 'WordPress', 'hopcount-click-tracking' ), get_bloginfo( 'version' ) ),
		array( 'info', __( 'PHP', 'hopcount-click-tracking' ), PHP_VERSION ),
		array( 'info', __( 'Database', 'hopcount-click-tracking' ), $wpdb->db_version() ),
	);

	octk_admin_styles();
	echo '<div class="wrap"><h1>' . esc_html__( 'Click Tracking Status', 'hopcount-click-tracking' ) . '</h1>';
	echo '<p>' . esc_html__( 'Read-only diagnosis. Counts are cached for five minutes and approximate.', 'hopcount-click-tracking' ) . '</p>';
	echo '<table class="widefat striped" style="max-width:760px;"><tbody>';
	foreach ( $rows as $row ) {
		printf(
			'<tr><td style="width:45%%;">%s</td><td><span class="octk-dot octk-dot-%s" aria-hidden="true"></span>%s</td></tr>',
			esc_html( $row[1] ),
			esc_attr( $row[0] ),
			esc_html( $row[2] )
		);
	}
	echo '</tbody></table>';

	if ( isset( $_GET['octk_cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag after a nonce-checked action.
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Resolution cache cleared. Every same-site link will be re-checked by the next cron runs; current answers keep serving until then.', 'hopcount-click-tracking' ) . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px;">';
	echo '<input type="hidden" name="action" value="octk_resolve_clear" />';
	wp_nonce_field( 'octk_resolve_clear' );
	submit_button( __( 'Clear resolution cache', 'hopcount-click-tracking' ), 'secondary', 'submit', false );
	echo ' <span class="description">' . esc_html__( 'Marks every same-site link for a fresh redirect check and rotates the probe signing secret. Use after changing redirect rules in bulk.', 'hopcount-click-tracking' ) . '</span>';
	echo '</form>';

	if ( isset( $_GET['octk_counters_reset'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag after a nonce-checked action.
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Failure counters reset.', 'hopcount-click-tracking' ) . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px;">';
	echo '<input type="hidden" name="action" value="octk_counters_reset" />';
	wp_nonce_field( 'octk_counters_reset' );
	submit_button( __( 'Reset failure counters', 'hopcount-click-tracking' ), 'secondary', 'submit', false );
	echo ' <span class="description">' . esc_html__( 'Sets the two failure counts above back to none.', 'hopcount-click-tracking' ) . '</span>';
	echo '</form></div>';
}

add_action( 'admin_post_octk_counters_reset', 'octk_handle_counters_reset' );
function octk_handle_counters_reset(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hopcount-click-tracking' ) );
	}
	check_admin_referer( 'octk_counters_reset' );
	octk_counters_reset();
	wp_safe_redirect( add_query_arg( array( 'page' => 'octk-status', 'octk_counters_reset' => '1' ), admin_url( 'admin.php' ) ) );
	exit;
}

add_action( 'admin_post_octk_resolve_clear', 'octk_handle_resolve_clear' );
function octk_handle_resolve_clear(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hopcount-click-tracking' ) );
	}
	check_admin_referer( 'octk_resolve_clear' );
	octk_resolve_clear();
	wp_safe_redirect( add_query_arg( array( 'page' => 'octk-status', 'octk_cleared' => '1' ), admin_url( 'admin.php' ) ) );
	exit;
}
