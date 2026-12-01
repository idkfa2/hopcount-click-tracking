<?php

class OCTK_Limiter_Test extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_cache_flush();
	}

	public function test_allows_up_to_limit_then_denies_within_window() {
		$now = 1754820000; // fixed timestamp, single window
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertTrue( octk_limiter_check( '203.0.113.9', 5, $now ), "hit $i should pass" );
		}
		$this->assertFalse( octk_limiter_check( '203.0.113.9', 5, $now ) );
	}

	public function test_windows_reset_and_ips_are_independent() {
		$now = 1754820000;
		for ( $i = 0; $i < 5; $i++ ) {
			octk_limiter_check( '203.0.113.9', 5, $now );
		}
		$this->assertFalse( octk_limiter_check( '203.0.113.9', 5, $now ) );

		// Next minute window: counter resets.
		$this->assertTrue( octk_limiter_check( '203.0.113.9', 5, $now + MINUTE_IN_SECONDS ) );
		// Different IP in the exhausted window: unaffected.
		$this->assertTrue( octk_limiter_check( '198.51.100.1', 5, $now ) );
	}

	public function test_filter_inactive_without_persistent_cache() {
		update_option( 'octk_rate_limit', '1' );
		update_option( 'octk_rate_limit_per_minute', 1 );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

		// wp-env tests have no persistent object cache: limiter must stand aside.
		$this->assertFalse( (bool) wp_using_ext_object_cache() );
		$this->assertTrue( apply_filters( 'octk_click_allowed', true, str_repeat( 'a', 32 ) ) );
		$this->assertTrue( apply_filters( 'octk_click_allowed', true, str_repeat( 'a', 32 ) ) );

		delete_option( 'octk_rate_limit' );
	}

	public function test_respects_prior_rejection() {
		$this->assertFalse( octk_builtin_limiter( false, str_repeat( 'a', 32 ) ) );
	}

	public function test_per_minute_setting_clamped() {
		update_option( 'octk_rate_limit_per_minute', 99999 );
		$this->assertSame( 1000, octk_rate_limit_per_minute() );
		update_option( 'octk_rate_limit_per_minute', 0 );
		$this->assertSame( 1, octk_rate_limit_per_minute() );
		delete_option( 'octk_rate_limit_per_minute' );
	}

	/* ---------------- 1.4.0: IPv6 keyed on /64 (review item #8) ---------------- */

	public function test_ipv4_key_is_the_address() {
		$this->assertSame( '203.0.113.9', octk_limiter_ip_key( '203.0.113.9' ) );
		$this->assertNotSame( octk_limiter_ip_key( '203.0.113.9' ), octk_limiter_ip_key( '203.0.113.10' ) );
	}

	public function test_ipv6_same_64_shares_a_key_and_a_different_64_does_not() {
		$a = octk_limiter_ip_key( '2001:db8:1:2:aaaa:bbbb:cccc:dddd' );
		$b = octk_limiter_ip_key( '2001:db8:1:2::1' );
		$c = octk_limiter_ip_key( '2001:db8:1:3::1' );

		$this->assertSame( $a, $b );
		$this->assertNotSame( $a, $c );
		$this->assertStringEndsWith( '/64', $a );
	}

	public function test_ipv6_same_64_shares_a_quota() {
		$now = 1754820000;
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( octk_limiter_check( octk_limiter_ip_key( '2001:db8:1:2::' . dechex( $i + 1 ) ), 5, $now ) );
		}
		$this->assertFalse( octk_limiter_check( octk_limiter_ip_key( '2001:db8:1:2:ffff::9' ), 5, $now ), 'rotating inside the /64 does not reset the count' );
		$this->assertTrue( octk_limiter_check( octk_limiter_ip_key( '2001:db8:1:3::1' ), 5, $now ), 'another /64 is unaffected' );
	}

	public function test_ipv6_compressed_and_expanded_forms_agree() {
		$this->assertSame(
			octk_limiter_ip_key( '2001:db8::1' ),
			octk_limiter_ip_key( '2001:0db8:0000:0000:0000:0000:0000:0001' )
		);
		$this->assertSame( octk_limiter_ip_key( '2001:DB8::1' ), octk_limiter_ip_key( '2001:db8::1' ) );
	}

	public function test_ipv4_mapped_ipv6_is_keyed_as_ipv4() {
		$this->assertSame( '203.0.113.9', octk_limiter_ip_key( '::ffff:203.0.113.9' ) );
		$this->assertSame( '203.0.113.9', octk_limiter_ip_key( '::ffff:cb00:7109' ) );
		$this->assertNotSame( octk_limiter_ip_key( '::ffff:203.0.113.9' ), octk_limiter_ip_key( '::ffff:203.0.113.10' ), 'mapped visitors do not share one bucket' );
	}

	public function test_ipv6_prefix_filter_restores_128_and_is_clamped() {
		$full = static fn() => 128;
		add_filter( 'octk_rate_limit_ipv6_prefix', $full );
		$a = octk_limiter_ip_key( '2001:db8:1:2::1' );
		$b = octk_limiter_ip_key( '2001:db8:1:2::2' );
		remove_filter( 'octk_rate_limit_ipv6_prefix', $full );
		$this->assertNotSame( $a, $b );
		$this->assertStringEndsWith( '/128', $a );

		$tiny = static fn() => 1;
		add_filter( 'octk_rate_limit_ipv6_prefix', $tiny );
		$clamped = octk_limiter_ip_key( '2001:db8:1:2::1' );
		remove_filter( 'octk_rate_limit_ipv6_prefix', $tiny );
		$this->assertStringEndsWith( '/32', $clamped );

		$odd = static fn() => 60;
		add_filter( 'octk_rate_limit_ipv6_prefix', $odd );
		$x = octk_limiter_ip_key( '2001:db8:1:20::1' );
		$y = octk_limiter_ip_key( '2001:db8:1:2f::1' );
		$z = octk_limiter_ip_key( '2001:db8:1:30::1' );
		remove_filter( 'octk_rate_limit_ipv6_prefix', $odd );
		$this->assertSame( $x, $y, 'a /60 masks the low 4 bits of the fourth group' );
		$this->assertNotSame( $x, $z );
	}

	public function test_invalid_or_missing_address_fails_open() {
		$this->assertSame( '', octk_limiter_ip_key( '' ) );
		$this->assertSame( '', octk_limiter_ip_key( 'not-an-ip' ) );
		$this->assertSame( '', octk_limiter_ip_key( '203.0.113.9, 10.0.0.1' ) );

		update_option( 'octk_rate_limit', '1' );
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		$this->assertTrue( octk_builtin_limiter( true, str_repeat( 'a', 32 ) ) );
		delete_option( 'octk_rate_limit' );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	}

	public function test_forwarding_headers_are_never_used() {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.77';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.78';
		update_option( 'octk_rate_limit', '1' );
		update_option( 'octk_rate_limit_per_minute', 1 );

		$using = wp_using_ext_object_cache( true ); // pretend a persistent cache
		try {
			$this->assertTrue( octk_builtin_limiter( true, str_repeat( 'a', 32 ) ) );
			$this->assertFalse( octk_builtin_limiter( true, str_repeat( 'a', 32 ) ), 'second hit from the same REMOTE_ADDR is limited' );
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
			$this->assertFalse( octk_builtin_limiter( true, str_repeat( 'a', 32 ) ), 'changing a forwarding header changes nothing' );
		} finally {
			wp_using_ext_object_cache( (bool) $using ); // null (never set) must restore as false
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
			delete_option( 'octk_rate_limit' );
			delete_option( 'octk_rate_limit_per_minute' );
			$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		}
	}
}
