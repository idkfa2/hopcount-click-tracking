<?php
/**
 * Public click endpoint (scope §5): POST /wp-json/octk/v1/click.
 * POST-only, intentionally public, token-only. No GET variant may ever be
 * added (query-string tokens would leak into access logs — decision 30).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function octk_register_rest_routes(): void {
	register_rest_route(
		'octk/v1',
		'/click',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			// Intentionally public: this is a click beacon endpoint hit by
			// anonymous visitors, so authentication would prove nothing.
			// Safety comes from the design instead: POST-only (no GET variant
			// ever); the token is 32 hex, validated by the args schema and
			// looked up against a unique index; the optional source fields
			// (ch, cmp, entry) are checked against the current settings in the
			// handler and can only add to an aggregate; the response exposes
			// no data (a bare {recorded:true} or a 4xx); the only writes are
			// aggregate counter increments (hourly, and per source when a
			// mode is on), never link metadata; and abuse is bounded by the
			// recommended CDN/WAF rate limit, the built-in per-IP limiter and
			// the optional origin check (scope §5, §11).
			'permission_callback' => '__return_true',
			'callback'            => 'octk_handle_click',
			'args'                => array(
				'token' => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => 'octk_validate_token_arg',
				),
			),
		)
	);
}

function octk_validate_token_arg( $value ): bool {
	return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $value );
}

/**
 * Hourly UTC bucket start for a Unix timestamp (scope §7).
 */
function octk_bucket_for( int $timestamp ): string {
	return gmdate( 'Y-m-d H:00:00', $timestamp );
}

/* ---------------------------------------------------------------------- */
/* Optional origin check (1.4.0)                                           */
/* ---------------------------------------------------------------------- */

/**
 * Off by default; a site turns it on with the octk_check_origin filter.
 * Stops pages on other sites from making their visitors' browsers send
 * clicks. Browser-abuse hardening only: a script can forge these headers,
 * so this never replaces rate limiting.
 */
function octk_origin_check_enabled(): bool {
	return (bool) apply_filters( 'octk_check_origin', false );
}

/**
 * Canonical origin (scheme://host[:port], lowercase, default port dropped)
 * of a full URL such as home_url(). Null when it has no usable origin.
 */
function octk_origin_from_url( string $url ): ?string {
	$parts = wp_parse_url( trim( $url ) );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return null;
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( 'http' !== $scheme && 'https' !== $scheme ) {
		return null;
	}
	$host = strtolower( $parts['host'] );
	if ( 1 !== preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)$/', $host ) ) {
		return null;
	}
	$port    = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
	$default = ( 'https' === $scheme ) ? 443 : 80;
	return $scheme . '://' . $host . ( ( $port > 0 && $port !== $default ) ? ':' . $port : '' );
}

/**
 * Canonical origin of an Origin header value, strictly: scheme, host and
 * optional port only. Userinfo, a path, a query, a fragment, several
 * values or anything else malformed gives null; nothing is salvaged.
 */
function octk_origin_from_header( string $value ): ?string {
	if ( 1 !== preg_match( '#^https?://[^/?\#@\s,]+$#i', $value ) ) {
		return null;
	}
	return octk_origin_from_url( $value );
}

/**
 * Origins that may send clicks: the configured home and site URLs, plus
 * whatever the octk_allowed_origins filter adds (a www alias, a separate
 * front end). Exact scheme, host and effective port; never the incoming
 * Host header, never suffix matching.
 *
 * @return string[] Canonical origins.
 */
function octk_allowed_origins(): array {
	$seeds   = array( home_url(), site_url() );
	$origins = array();
	foreach ( (array) apply_filters( 'octk_allowed_origins', $seeds ) as $candidate ) {
		$origin = is_string( $candidate ) ? octk_origin_from_url( $candidate ) : null;
		if ( null !== $origin ) {
			$origins[ $origin ] = true;
		}
	}
	return array_keys( $origins );
}

/**
 * The decision table. $origin and $fetch_site are the raw header values,
 * null when the header is absent.
 *
 * | Sec-Fetch-Site            | Outcome                                      |
 * |---------------------------|----------------------------------------------|
 * | same-origin               | allow (any Origin, including "null")         |
 * | none                      | allow                                        |
 * | same-site, cross-site     | allow only an Origin on the allowed list     |
 * | missing or anything else  | Origin allowed, missing or "null": allow     |
 *
 * An Origin that is present but empty, malformed or multiple is always
 * refused.
 *
 * @param string[] $allowed Canonical origins.
 */
