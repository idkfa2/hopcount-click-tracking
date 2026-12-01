<?php

/**
 * Optional origin check on the click endpoint (1.4.0, review item #9).
 */
class OCTK_Origin_Test extends WP_UnitTestCase {

	private $server;
	private $token;

	public function set_up() {
		parent::set_up();
		OCTK_Registry::reset_memo();
		update_option( 'octk_enabled', '1' );
		// wp-env pins WP_HOME / WP_SITEURL as constants, so set the URLs at
		// the function level.
		add_filter( 'home_url', array( $this, 'fake_home' ), 10, 2 );
		add_filter( 'site_url', array( $this, 'fake_site' ), 10, 2 );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $wp_rest_server );

		$post_id     = self::factory()->post->create();
		$dest        = octk_normalize_destination( 'https://merchant.example/deal' );
		$this->token = array_values( OCTK_Registry::tokens_for( 'post', $post_id, array( $dest ) ) )[0];
	}

	public $site_base = 'https://example.org';

	public function fake_home( $url, $path ) {
		return 'https://example.org' . ( is_string( $path ) && '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
	}

	public function fake_site( $url, $path ) {
		return $this->site_base . ( is_string( $path ) && '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
	}

	private function allowed(): array {
		return array( 'https://example.org' );
	}

	private function click( array $headers ): int {
		$request = new WP_REST_Request( 'POST', '/octk/v1/click' );
		$request->set_body_params( array( 'token' => $this->token ) );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		return $this->server->dispatch( $request )->get_status();
	}

	private function hits(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(hits), 0) FROM ' . octk_table_clicks() );
	}

	public function test_off_by_default() {
		$this->assertFalse( octk_origin_check_enabled() );
		$this->assertSame( 200, $this->click( array( 'Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'cross-site' ) ) );
		$this->assertSame( 1, $this->hits() );
	}

	/**
	 * Every row of the decision table.
	 *
	 * @dataProvider decisions
	 */
	public function test_decision_table( $origin, $fetch_site, bool $expected ) {
		$this->assertSame( $expected, octk_origin_decision( $origin, $fetch_site, $this->allowed() ) );
	}

	public function decisions(): array {
		$own   = 'https://example.org';
		$other = 'https://evil.example';
		return array(
			// Sec-Fetch-Site: same-origin -> allow, any Origin.
			'same-origin, own origin'      => array( $own, 'same-origin', true ),
			'same-origin, null origin'     => array( 'null', 'same-origin', true ),
			'same-origin, no origin'       => array( null, 'same-origin', true ),
			// same-site / cross-site -> only an allowed Origin.
			'same-site, own origin'        => array( $own, 'same-site', true ),
			'same-site, sibling subdomain' => array( 'https://shop.example.org', 'same-site', false ),
			'same-site, null'              => array( 'null', 'same-site', false ),
			'same-site, missing'           => array( null, 'same-site', false ),
			'cross-site, own origin'       => array( $own, 'cross-site', true ),
			'cross-site, other'            => array( $other, 'cross-site', false ),
			'cross-site, null'             => array( 'null', 'cross-site', false ),
			'cross-site, missing'          => array( null, 'cross-site', false ),
			// none -> allow.
			'none'                         => array( null, 'none', true ),
			// Missing or unknown Sec-Fetch-Site -> fall back to Origin.
			'no sfs, own origin'           => array( $own, null, true ),
			'no sfs, no origin'            => array( null, null, true ),
			'no sfs, null origin'          => array( 'null', null, true ),
			'no sfs, other origin'         => array( $other, null, false ),
			'unknown sfs, own origin'      => array( $own, 'weird', true ),
			'unknown sfs, other origin'    => array( $other, 'weird', false ),
			'unknown sfs, no origin'       => array( null, 'weird', true ),
			// Malformed, empty or multiple Origin -> always refuse.
			'empty origin'                 => array( '', null, false ),
			'empty origin, same-origin'    => array( '', 'same-origin', false ),
			'two origins'                  => array( "{$own}, {$other}", null, false ),
			'origin with path'             => array( "{$own}/page", null, false ),
			'origin with query'            => array( "{$own}?x=1", null, false ),
			'origin with fragment'         => array( "{$own}#x", null, false ),
			'origin with userinfo'         => array( 'https://user@example.org', null, false ),
			'not a url'                    => array( 'example.org', null, false ),
			'other scheme'                 => array( 'ftp://example.org', null, false ),
			// Exact scheme, host and effective port.
			'wrong scheme'                 => array( 'http://example.org', null, false ),
			'wrong port'                   => array( 'https://example.org:8443', null, false ),
			'default port spelled out'     => array( 'https://example.org:443', null, true ),
			'uppercase'                    => array( 'HTTPS://EXAMPLE.ORG', null, true ),
			'lookalike suffix'             => array( 'https://example.org.evil.example', null, false ),
			'lookalike prefix'             => array( 'https://notexample.org', null, false ),
			'www is not implied'           => array( 'https://www.example.org', null, false ),
		);
	}

	public function test_origin_from_url_normalises() {
		$this->assertSame( 'https://example.org', octk_origin_from_url( 'https://Example.org:443/some/path?x=1' ) );
		$this->assertSame( 'http://example.org', octk_origin_from_url( 'http://example.org:80' ) );
		$this->assertSame( 'http://example.org:8080', octk_origin_from_url( 'http://example.org:8080/' ) );
		$this->assertNull( octk_origin_from_url( 'https://user:pw@example.org' ) );
		$this->assertNull( octk_origin_from_url( 'javascript:alert(1)' ) );
		$this->assertNull( octk_origin_from_url( '' ) );
	}

	public function test_allowed_origins_seeded_from_home_and_site_never_the_request_host() {
		$this->site_base = 'https://example.org/wp';
		$host                 = $_SERVER['HTTP_HOST'] ?? null;
		$_SERVER['HTTP_HOST'] = 'evil.example';
		try {
			$this->assertSame( array( 'https://example.org' ), octk_allowed_origins() );
		} finally {
			if ( null === $host ) {
				unset( $_SERVER['HTTP_HOST'] );
			} else {
				$_SERVER['HTTP_HOST'] = $host;
			}
		}
	}

	public function test_aliases_and_separate_front_ends_are_added_explicitly() {
		$add = static function ( array $origins ): array {
			$origins[] = 'https://www.example.org';
			$origins[] = 'https://app.example.net:8443/';
			$origins[] = 'not an origin';
			return $origins;
		};
		add_filter( 'octk_allowed_origins', $add );
		$allowed = octk_allowed_origins();
		remove_filter( 'octk_allowed_origins', $add );

		$this->assertSame( array( 'https://example.org', 'https://www.example.org', 'https://app.example.net:8443' ), $allowed );
		$this->assertTrue( octk_origin_decision( 'https://www.example.org', 'same-site', $allowed ) );
		$this->assertTrue( octk_origin_decision( 'https://app.example.net:8443', 'cross-site', $allowed ) );
	}

	public function test_enabled_endpoint_rejects_before_any_write_and_before_the_limiter() {
		add_filter( 'octk_check_origin', '__return_true' );
		$limiter_calls = 0;
		$limiter       = static function ( $allowed ) use ( &$limiter_calls ) {
			$limiter_calls++;
			return $allowed;
		};
		add_filter( 'octk_click_allowed', $limiter );
		try {
			$this->assertSame( 403, $this->click( array( 'Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'cross-site' ) ) );
			$this->assertSame( 0, $this->hits(), 'no increment on rejection' );
			$this->assertSame( 0, $limiter_calls, 'a refused request uses no rate-limit quota' );

			$this->assertSame( 200, $this->click( array( 'Origin' => 'https://example.org', 'Sec-Fetch-Site' => 'same-origin' ) ) );
			$this->assertSame( 200, $this->click( array() ), 'non-browser client without either header' );
			$this->assertSame( 2, $this->hits() );
			$this->assertSame( 2, $limiter_calls, 'rate limiting is unaffected for allowed requests' );
		} finally {
			remove_filter( 'octk_click_allowed', $limiter );
			remove_filter( 'octk_check_origin', '__return_true' );
		}
	}

	public function test_decision_filter_can_allow_a_deliberate_opaque_origin() {
		add_filter( 'octk_check_origin', '__return_true' );
		$allow_null = static function ( $allowed, $origin ) {
			return $allowed || 'null' === $origin;
		};
		try {
			$this->assertSame( 403, $this->click( array( 'Origin' => 'null', 'Sec-Fetch-Site' => 'cross-site' ) ) );
			add_filter( 'octk_origin_allowed', $allow_null, 10, 2 );
			$this->assertSame( 200, $this->click( array( 'Origin' => 'null', 'Sec-Fetch-Site' => 'cross-site' ) ) );
		} finally {
			remove_filter( 'octk_origin_allowed', $allow_null, 10 );
			remove_filter( 'octk_check_origin', '__return_true' );
		}
	}

	public function test_master_switch_rejection_cannot_be_overridden_by_the_origin_filter() {
		add_filter( 'octk_check_origin', '__return_true' );
		add_filter( 'octk_origin_allowed', '__return_true' );
		update_option( 'octk_enabled', '0' );
		try {
			$this->assertSame( 403, $this->click( array( 'Origin' => 'https://example.org' ) ) );
			$this->assertSame( 0, $this->hits() );
		} finally {
			remove_filter( 'octk_origin_allowed', '__return_true' );
			remove_filter( 'octk_check_origin', '__return_true' );
		}
	}
}
