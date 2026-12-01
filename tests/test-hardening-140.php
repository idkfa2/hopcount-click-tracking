<?php

/**
 * 1.4.0 hardening: A1 (failed registration insert), A2 (save_post with one
 * argument), R2 (widget title), R3 (delay-JS exclusion), listener config and
 * the Settings sanitizers.
 */
class OCTK_Hardening_140_Test extends WP_UnitTestCase {

	private $post_id;

	public function set_up() {
		parent::set_up();
		OCTK_Registry::reset_memo();
		update_option( 'octk_enabled', '1' );
		octk_counters_reset();
		$this->post_id = self::factory()->post->create();
	}

	private function dest( string $url ): array {
		return octk_normalize_destination( $url );
	}

	private static function is_batch_insert( string $query ): bool {
		return 0 === stripos( ltrim( $query ), 'INSERT INTO' ) && false !== strpos( $query, octk_table_links() );
	}

	/* ---------------- A1 ---------------- */

	public function test_failed_batch_insert_with_rows_already_present_still_returns_tokens() {
		global $wpdb;
		$dest  = $this->dest( 'https://m1.example/raced' );
		$hash  = bin2hex( octk_identity_hash( 'post', $this->post_id, $dest['url'] ) );
		$theirs = bin2hex( random_bytes( 16 ) );
		$table = octk_table_links();

		// The competing request wins the race: its row lands, ours errors.
		$done    = false;
		$post_id = $this->post_id;
		$break   = static function ( $query ) use ( &$done, $wpdb, $table, $hash, $theirs, $dest, $post_id ) {
			if ( $done || ! self::is_batch_insert( $query ) ) {
				return $query;
			}
			$done = true;
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$table} (public_token, identity_hash, source_type, source_id, source_url, destination_url, destination_host, destination_hash, label, created_at_utc)
				VALUES (UNHEX(%s), UNHEX(%s), 'post', %d, '', %s, %s, UNHEX(%s), NULL, %s)",
				$theirs,
				$hash,
				$post_id,
				$dest['url'],
				$dest['host'],
				hash( 'sha256', $dest['url'] ),
				gmdate( 'Y-m-d H:i:s' )
			) );
			return 'INSERT INTO broken';
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, array( $dest ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}

		$this->assertTrue( $done );
		$this->assertSame( array( $dest['url'] => $theirs ), $tokens, 'the row the other request inserted is reused' );
		$this->assertFalse( OCTK_Registry::take_failure() );
	}

	public function test_failed_batch_insert_with_rows_absent_registers_per_identity() {
		global $wpdb;
		$dests = array( $this->dest( 'https://m1.example/a' ), $this->dest( 'https://m2.example/b' ) );

		$broken = 0;
		$break  = static function ( $query ) use ( &$broken ) {
			if ( 0 === $broken && self::is_batch_insert( $query ) ) {
				$broken++;
				return 'INSERT INTO broken';
			}
			return $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, $dests );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}

		$this->assertSame( 1, $broken );
		$this->assertCount( 2, $tokens, 'the per-identity retry registered both links' );
		$this->assertFalse( OCTK_Registry::take_failure() );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . octk_table_links() . ' WHERE source_id = %d', $this->post_id ) ) );
	}

	public function test_deadlock_on_the_batch_insert_is_retried_once() {
		global $wpdb;
		$attempts = 0;
		$deadlock = static function ( $query ) use ( &$attempts ) {
			if ( ! self::is_batch_insert( $query ) ) {
				return $query;
			}
			$attempts++;
			return 1 === $attempts
				? "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found when trying to get lock; try restarting transaction'"
				: $query;
		};
		add_filter( 'query', $deadlock );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, array( $this->dest( 'https://m1.example/a' ) ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $deadlock );
		}

		$this->assertSame( 2, $attempts, 'one retry of the batch, no per-identity inserts needed' );
		$this->assertCount( 1, $tokens );
		$this->assertFalse( OCTK_Registry::take_failure() );
	}

	private function render_post_content( int $post_id ): string {
		$this->go_to( get_permalink( $post_id ) );
		$output = '';
		while ( have_posts() ) {
			the_post();
			$output = apply_filters( 'the_content', get_the_content() );
		}
		return $output;
	}

	public function test_registration_that_still_fails_is_counted_and_marks_the_page_uncacheable() {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_content' => '<p><a href="https://merchant.example/deal">Buy</a></p>' ) );

		$fired = 0;
		$count = static function () use ( &$fired ) {
			$fired++;
		};
		add_action( 'octk_registration_failed', $count );
		$break = static fn( $query ) => self::is_batch_insert( $query ) ? 'INSERT INTO broken' : $query;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$html = $this->render_post_content( $post_id );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
			remove_action( 'octk_registration_failed', $count );
		}

		$this->assertStringNotContainsString( 'data-octk-token', $html, 'fail-soft: the page still renders, without tokens' );
		$this->assertStringContainsString( 'https://merchant.example/deal', $html );
		$this->assertSame( 1, $fired );
		$this->assertSame( 1, octk_counter_get( 'registration' )['count'], 'visible on the Status screen without WP_DEBUG' );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'page caches are asked not to store the tokenless page' );
	}

	public function test_a_normal_render_is_not_marked_as_failed() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<p><a href="https://merchant.example/ok">Buy</a></p>' ) );
		$fired   = 0;
		$count   = static function () use ( &$fired ) {
			$fired++;
		};
		add_action( 'octk_registration_failed', $count );
		$html = $this->render_post_content( $post_id );
		remove_action( 'octk_registration_failed', $count );

		$this->assertStringContainsString( 'data-octk-token', $html );
		$this->assertSame( 0, $fired );
		$this->assertSame( 0, octk_counter_get( 'registration' )['count'] );
	}

	/* ---------------- A2 ---------------- */

	public function test_save_post_fired_with_only_the_id_does_not_fatal_and_still_clears_labels() {
		global $wpdb;
		$dest          = $this->dest( 'https://m1.example/a' );
		$dest['label'] = 'Old anchor';
		OCTK_Registry::tokens_for( 'post', $this->post_id, array( $dest ) );
		$label_sql = $wpdb->prepare( 'SELECT label FROM ' . octk_table_links() . ' WHERE source_id = %d', $this->post_id );
		$this->assertSame( 'Old anchor', $wpdb->get_var( $label_sql ) );

		// Some plugins fire the hook with one argument.
		do_action( 'save_post', $this->post_id );

		$this->assertNull( $wpdb->get_var( $label_sql ) );
	}

	public function test_save_post_callbacks_accept_one_argument_directly() {
		octk_invalidate_labels_on_save( $this->post_id );
		octk_resolve_on_save_post( $this->post_id );
		octk_resolve_on_save_post( 0 );
		octk_invalidate_labels_on_save( 0 );
		$this->assertTrue( true );
	}

	/* ---------------- R2 ---------------- */

	public function test_widget_title_is_shortened_as_text_not_mid_entity() {
		global $wpdb;
		// 51 letters, then an apostrophe that texturizes to &#8217; right at
		// the old cut point (52 characters of HTML).
		$title   = str_repeat( 'a', 51 ) . "'s remaining words go here";
		$post_id = self::factory()->post->create( array( 'post_title' => $title ) );
		$tokens  = OCTK_Registry::tokens_for( 'post', $post_id, array( $this->dest( 'https://m1.example/a' ) ) );
		$link_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . octk_table_links() . ' WHERE public_token = UNHEX(%s)', array_values( $tokens )[0] ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . octk_table_clicks() . ' (link_id, bucket_start_utc, hits) VALUES (%d, %s, 3)', $link_id, gmdate( 'Y-m-d H:00:00' ) ) );
		foreach ( array_keys( OCTK_DASHBOARD_PERIODS ) as $period ) {
			delete_transient( 'octk_dashboard_widget_' . $period );
		}

		ob_start();
		octk_render_dashboard_widget();
		$html = ob_get_clean();

		$this->assertStringContainsString( str_repeat( 'a', 51 ) . '’…', $html, 'cut after the whole apostrophe' );
		$this->assertStringNotContainsString( '&#8…', $html );
		$this->assertStringNotContainsString( '&amp;#8', $html );
	}

	/* ---------------- R3 ---------------- */

	public function test_scripts_and_their_config_are_excluded_from_delay_js() {
		$exclusions = apply_filters( 'rocket_delay_js_exclusions', array( 'existing' ) );
		$this->assertContains( 'existing', $exclusions );
		$this->assertContains( 'hopcount-click-tracking/js/', $exclusions );
		$this->assertContains( 'octkConfig', $exclusions );
		foreach ( array( 'js/listener.js', 'js/sources.js' ) as $script ) {
			$this->assertStringContainsString( 'hopcount-click-tracking/js/', plugins_url( $script, OCTK_PLUGIN_FILE ), 'the pattern matches the real script URL' );
			$this->assertFileExists( OCTK_PLUGIN_DIR . $script );
		}

		$this->assertSame( array( 'hopcount-click-tracking/js/', 'octkConfig' ), octk_exclude_from_delay_js( null ), 'tolerates a non-array from another filter' );
	}

	/* ---------------- listener config ---------------- */

	private function inline_config( int $post_id ): array {
		$this->go_to( get_permalink( $post_id ) );
		foreach ( array( 'octk-listener', 'octk-sources' ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		octk_enqueue_listener();
		$this->assertTrue( wp_script_is( 'octk-listener', 'enqueued' ) );
		$handle = wp_script_is( 'octk-sources', 'enqueued' ) ? 'octk-sources' : 'octk-listener';
		$data   = wp_scripts()->get_data( $handle, 'before' );
		$this->assertIsArray( $data );
		$js = implode( '', array_filter( $data ) );
		$this->assertSame( 1, preg_match( '/window\.octkConfig = (\{.*\});/s', $js, $m ) );
		return json_decode( $m[1], true );
	}

	public function test_config_off_is_the_endpoint_only() {
		update_option( 'octk_sources_mode', 'off' );
		$config = $this->inline_config( $this->post_id );
		$this->assertSame( array( 'endpoint' ), array_keys( $config ) );
		$this->assertFalse( wp_script_is( 'octk-sources', 'enqueued' ), 'the detection script is not loaded when the feature is off' );
		$this->assertSame( array(), wp_scripts()->registered['octk-listener']->deps );
	}

	public function test_sources_script_loads_before_the_listener_only_when_a_mode_is_on() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->inline_config( $this->post_id );
		$this->assertTrue( wp_script_is( 'octk-sources', 'enqueued' ) );
		$this->assertSame( array( 'octk-sources' ), wp_scripts()->registered['octk-listener']->deps );
		$this->assertStringEndsWith( 'js/sources.js', wp_scripts()->registered['octk-sources']->src );
	}

	public function test_config_carries_mode_param_campaigns_post_and_hook() {
		update_option( 'octk_sources_mode', 'visit' );
		update_option( 'octk_sources_param', 'flhsrc' );
		update_option( 'octk_sources_campaigns', array( 'gads-rp' => 'paid', 'news' => 'email' ) );

		$config = $this->inline_config( $this->post_id );
		$this->assertSame( 'visit', $config['sources'] );
		$this->assertSame( 'flhsrc', $config['param'] );
		$this->assertSame( array( 'gads-rp' => 'paid', 'news' => 'email' ), $config['campaigns'] );
		$this->assertSame( $this->post_id, $config['post'] );
		$this->assertFalse( $config['hook'] );
		$this->assertArrayNotHasKey( 'consent', $config );

		add_filter( 'octk_sources_hook', '__return_true' );
		$category = static fn() => 'marketing';
		add_filter( 'octk_sources_consent_category', $category );
		$config = $this->inline_config( $this->post_id );
		remove_filter( 'octk_sources_hook', '__return_true' );
		remove_filter( 'octk_sources_consent_category', $category );
		$this->assertTrue( $config['hook'] );
		$this->assertSame( 'marketing', $config['consent'] );
	}

	public function test_config_campaigns_is_a_json_object_even_when_empty() {
		update_option( 'octk_sources_mode', 'landing' );
		update_option( 'octk_sources_campaigns', array() );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertStringContainsString( '"campaigns":{}', wp_json_encode( octk_sources_listener_config() ) );
	}

	/* ---------------- settings ---------------- */

	public function test_mode_sanitizer() {
		$this->assertSame( 'landing', octk_sanitize_sources_mode( 'landing' ) );
		$this->assertSame( 'visit', octk_sanitize_sources_mode( 'visit' ) );
		foreach ( array( 'off', '', null, 'everything', array( 'visit' ) ) as $value ) {
			$this->assertSame( 'off', octk_sanitize_sources_mode( $value ) );
		}
		update_option( 'octk_sources_mode', 'nonsense' );
		$this->assertSame( 'off', octk_sources_mode() );
	}

	public function test_param_sanitizer_and_getter() {
		$this->assertSame( 'flhsrc', octk_sanitize_sources_param( ' flhsrc ' ) );
		$this->assertSame( 'utm_campaign', octk_sanitize_sources_param( '' ) );
		$this->assertSame( 'utm_campaign', octk_sanitize_sources_param( 'bad param&x' ) );
		$this->assertSame( 'utm_campaign', octk_sanitize_sources_param( str_repeat( 'a', 41 ) ) );

		update_option( 'octk_sources_param', '<script>' );
		$this->assertSame( 'utm_campaign', octk_sources_param() );
	}

	public function test_campaign_sanitizer_lowercases_validates_and_caps() {
		$out = octk_sanitize_sources_campaigns( "GADS-RP = Paid\nnews_1: email\nplain\nseo, organic search\nbad code = paid\nok = nonsense\n\n" );
		$this->assertSame(
			array(
				'gads-rp' => 'paid',
				'news_1'  => 'email',
				'plain'   => 'paid',
				'seo'     => 'organic_search',
			),
			$out
		);

		$many = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$many[] = "code-{$i}";
		}
		$this->assertCount( OCTK_SOURCES_MAX_CAMPAIGNS, octk_sanitize_sources_campaigns( implode( "\n", $many ) ) );
		$this->assertSame( array(), octk_sanitize_sources_campaigns( str_repeat( 'a', 41 ) ), 'over-long codes are rejected, not shortened' );
	}

	public function test_campaign_sanitizer_is_idempotent_on_array_input() {
		$first = octk_sanitize_sources_campaigns( "a = paid\nb = social" );
		$this->assertSame( $first, octk_sanitize_sources_campaigns( $first ) );
	}

	public function test_campaign_getter_revalidates_a_hand_edited_option() {
		update_option( 'octk_sources_campaigns', array( 'ok' => 'paid', 'BAD CODE' => 'paid', 'x' => 'nonsense', 5 => 'email' ) );
		$this->assertSame( array( 'ok' => 'paid', '5' => 'email' ), octk_sources_campaigns() );
		update_option( 'octk_sources_campaigns', 'not-an-array' );
		$this->assertSame( array(), octk_sources_campaigns() );
	}

	/** Purges fired by $change, with the once-per-request guard reset first. */
	private function purges( callable $change ): int {
		unset( $GLOBALS['wp_actions']['octk_sources_settings_changed'] );
		$change();
		$fired = did_action( 'octk_sources_settings_changed' );
		unset( $GLOBALS['wp_actions']['octk_sources_settings_changed'] );
		return $fired;
	}

	public function test_settings_change_purges_once_per_request() {
		update_option( 'octk_sources_mode', 'landing' );
		$fired = $this->purges( static function () {
			update_option( 'octk_sources_mode', 'visit' );
			update_option( 'octk_sources_param', 'changed' );
			update_option( 'octk_sources_campaigns', array( 'new-code' => 'paid' ) );
		} );
		$this->assertSame( 1, $fired );
	}

	public function test_first_settings_save_after_upgrade_does_not_purge() {
		// An upgraded site: mode off, the other two options never saved.
		update_option( 'octk_sources_mode', 'off' );
		delete_option( 'octk_sources_param' );
		delete_option( 'octk_sources_campaigns' );

		// Saving the Settings screen (say, to change retention) writes every
		// option in the group; core creates the two missing ones.
		$fired = $this->purges( static function () {
			update_option( 'octk_sources_mode', 'off' );
			update_option( 'octk_sources_param', OCTK_SOURCES_PARAM_DEFAULT );
			update_option( 'octk_sources_campaigns', array() );
		} );
		$this->assertSame( 0, $fired );
		$this->assertSame( OCTK_SOURCES_PARAM_DEFAULT, get_option( 'octk_sources_param' ) );
	}

	public function test_param_and_campaign_edits_do_not_purge_while_off() {
		update_option( 'octk_sources_mode', 'off' );
		delete_option( 'octk_sources_param' );
		update_option( 'octk_sources_campaigns', array( 'a' => 'paid' ) );
		$fired = $this->purges( static function () {
			update_option( 'octk_sources_param', 'flhsrc' );                       // created with a non-default value
			update_option( 'octk_sources_campaigns', array( 'b' => 'email' ) );    // changed
		} );
		$this->assertSame( 0, $fired, 'front-end output is the same while the mode is off' );
	}

	public function test_first_save_with_defaults_while_on_does_not_purge_but_real_changes_do() {
		update_option( 'octk_sources_mode', 'landing' ); // a new install's default
		delete_option( 'octk_sources_param' );
		delete_option( 'octk_sources_campaigns' );
		$fired = $this->purges( static function () {
			update_option( 'octk_sources_param', OCTK_SOURCES_PARAM_DEFAULT );
			update_option( 'octk_sources_campaigns', array() );
		} );
		$this->assertSame( 0, $fired );

		$this->assertSame( 1, $this->purges( static fn() => update_option( 'octk_sources_campaigns', array( 'a' => 'paid' ) ) ) );
		$this->assertSame( 1, $this->purges( static fn() => update_option( 'octk_sources_param', 'src' ) ) );
		$this->assertSame( 1, $this->purges( static fn() => update_option( 'octk_sources_mode', 'off' ) ), 'switching off changes the page output' );

		delete_option( 'octk_sources_param' );
		update_option( 'octk_sources_mode', 'visit' );
		$this->assertSame( 1, $this->purges( static fn() => update_option( 'octk_sources_param', 'first-save-non-default' ) ) );
	}

	public function test_config_tells_the_browser_when_a_consent_tool_is_expected() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assertArrayNotHasKey( 'wait', octk_sources_listener_config(), 'no consent tool on this site' );

		add_filter( 'octk_sources_consent_expected', '__return_true' );
		$config = octk_sources_listener_config();
		remove_filter( 'octk_sources_consent_expected', '__return_true' );
		$this->assertTrue( $config['wait'] );
	}

	public function test_config_lists_extra_internal_hosts_only() {
		update_option( 'octk_sources_mode', 'landing' );
		$this->go_to( get_permalink( $this->post_id ) );
		update_option( 'octk_internal_hosts', array() );
		$this->assertArrayNotHasKey( 'hosts', octk_sources_listener_config() );

		update_option( 'octk_internal_hosts', array( 'shop.example.org', 'links.example.org' ) );
		$this->assertSame( array( 'shop.example.org', 'links.example.org' ), octk_sources_listener_config()['hosts'] );
	}

	public function test_failing_database_stops_registration_after_one_retry() {
		global $wpdb;
		$dests = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$dests[] = $this->dest( "https://m{$i}.example/x" );
		}
		$inserts = 0;
		$break   = static function ( $query ) use ( &$inserts ) {
			if ( self::is_batch_insert( $query ) ) {
				$inserts++;
				return 'INSERT INTO broken';
			}
			return $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, $dests );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}
		$this->assertSame( array(), $tokens );
		$this->assertSame( 2, $inserts, 'the batch and one per-link attempt, not one per link' );
		$this->assertTrue( OCTK_Registry::take_failure() );
	}

	public function test_failed_reselect_is_treated_as_a_failure_and_skips_the_retries() {
		global $wpdb;
		$links   = octk_table_links();
		$inserts = 0;
		$break   = static function ( $query ) use ( &$inserts, $links ) {
			if ( self::is_batch_insert( $query ) ) {
				$inserts++;
			}
			if ( 0 === stripos( ltrim( $query ), 'SELECT HEX(identity_hash) AS h, HEX(public_token) AS t, source_type' ) ) {
				return 'SELECT broken FROM';
			}
			return $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, array( $this->dest( 'https://m1.example/a' ), $this->dest( 'https://m2.example/b' ) ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}
		$this->assertSame( array(), $tokens );
		$this->assertSame( 1, $inserts, 'only the batch insert ran' );
		$this->assertTrue( OCTK_Registry::take_failure() );
	}

	public function test_failed_reselect_during_a_token_retry_is_treated_as_a_failure() {
		global $wpdb;
		$batches   = 0;
		$reselects = 0;
		$break     = static function ( $query ) use ( &$batches, &$reselects ) {
			if ( self::is_batch_insert( $query ) && 0 === $batches++ ) {
				return 'SELECT 1'; // The batch "succeeds" but inserts nothing, as on a token clash.
			}
			if ( 0 === stripos( ltrim( $query ), 'SELECT HEX(identity_hash) AS h, HEX(public_token) AS t, source_type' ) && 1 < ++$reselects ) {
				return 'SELECT broken FROM'; // The retry's own check fails.
			}
			return $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$tokens = OCTK_Registry::tokens_for( 'post', $this->post_id, array( $this->dest( 'https://m1.example/a' ), $this->dest( 'https://m2.example/b' ) ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}
		$this->assertSame( array(), $tokens );
		$this->assertSame( 2, $batches, 'the batch and one retry, then it stops' );
		$this->assertTrue( OCTK_Registry::take_failure(), 'the tokenless render is kept out of page caches' );
	}

	public function test_settings_page_shows_the_traffic_sources_section() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		update_option( 'octk_sources_mode', 'landing' );
		update_option( 'octk_sources_campaigns', array( 'gads-rp' => 'paid' ) );

		ob_start();
		octk_render_settings_page();
		$html = ob_get_clean();
		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'Traffic sources', $html );
		$this->assertMatchesRegularExpression( '/name="octk_sources_mode" value="landing"\s+checked/', $html );
		$this->assertStringContainsString( 'gads-rp = paid', $html );
		$this->assertStringContainsString( 'Clear your page cache after changing these', $html );
		$this->assertStringNotContainsString( '—', $html, 'no em dashes in user-facing strings' );
	}

	public function test_privacy_policy_text_follows_the_mode() {
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		}
		$text_for = static function ( string $mode ): string {
			update_option( 'octk_sources_mode', $mode );
			$captured = '';
			$grab     = static function ( $content ) use ( &$captured ) {
				$captured = $content;
				return $content;
			};
			// wp_add_privacy_policy_content() only accepts calls during admin_init.
			global $wp_actions, $wp_current_filter;
			$wp_current_filter[] = 'admin_init';
			set_current_screen( 'dashboard' );
			octk_register_privacy_content();
			array_pop( $wp_current_filter );
			foreach ( WP_Privacy_Policy_Content::get_suggested_policy_text() as $entry ) {
				if ( 'Hopcount Click Tracking' === $entry['plugin_name'] ) {
					$captured = $entry['policy_text'];
				}
			}
			set_current_screen( 'front' );
			return $captured;
		};

		$off = $text_for( 'off' );
		$this->assertStringContainsString( 'hourly totals', $off );
		$this->assertStringNotContainsString( 'referring page', $off );

		$visit = $text_for( 'visit' );
		$this->assertStringContainsString( 'referring page', $visit );
		$this->assertStringContainsString( 'session storage', $visit );
	}
}
