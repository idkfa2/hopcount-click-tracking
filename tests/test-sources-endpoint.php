<?php

/**
 * Traffic-source fields on the click endpoint (1.4.0). The rule every test
 * here also checks: the base click is counted exactly once, whatever the
 * optional fields say.
 */
class OCTK_Sources_Endpoint_Test extends WP_UnitTestCase {

	private $server;
	private $post_id;
	private $token;

	public function set_up() {
		parent::set_up();
		OCTK_Registry::reset_memo();
		update_option( 'octk_enabled', '1' );
		update_option( 'octk_sources_mode', 'visit' );
		update_option( 'octk_sources_param', 'utm_campaign' );
		update_option( 'octk_sources_campaigns', array( 'gads-rp' => 'paid', 'news-1' => 'email' ) );
		octk_counters_reset();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $wp_rest_server );

		$this->post_id = self::factory()->post->create();
		$dest          = octk_normalize_destination( 'https://merchant.example/deal?aff=1' );
		$tokens        = OCTK_Registry::tokens_for( 'post', $this->post_id, array( $dest ) );
		$this->token   = array_values( $tokens )[0];
	}

	private function click( array $fields = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/octk/v1/click' );
		$request->set_body_params( array_merge( array( 'token' => $this->token ), $fields ) );
		return $this->server->dispatch( $request );
	}

	private function base_hits(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(hits), 0) FROM ' . octk_table_clicks() );
	}

	/** @return array<int, array{channel: string, campaign: string, entry_id: int, hits: int}> */
	private function source_rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT channel, campaign, entry_id, hits FROM ' . octk_table_sources() . ' ORDER BY channel, campaign, entry_id' );
		return array_map(
			static fn( $r ) => array(
				'channel'  => octk_channel_slug( (int) $r->channel ),
				'campaign' => $r->campaign,
				'entry_id' => (int) $r->entry_id,
				'hits'     => (int) $r->hits,
			),
			$rows
		);
	}

	private function assert_one_base_click_and( array $expected_sources, array $fields ): void {
		$response = $this->click( $fields );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->base_hits(), 'base click counted exactly once' );
		$this->assertSame( $expected_sources, $this->source_rows() );
	}

	public function test_no_fields_records_base_only() {
		$this->assert_one_base_click_and( array(), array() );
	}

	public function test_listed_campaign_takes_channel_from_server_map() {
		// The browser claims "social"; the server's list says paid.
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'paid', 'campaign' => 'gads-rp', 'entry_id' => $this->post_id, 'hits' => 1 ) ),
			array( 'ch' => 'social', 'cmp' => 'gads-rp', 'entry' => (string) $this->post_id )
		);
	}

	public function test_campaign_code_is_lowercased() {
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'paid', 'campaign' => 'gads-rp', 'entry_id' => 0, 'hits' => 1 ) ),
			array( 'cmp' => 'GADS-RP' )
		);
	}

	public function test_unlisted_campaign_is_dropped_but_valid_channel_kept() {
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'organic_search', 'campaign' => '', 'entry_id' => 0, 'hits' => 1 ) ),
			array( 'ch' => 'organic_search', 'cmp' => 'not-listed' )
		);
	}

	public function test_unlisted_campaign_alone_records_nothing() {
		$this->assert_one_base_click_and( array(), array( 'cmp' => 'not-listed' ) );
	}

	public function test_removed_campaign_code_stops_being_recorded() {
		update_option( 'octk_sources_campaigns', array( 'news-1' => 'email' ) );
		// A page cached before the removal still sends the old code.
		$this->assert_one_base_click_and( array(), array( 'cmp' => 'gads-rp' ) );
	}

	public function test_invalid_channel_is_dropped() {
		foreach ( array( 'bogus', '', '1', 'PAID', array( 'paid' ) ) as $bad ) {
			$this->click( array( 'ch' => $bad ) );
		}
		$this->assertSame( 5, $this->base_hits() );
		$this->assertSame( array(), $this->source_rows() );
	}

	public function test_invalid_campaign_values_never_cost_the_base_click() {
		foreach ( array( str_repeat( 'a', 41 ), "gads-rp'; DROP", 'gads rp', array( 'gads-rp' ) ) as $bad ) {
			$this->assertSame( 200, $this->click( array( 'cmp' => $bad ) )->get_status() );
		}
		$this->assertSame( 4, $this->base_hits() );
		$this->assertSame( array(), $this->source_rows() );
	}

	public function test_same_source_increments_one_row() {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->click( array( 'ch' => 'paid', 'entry' => (string) $this->post_id ) );
		}
		$this->assertSame( 3, $this->base_hits() );
		$this->assertSame(
			array( array( 'channel' => 'paid', 'campaign' => '', 'entry_id' => $this->post_id, 'hits' => 3 ) ),
			$this->source_rows()
		);
	}

	public function test_off_ignores_every_field() {
		update_option( 'octk_sources_mode', 'off' );
		$this->assert_one_base_click_and( array(), array( 'ch' => 'paid', 'cmp' => 'gads-rp', 'entry' => (string) $this->post_id ) );
	}

	public function test_missing_mode_option_is_off() {
		delete_option( 'octk_sources_mode' );
		$this->assertSame( 'off', octk_sources_mode() );
		$this->assert_one_base_click_and( array(), array( 'ch' => 'paid' ) );
	}

	/* ---------------- whole visit: entry validation ---------------- */

	public function test_visit_mode_keeps_a_published_entry_on_another_page() {
		$entry = self::factory()->post->create();
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'paid', 'campaign' => '', 'entry_id' => $entry, 'hits' => 1 ) ),
			array( 'ch' => 'paid', 'entry' => (string) $entry )
		);
	}

	public function test_visit_mode_entry_must_be_published_and_public() {
		register_post_type( 'octk_hidden', array( 'public' => false ) );
		$bad = array(
			'draft'      => self::factory()->post->create( array( 'post_status' => 'draft' ) ),
			'private'    => self::factory()->post->create( array( 'post_status' => 'private' ) ),
			'non-public' => self::factory()->post->create( array( 'post_type' => 'octk_hidden', 'post_status' => 'publish' ) ),
			'missing'    => 99999999,
			'text'       => 'abc',
			'negative'   => '-5',
			'huge'       => str_repeat( '9', 30 ),
		);
		foreach ( $bad as $entry ) {
			$this->assertSame( 200, $this->click( array( 'ch' => 'paid', 'entry' => (string) $entry ) )->get_status() );
		}
		unregister_post_type( 'octk_hidden' );

		$this->assertSame( count( $bad ), $this->base_hits() );
		$this->assertSame(
			array( array( 'channel' => 'paid', 'campaign' => '', 'entry_id' => 0, 'hits' => count( $bad ) ) ),
			$this->source_rows(),
			'every invalid entry is stored as 0 (unknown), the channel is kept'
		);
	}

	/* ---------------- landing page only ---------------- */

	public function test_landing_mode_entry_equal_to_the_links_page_is_kept() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'paid', 'campaign' => 'gads-rp', 'entry_id' => $this->post_id, 'hits' => 1 ) ),
			array( 'cmp' => 'gads-rp', 'entry' => (string) $this->post_id )
		);
	}

	public function test_landing_mode_missing_entry_means_the_links_page() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->assert_one_base_click_and(
			array( array( 'channel' => 'email', 'campaign' => '', 'entry_id' => $this->post_id, 'hits' => 1 ) ),
			array( 'ch' => 'email' )
		);
	}

	public function test_landing_mode_drops_a_source_carried_from_another_page() {
		// A page cached in whole-visit mode sends a carried source after the
		// site was switched to landing-only: it must not count as a landing.
		update_option( 'octk_sources_mode', 'landing' );
		$other = self::factory()->post->create();
		$this->assert_one_base_click_and( array(), array( 'ch' => 'paid', 'cmp' => 'gads-rp', 'entry' => (string) $other ) );
	}

	public function test_landing_mode_drops_a_malformed_entry() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->assert_one_base_click_and( array(), array( 'ch' => 'paid', 'entry' => 'abc' ) );
	}

	/* ---------------- failures ---------------- */

	public function test_source_write_failure_keeps_the_click_and_is_counted() {
		$break = static function ( $query ) {
			return ( false !== strpos( $query, 'octk_clicks_sources' ) && 0 === stripos( ltrim( $query ), 'INSERT' ) ) ? 'INSERT INTO broken' : $query;
		};
		add_filter( 'query', $break );
		try {
			$response = $this->click( array( 'ch' => 'paid' ) );
		} finally {
			remove_filter( 'query', $break );
		}

		$this->assertSame( 200, $response->get_status(), 'the visitor-facing answer is still success' );
		$this->assertSame( array( 'recorded' => true ), $response->get_data() );
		$this->assertSame( 1, $this->base_hits() );
		$this->assertSame( array(), $this->source_rows() );
		$this->assertSame( 1, octk_counter_get( 'source_write' )['count'] );
	}

	public function test_missing_sources_table_keeps_the_click_and_is_counted() {
		$missing = static function ( $query ) {
			return str_replace( 'octk_clicks_sources', 'octk_clicks_sources_gone', $query );
		};
		add_filter( 'query', $missing );
		try {
			$response = $this->click( array( 'ch' => 'paid' ) );
		} finally {
			remove_filter( 'query', $missing );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->base_hits() );
		$this->assertSame( 1, octk_counter_get( 'source_write' )['count'] );
	}

	public function test_a_lagging_schema_version_option_does_not_block_source_writes() {
		// The cached option can lag the database (a lost write to the shared
		// options cache at upgrade time). The table decides, not the option.
		update_option( 'octk_schema_version', 3, true );
		try {
			$this->assertSame( 200, $this->click( array( 'ch' => 'paid' ) )->get_status() );
		} finally {
			update_option( 'octk_schema_version', OCTK_SCHEMA_VERSION, true );
		}
		$this->assertSame( 1, $this->base_hits() );
		$this->assertCount( 1, $this->source_rows() );
		$this->assertSame( 0, octk_counter_get( 'source_write' )['count'] );
	}

	public function test_new_source_row_is_not_inserted_with_a_locking_count() {
		// INSERT ... SELECT (COUNT ...) takes shared next-key locks on the
		// range it counts; two clicks inserting into it then deadlock. The
		// cap check must be a plain read in its own statement.
		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, 'octk_clicks_sources' ) ) {
				$queries[] = preg_replace( '/\s+/', ' ', trim( $query ) );
			}
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$this->click( array( 'ch' => 'paid' ) );
		} finally {
			remove_filter( 'query', $capture );
		}
		$this->assertCount( 1, $this->source_rows() );
		$inserts = array_values( array_filter( $queries, static fn( $q ) => 0 === stripos( $q, 'INSERT' ) ) );
		$this->assertCount( 1, $inserts );
		$this->assertStringNotContainsStringIgnoringCase( 'SELECT', $inserts[0] );
		$this->assertStringContainsStringIgnoringCase( 'VALUES', $inserts[0] );
	}

	public function test_failure_counter_is_read_past_a_stale_options_cache() {
		// Another request's copy of "this option does not exist" (or of an
		// older value) written back to the shared cache must not hide
		// failures on the Status screen.
		octk_counter_bump( 'source_write' );
		wp_cache_set( 'notoptions', array( 'octk_fail_source_write' => true ), 'options' );
		octk_counter_bump( 'source_write' );
		$this->assertSame( 2, octk_counter_get( 'source_write' )['count'] );

		wp_cache_set( 'octk_fail_source_write', '1:1:1', 'options' );
		octk_counter_bump( 'source_write' );
		$this->assertSame( 3, octk_counter_get( 'source_write' )['count'] );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'octk_fail_source_write', 'options' );
	}

	public function test_source_rows_per_link_hour_are_capped() {
		global $wpdb;
		// Forged requests rotating the entry page: each is a new row, up to
		// the cap. The base click is always counted.
		$link_id = (int) $wpdb->get_var( 'SELECT id FROM ' . octk_table_links() . ' ORDER BY id DESC LIMIT 1' );
		$bucket  = octk_bucket_for( time() );
		for ( $i = 1; $i <= OCTK_SOURCES_MAX_ROWS_PER_LINK_HOUR; $i++ ) {
			$this->assertTrue( octk_record_source( $link_id, $bucket, array( 'channel' => 1, 'campaign' => '', 'entry_id' => 1000 + $i ) ) );
		}
		$count = static fn() => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . octk_table_sources() );
		$this->assertSame( OCTK_SOURCES_MAX_ROWS_PER_LINK_HOUR, $count() );

		// One more combination: not stored, not an error, click still counted.
		$this->assertSame( 200, $this->click( array( 'ch' => 'email' ) )->get_status() );
		$this->assertSame( OCTK_SOURCES_MAX_ROWS_PER_LINK_HOUR, $count() );
		$this->assertSame( 1, $this->base_hits() );
		$this->assertSame( 0, octk_counter_get( 'source_write' )['count'], 'a full hour is not a failure' );

		// Combinations already there still count.
		$this->assertTrue( octk_record_source( $link_id, $bucket, array( 'channel' => 1, 'campaign' => '', 'entry_id' => 1001 ) ) );
		$this->assertSame( 2, (int) $wpdb->get_var( 'SELECT hits FROM ' . octk_table_sources() . ' WHERE entry_id = 1001' ) );

		// Another hour, or another link, has its own allowance.
		$this->assertTrue( octk_record_source( $link_id, '2026-01-01 00:00:00', array( 'channel' => 1, 'campaign' => '', 'entry_id' => 0 ) ) );
		$this->assertTrue( octk_record_source( $link_id + 1000, $bucket, array( 'channel' => 1, 'campaign' => '', 'entry_id' => 0 ) ) );
	}

	public function test_base_and_source_share_one_bucket() {
		global $wpdb;
		$this->click( array( 'ch' => 'paid' ) );
		$base   = $wpdb->get_var( 'SELECT bucket_start_utc FROM ' . octk_table_clicks() );
		$source = $wpdb->get_var( 'SELECT bucket_start_utc FROM ' . octk_table_sources() );
		$this->assertSame( $base, $source );
	}

	public function test_rejected_requests_write_no_source_row() {
		update_option( 'octk_enabled', '0' );
		$this->assertSame( 403, $this->click( array( 'ch' => 'paid' ) )->get_status() );
		$this->assertSame( array(), $this->source_rows() );
	}

	/* ---------------- failure counters ---------------- */

	public function test_counter_counts_and_keeps_first_and_last_times() {
		$this->assertSame( array( 'count' => 0, 'first' => 0, 'last' => 0 ), octk_counter_get( 'registration' ) );

		octk_counter_bump( 'registration' );
		$one = octk_counter_get( 'registration' );
		$this->assertSame( 1, $one['count'] );
		$this->assertGreaterThan( 0, $one['first'] );

		octk_counter_bump( 'registration' );
		octk_counter_bump( 'registration' );
		$three = octk_counter_get( 'registration' );
		$this->assertSame( 3, $three['count'] );
		$this->assertSame( $one['first'], $three['first'], 'first failure time is kept' );
		$this->assertGreaterThanOrEqual( $one['last'], $three['last'] );

		$this->assertSame( 0, octk_counter_get( 'source_write' )['count'], 'counters are independent' );
	}

	public function test_counter_increment_is_one_sql_statement_and_not_autoloaded() {
		global $wpdb;
		octk_counter_bump( 'registration' ); // creates the row

		// An increment made behind WordPress's back (another request) must
		// not be lost: the bump adds to what is in the table, not to a value
		// read earlier.
		get_option( 'octk_fail_registration' ); // prime the cache with "1"
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = '41:5:5' WHERE option_name = 'octk_fail_registration'" );
		octk_counter_bump( 'registration' );

		$this->assertSame( 42, octk_counter_get( 'registration' )['count'] );
		$this->assertSame( 5, octk_counter_get( 'registration' )['first'] );
		$this->assertContains(
			$wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'octk_fail_registration'" ),
			array( 'no', 'off' )
		);
		$this->assertArrayNotHasKey( 'octk_fail_registration', wp_load_alloptions() );
	}

	public function test_counter_ignores_unknown_names_and_resets() {
		octk_counter_bump( 'nonsense' );
		$this->assertFalse( get_option( 'octk_fail_nonsense' ) );

		octk_counter_bump( 'source_write' );
		octk_counters_reset();
		$this->assertSame( 0, octk_counter_get( 'source_write' )['count'] );
	}
}
