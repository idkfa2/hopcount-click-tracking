<?php
/**
 * Built-in rate limiter (scope §12): per-IP fixed-window counter on the
 * persistent object cache, attached behind the octk_click_allowed hook.
 *
 * Portable default stays allow-all: the limiter only acts when explicitly
 * enabled AND a persistent object cache is present (atomic incr). It FAILS
 * OPEN (decision 29): any cache unavailability records the click rather than
 * zeroing analytics; Cloudflare/WAF remains the outer abuse layer.
 *
 * Effective IP is REMOTE_ADDR only - never a raw CF-Connecting-IP header
 * (nginx/trusted-proxy normalization is the deployment's job, scope §12).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OCTK_RL_GROUP = 'octk_rl';

function octk_rate_limit_enabled(): bool {
	return '1' === get_option( 'octk_rate_limit', '0' );
}

function octk_rate_limit_per_minute(): int {
	// Generous by design: a 429 only drops the beacon (navigation is never
	// affected), and the threat is counter inflation, not load. Long
	// posts can carry ~30 outbound links, so an open-every-link reader plus
	// same-IP coincidences (CGNAT, offices) must fit comfortably.
	return max( 1, min( 1000, (int) get_option( 'octk_rate_limit_per_minute', 60 ) ) );
}

/**
 * Limiter identity for an address (1.4.0). IPv4 stays per address. Native
 * IPv6 is keyed on its /64, because one client can rotate freely inside
 * the /64 its network hands it; the octk_rate_limit_ipv6_prefix filter
 * (32 to 128) can restore /128. IPv4-mapped IPv6 (::ffff:a.b.c.d) is
 * treated as the IPv4 address it carries. Built from inet_pton() bytes, so
 * compressed and expanded spellings share a key. '' for anything invalid
 * (callers fail open).
 */
function octk_limiter_ip_key( string $ip ): string {
	$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton() warns on invalid input; '' is the handled result.
	if ( false === $packed ) {
		return '';
	}
	if ( 4 === strlen( $packed ) ) {
		return (string) inet_ntop( $packed );
	}
	if ( 16 !== strlen( $packed ) ) {
		return '';
	}
	if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
		return (string) inet_ntop( substr( $packed, 12 ) );
	}

	$prefix = max( 32, min( 128, (int) apply_filters( 'octk_rate_limit_ipv6_prefix', 64 ) ) );
	$bytes  = intdiv( $prefix, 8 );
	$masked = substr( $packed, 0, $bytes );
	if ( 0 !== $prefix % 8 ) {
		$masked .= chr( ord( $packed[ $bytes ] ) & ( 0xff << ( 8 - $prefix % 8 ) ) & 0xff );
	}
	return bin2hex( $masked ) . '/' . $prefix;
}

/**
 * Count this hit in the current one-minute window; true while within limit.
 * Atomicity: wp_cache_add is NX, wp_cache_incr maps to Redis INCRBY.
 */
function octk_limiter_check( string $ip, int $limit, int $now ): bool {
	$key = 'ip:' . $ip . ':' . (int) floor( $now / MINUTE_IN_SECONDS );

	wp_cache_add( $key, 0, OCTK_RL_GROUP, 2 * MINUTE_IN_SECONDS );
	$count = wp_cache_incr( $key, 1, OCTK_RL_GROUP );

	if ( false === $count ) {
		return true; // Fail open.
	}
	return (int) $count <= $limit;
}

add_filter( 'octk_click_allowed', 'octk_builtin_limiter', 10, 2 );
function octk_builtin_limiter( $allowed, $token ) {
	if ( ! $allowed ) {
		return $allowed; // Another limiter already rejected.
	}
	if ( ! octk_rate_limit_enabled() || ! wp_using_ext_object_cache() ) {
		return $allowed;
	}
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated by inet_pton() in octk_limiter_ip_key().
	$key = octk_limiter_ip_key( $ip );
	if ( '' === $key ) {
		return $allowed; // Missing or invalid address: fail open.
	}
	return octk_limiter_check( $key, octk_rate_limit_per_minute(), time() );
}
