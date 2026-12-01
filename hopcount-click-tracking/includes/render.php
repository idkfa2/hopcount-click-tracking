<?php
/**
 * Render path (scope §5): annotate eligible outbound links in the_content
 * with data-octk-token, and enqueue the click listener.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OCTK_CONTENT_FILTER_PRIORITY = 50;

function octk_register_render_hooks(): void {
	// Priority 50: after blocks and do_shortcode (11), before typical theme
	// content injectors at 98/99/100 (decision 26). Filterable (decision 42).
	add_filter(
		'the_content',
		'octk_filter_content',
		(int) apply_filters( 'octk_content_filter_priority', OCTK_CONTENT_FILTER_PRIORITY )
	);
	add_action( 'wp_enqueue_scripts', 'octk_enqueue_listener' );
}

/**
 * Contexts where the filter must return HTML untouched (scope §3).
 */
function octk_render_context_allowed(): bool {
	if ( ! octk_enabled() ) {
		return false;
	}
	if ( is_admin() || is_feed() || is_embed() || is_preview() || is_customize_preview() ) {
		return false;
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return false;
	}
	if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return false;
	}
	return true;
}

function octk_filter_content( $content ) {
	if ( ! is_string( $content ) || '' === $content ) {
		return $content;
	}

	try {
		if ( ! octk_render_context_allowed() ) {
			return $content;
		}

		$source_id = get_the_ID();
		if ( ! is_int( $source_id ) || $source_id <= 0 ) {
			return $content;
		}

		// Same-site redirect resolution (resolve.php): discover cloak
		// candidates in the rendered HTML and probe never-confirmed ones
		// within a small budget, so pass 1 and pass 2 see the same answers.
		octk_resolve_prepare_render( $content, $source_id );

		// Pass 1: collect eligible destinations + their label candidates
		// (anchor text / aria-label / img alt) in one token walk.
		$destinations = octk_collect_destinations( $content );

		if ( empty( $destinations ) ) {
			return $content;
		}

		$tokens = OCTK_Registry::tokens_for( 'post', $source_id, array_values( $destinations ) );
		if ( OCTK_Registry::take_failure() ) {
			octk_registration_failed();
		}
		if ( empty( $tokens ) ) {
			return $content; // Fail-soft: registration unavailable, render unchanged.
		}

		// Pass 2: annotate.
		$processor = new WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag( 'a' ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$normalized = octk_normalize_destination( $href );
			if ( null === $normalized || ! isset( $tokens[ $normalized['url'] ] ) ) {
				continue;
			}
			$processor->set_attribute( 'data-octk-token', $tokens[ $normalized['url'] ] );
		}

		return $processor->get_updated_html();
	} catch ( Throwable $e ) {
		// Never break rendering because tracking failed (success criterion 11).
		octk_log( 'render filter failure: ' . $e->getMessage() );
		return $content;
	}
}

/**
 * A query failure left links on this render without tokens (1.4.0). Count it
 * for the Status screen (visible without WP_DEBUG) and ask page caches not
 * to store this response, so the next view retries instead of serving a page
 * whose clicks go uncounted. DONOTCACHEPAGE is honoured by WP Rocket, WP
 * Super Cache, W3 Total Cache and LiteSpeed Cache. A CDN that caches HTML
 * (Cloudflare APO and the like) goes by the response headers instead: those
 * are sent too while they still can be, which is the usual case when a page
 * cache buffers the output.
 */
function octk_registration_failed(): void {
	octk_counter_bump( 'registration' );
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- page-cache convention (WP Rocket, W3TC, LiteSpeed).
	}
	if ( ! headers_sent() ) {
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
	}
	do_action( 'octk_registration_failed' );
}

/**
 * Enqueue-only role exclusion (scope §9, decision 9): excluded logged-in users
 * simply never receive the listener. There is no endpoint-side backstop.
 */
function octk_user_is_excluded(): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	$excluded = get_option( 'octk_excluded_roles', octk_default_excluded_roles() );
	if ( ! is_array( $excluded ) || empty( $excluded ) ) {
		return false;
	}
	$user = wp_get_current_user();
	return (bool) array_intersect( $excluded, (array) $user->roles );
}

function octk_enqueue_listener(): void {
	if ( ! octk_enabled() || ! is_singular() || octk_user_is_excluded() ) {
		return;
	}

	// Traffic sources (1.4.0): the detection lives in its own script, loaded
	// only when a mode is on, so sites with the feature off keep the small
	// listener. As a dependency it is printed, and runs, before the listener.
	$source_config = octk_sources_listener_config();
	$deps          = array();
	if ( ! empty( $source_config ) ) {
		wp_enqueue_script(
			'octk-sources',
			plugins_url( 'js/sources.js', OCTK_PLUGIN_FILE ),
			array(),
			OCTK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$deps[] = 'octk-sources';
	}

	// defer is acceptable; delay-until-interaction is not (scope §10): see
	// octk_exclude_from_delay_js() below.
	wp_enqueue_script(
		'octk-listener',
		plugins_url( 'js/listener.js', OCTK_PLUGIN_FILE ),
		$deps,
		OCTK_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
	// Attached to whichever of the two scripts is printed first, so the
	// config is defined before either runs.
	wp_add_inline_script(
		empty( $deps ) ? 'octk-listener' : 'octk-sources',
		'window.octkConfig = ' . wp_json_encode( array_merge( array( 'endpoint' => rest_url( 'octk/v1/click' ) ), $source_config ) ) . ';',
		'before'
	);
}

/**
 * Keep the plugin's scripts and their inline config out of WP Rocket's
 * "Delay JavaScript execution" (1.4.0). A delayed listener only starts at the
 * visitor's first interaction, which can be the very click to be counted,
 * and the traffic source is worked out when the script loads. Other
 * optimisers need the same exclusion set by hand (see the readme FAQ).
 *
 * @param mixed $exclusions Patterns matched against script tags.
 */
add_filter( 'rocket_delay_js_exclusions', 'octk_exclude_from_delay_js' );
function octk_exclude_from_delay_js( $exclusions ) {
	if ( ! is_array( $exclusions ) ) {
		$exclusions = array();
	}
	$exclusions[] = 'hopcount-click-tracking/js/';
	$exclusions[] = 'octkConfig';
	return $exclusions;
}