function octk_origin_decision( ?string $origin, ?string $fetch_site, array $allowed ): bool {
	$is_null   = null !== $origin && 'null' === $origin;
	$canonical = ( null !== $origin && ! $is_null ) ? octk_origin_from_header( $origin ) : null;
	if ( null !== $origin && ! $is_null && null === $canonical ) {
		return false;
	}
	$listed = null !== $canonical && in_array( $canonical, $allowed, true );

	switch ( null === $fetch_site ? '' : strtolower( trim( $fetch_site ) ) ) {
		case 'same-origin':
		case 'none':
			return true;
		case 'same-site':
		case 'cross-site':
			return $listed;
		default:
			return null === $origin || $is_null || $listed;
	}
}

/**
 * Endpoint sequence (scope §5): master switch → token syntax (arg schema) →
 * optional origin check → rate limiter → unique-index lookup → atomic
 * increment → optional traffic-source increment. No metadata writes.
 */
function octk_handle_click( WP_REST_Request $request ) {
	global $wpdb;

	// 1. Master switch: cached pages keep beaconing after a disable.
	if ( ! octk_enabled() ) {
		return new WP_Error( 'octk_disabled', __( 'Tracking is disabled.', 'hopcount-click-tracking' ), array( 'status' => 403 ) );
	}

	// 2. Token syntax was enforced by the args schema; defend anyway.
	$token = $request->get_param( 'token' );
	if ( ! octk_validate_token_arg( $token ) ) {
		return new WP_Error( 'octk_bad_token', __( 'Invalid token.', 'hopcount-click-tracking' ), array( 'status' => 400 ) );
	}

	// 3. Origin check (opt-in): before the limiter, so a refused request
	// uses none of the visitor's quota, and before any write.
	if ( octk_origin_check_enabled() ) {
		$origin     = $request->get_header( 'origin' );
		$fetch_site = $request->get_header( 'sec_fetch_site' );
		$allowed    = octk_origin_decision( $origin, $fetch_site, octk_allowed_origins() );
		if ( ! (bool) apply_filters( 'octk_origin_allowed', $allowed, $origin, $fetch_site ) ) {
			return new WP_Error( 'octk_bad_origin', __( 'Origin not allowed.', 'hopcount-click-tracking' ), array( 'status' => 403 ) );
		}
	}

	// 4. Rate limiter: allow-all portable default; the built-in per-IP
	// limiter or a site plugin hooks in here. Fails open by design (decision 29).
	if ( ! (bool) apply_filters( 'octk_click_allowed', true, $token, $request ) ) {
		return new WP_Error( 'octk_rate_limited', __( 'Too many requests.', 'hopcount-click-tracking' ), array( 'status' => 429 ) );
	}

	// 5. Unique-index lookup; every known token is eligible in v1.
	$links = octk_table_links();
	$link  = $wpdb->get_row(
		$wpdb->prepare( 'SELECT id, source_id FROM %i WHERE public_token = UNHEX(%s)', $links, $token )
	);
	if ( ! is_object( $link ) ) {
		return new WP_Error( 'octk_unknown_token', __( 'Unknown token.', 'hopcount-click-tracking' ), array( 'status' => 404 ) );
	}
	$link_id = (int) $link->id;

	// 6. Atomic increment of the current hourly UTC bucket. The bucket is
	// computed once so the source row below can never land in another hour.
	$bucket = octk_bucket_for( time() );
	$clicks = octk_table_clicks();
	$result = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (link_id, bucket_start_utc, hits) VALUES (%d, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
			$clicks,
			$link_id,
			$bucket
		)
	);
	if ( false === $result ) {
		octk_log( 'click increment failed: ' . $wpdb->last_error );
		return new WP_Error( 'octk_storage_error', __( 'Unable to record click.', 'hopcount-click-tracking' ), array( 'status' => 500 ) );
	}

	// 7. Traffic source (optional fields ch, cmp, entry): outside the args
	// schema on purpose, so a bad value can never cost the base click. A
	// failed source write is counted on the Status screen; the click stands.
	try {
		$source = octk_normalize_source(
			$request->get_param( 'ch' ),
			$request->get_param( 'cmp' ),
			$request->get_param( 'entry' ),
			(int) $link->source_id
		);
		if ( null !== $source ) {
			octk_record_source( $link_id, $bucket, $source );
		}
	} catch ( Throwable $e ) {
		octk_log( 'source handling failed: ' . $e->getMessage() );
		octk_counter_bump( 'source_write' );
	}

	return rest_ensure_response( array( 'recorded' => true ) );
}
