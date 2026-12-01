<?php

/**
 * Schema v4, the install default, retention and uninstall for the
 * traffic-sources table (1.4.0).
 */
class OCTK_Sources_Schema_Test extends WP_UnitTestCase {

	public function tear_down() {
		global $wpdb;
		// Migrations run inside a test create TEMPORARY shadow tables.
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . octk_table_links() . ', ' . octk_table_clicks() . ', ' . octk_table_overrides() . ', ' . octk_table_redirects() . ', ' . octk_table_redirect_sources() . ', ' . octk_table_sources() );
		$this->assertTrue( octk_tables_exist() );
		$this->assertTrue( octk_schema_v4_ready( true ) );
		parent::tear_down();
		// ALTER TABLE on a temporary shadow commits mid-migration; put the
		// real version back, committed (see OCTK_Schema_Test::tear_down()).
		update_option( 'octk_schema_version', OCTK_SCHEMA_VERSION, true );
		$wpdb->query( 'COMMIT' );
	}

	/* ---------------- migration 4 ---------------- */

	public function test_schema_version_is_4_and_table_is_ready() {
		$this->assertSame( 4, OCTK_SCHEMA_VERSION );
		$this->assertTrue( octk_schema_v4_ready( true ) );
		$this->assertTrue( OCTK_Reporting::sources_ready() );
	}

	public function test_migration_4_is_idempotent() {
		$this->assertTrue( octk_migration_4() );
		$this->assertTrue( octk_migration_4() );
	}

	public function test_upgrade_from_v3_runs_only_migration_4() {
		update_option( 'octk_schema_version', 3, true );
		$ran    = array();
		$record = static function ( array $migrations ) use ( &$ran ): array {
			foreach ( $migrations as $version => $callback ) {
				$migrations[ $version ] = static function () use ( $version, $callback, &$ran ) {
					$ran[] = $version;
					return call_user_func( $callback );
				};
			}
			return $migrations;
		};
		add_filter( 'octk_migrations', $record );
		try {
			octk_migrate();
		} finally {
			remove_filter( 'octk_migrations', $record );
		}
		$this->assertSame( array( 4 ), $ran );
		$this->assertSame( 4, (int) get_option( 'octk_schema_version' ) );
	}

	public function test_failed_migration_4_keeps_v3_and_retries() {
		update_option( 'octk_schema_version', 3, true );
		$failing = static function ( array $migrations ): array {
			$migrations[4] = static fn (): bool => false;
			return $migrations;
		};
		add_filter( 'octk_migrations', $failing );
		try {
			octk_migrate();
		} finally {
			remove_filter( 'octk_migrations', $failing );
		}
		$this->assertSame( 3, (int) get_option( 'octk_schema_version' ), 'a failed migration is not recorded' );
		$this->assertTrue( OCTK_Reporting::schema_ready(), 'existing reports keep working' );

		octk_migrate();
		$this->assertSame( 4, (int) get_option( 'octk_schema_version' ), 'the next load retries and completes' );
	}

	public function test_missing_sources_table_only_gates_the_source_view() {
		global $wpdb;
		$sources = octk_table_sources();
		$this->assertNotFalse( $wpdb->query( "RENAME TABLE {$sources} TO {$sources}_hidden" ) );
		try {
			$this->assertFalse( octk_schema_v4_ready( true ) );
			$this->assertFalse( OCTK_Reporting::sources_ready() );
			$this->assertTrue( OCTK_Reporting::schema_ready(), 'click report and default exports stay available' );

			// Half-run retry: the migration rebuilds just the missing table.
			$this->assertTrue( octk_migration_4() );
			$this->assertTrue( octk_schema_v4_ready( true ) );
		} finally {
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$sources}" );
			$wpdb->query( "RENAME TABLE {$sources}_hidden TO {$sources}" );
		}
		$this->assertTrue( octk_schema_v4_ready( true ) );
	}

	/* ---------------- install default ---------------- */

	public function test_default_mode_rule() {
		$this->assertSame( 'landing', octk_sources_default_mode( false, false ), 'fresh install' );
		$this->assertSame( 'off', octk_sources_default_mode( true, false ), 'upgrade' );
		$this->assertSame( 'off', octk_sources_default_mode( false, true ), 'markers gone, tables present' );
		$this->assertSame( 'off', octk_sources_default_mode( true, true ) );
	}

	public function test_existing_install_defaults_to_off() {
		delete_option( 'octk_sources_mode' );
		$this->assertNotFalse( get_option( 'octk_schema_version', false ) );

		$this->assertTrue( octk_sources_default_decide() );
		$this->assertSame( 'off', get_option( 'octk_sources_mode' ) );
	}

	public function test_legacy_install_awaiting_adoption_defaults_to_off() {
		delete_option( 'octk_sources_mode' );
		delete_option( 'octk_schema_version' );
		update_option( 'flhct_schema_version', 2 );

		$this->assertTrue( octk_sources_default_decide() );
		$this->assertSame( 'off', get_option( 'octk_sources_mode' ) );
	}

	public function test_markers_missing_but_tables_present_defaults_to_off() {
		// The adoption crash window: both version markers gone, tables there.
		delete_option( 'octk_sources_mode' );
		delete_option( 'octk_schema_version' );
		delete_option( 'flhct_schema_version' );

		$this->assertTrue( octk_sources_default_decide() );
		$this->assertSame( 'off', get_option( 'octk_sources_mode' ) );
	}

	public function test_fresh_install_defaults_to_landing_and_is_decided_once() {
		global $wpdb;
		$tables = array( octk_table_links(), octk_table_clicks(), octk_table_overrides() );
		foreach ( $tables as $table ) {
			$this->assertNotFalse( $wpdb->query( "RENAME TABLE {$table} TO {$table}_hidden" ) );
		}
		try {
			delete_option( 'octk_sources_mode' );
			delete_option( 'octk_schema_version' );
			delete_option( 'flhct_schema_version' );

			$this->assertTrue( octk_sources_default_decide() );
			$this->assertSame( 'landing', get_option( 'octk_sources_mode' ) );
		} finally {
			foreach ( $tables as $table ) {
				$wpdb->query( "RENAME TABLE {$table}_hidden TO {$table}" );
			}
		}

		// Decided once: now that tables and a marker exist, it does not flip.
		update_option( 'octk_schema_version', OCTK_SCHEMA_VERSION, true );
		$this->assertTrue( octk_sources_default_decide() );
		$this->assertSame( 'landing', get_option( 'octk_sources_mode' ) );

		// RENAME committed the deletes above: restore committed state.
		update_option( 'octk_sources_mode', 'off' );
		$wpdb->query( 'COMMIT' );
	}

	public function test_an_admins_choice_is_never_overwritten() {
		update_option( 'octk_sources_mode', 'visit' );
		$this->assertTrue( octk_sources_default_decide() );
		$this->assertSame( 'visit', get_option( 'octk_sources_mode' ) );
	}

	public function test_schema_does_not_advance_until_the_default_is_persisted() {
		delete_option( 'octk_sources_mode' );
		update_option( 'octk_schema_version', 3, true );
		$garble = static fn() => 'not-what-was-written';
		add_filter( 'option_octk_sources_mode', $garble );
		try {
			octk_migrate();
		} finally {
			remove_filter( 'option_octk_sources_mode', $garble );
		}
		$this->assertSame( 3, (int) get_option( 'octk_schema_version' ) );
	}

	public function test_deciding_the_default_does_not_purge_caches() {
		delete_option( 'octk_sources_mode' );
		$fired = 0;
		$count = static function () use ( &$fired ) {
			$fired++;
		};
		add_action( 'octk_sources_settings_changed', $count );
		octk_sources_default_decide();
		remove_action( 'octk_sources_settings_changed', $count );
		$this->assertSame( 0, $fired );
	}

	/* ---------------- retention ---------------- */

	private function day( string $date, string $tz = 'UTC' ): DateTimeImmutable {
		return new DateTimeImmutable( $date, new DateTimeZone( $tz ) );
	}

	public function test_cutoff_is_start_of_day_with_month_offset_from_the_first() {
		update_option( 'octk_retention_months', 1 );
		$this->assertSame( '2026-02-28', octk_retention_first_day( $this->day( '2026-03-31 17:45:00' ) )->format( 'Y-m-d' ), '31 March minus a month is not 3 March' );
		$this->assertSame( '2026-02-28', octk_retention_first_day( $this->day( '2026-03-29' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2026-11-15', octk_retention_first_day( $this->day( '2026-12-15' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2025-12-31', octk_retention_first_day( $this->day( '2026-01-31' ) )->format( 'Y-m-d' ) );

		update_option( 'octk_retention_months', 24 );
		$this->assertSame( '2026-02-28', octk_retention_first_day( $this->day( '2028-02-29' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2024-12-15 00:00:00', octk_retention_cutoff( $this->day( '2026-12-15 23:59:59' ) ), 'floored to the start of the day' );
	}

	public function test_cutoff_is_the_site_timezone_day_in_utc() {
		update_option( 'octk_retention_months', 1 );
		$this->assertSame( '2026-11-15 05:00:00', octk_retention_cutoff( $this->day( '2026-12-15 10:00:00', 'America/New_York' ) ) );
		// Half-hour zones floor to the hour: keeps a little more, never less.
		$this->assertSame( '2026-11-14 18:00:00', octk_retention_cutoff( $this->day( '2026-12-15 10:00:00', 'Asia/Kolkata' ) ) );
	}

	public function test_report_earliest_day_is_the_retention_first_day() {
		update_option( 'octk_retention_months', 3 );
		$previous = $_GET;
		$_GET     = array( 'range' => 'custom', 'from' => '2001-01-01', 'to' => gmdate( 'Y-m-d' ) );
		try {
			$request = octk_report_request();
		} finally {
			$_GET = $previous;
		}
		$this->assertSame( octk_retention_first_day()->format( 'Y-m-d' ), $request['from'] );
		$this->assertSame( octk_retention_cutoff(), $request['args']['start_utc'], 'the oldest reportable day is never partly pruned (site tz is UTC in tests)' );
	}

	private function seed_buckets( string $table, array $buckets ): void {
		global $wpdb;
		$i = 0;
		foreach ( $buckets as $bucket ) {
			$i++;
			if ( octk_table_sources() === $table ) {
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (link_id, bucket_start_utc, channel, campaign, entry_id, hits) VALUES (%d, %s, 1, '', 0, 1)", 900000 + $i, $bucket ) );
			} else {
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (link_id, bucket_start_utc, hits) VALUES (%d, %s, 1)", 900000 + $i, $bucket ) );
			}
		}
	}

	private function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE link_id > 900000" );
	}

	public function test_retention_prunes_both_tables_with_one_cutoff() {
		update_option( 'octk_retention_months', 24 );
		$old = gmdate( 'Y-m-d 10:00:00', strtotime( '-30 months' ) );
		$new = gmdate( 'Y-m-d 10:00:00', strtotime( '-1 day' ) );
		$this->seed_buckets( octk_table_sources(), array( $old, $new ) );
		$this->seed_buckets( octk_table_clicks(), array( $old, $new ) );

		$this->assertSame( 2, octk_retention_run() );
		$this->assertSame( 1, $this->count_rows( octk_table_sources() ) );
		$this->assertSame( 1, $this->count_rows( octk_table_clicks() ) );
	}

	public function test_retention_keeps_the_whole_oldest_reportable_day() {
		update_option( 'octk_retention_months', 24 );
		$first = octk_retention_first_day();
		$kept  = $first->format( 'Y-m-d 00:00:00' );
		$gone  = $first->modify( '-1 hour' )->format( 'Y-m-d H:00:00' );
		$this->seed_buckets( octk_table_clicks(), array( $kept, $gone ) );

		$this->assertSame( 1, octk_retention_run() );
		$this->assertSame( 1, $this->count_rows( octk_table_clicks() ) );
	}

	public function test_retention_prunes_sources_first_and_hourly_waits_at_the_batch_cap() {
		update_option( 'octk_retention_months', 24 );
		$old = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$old[] = gmdate( 'Y-m-d H:00:00', strtotime( '-30 months' ) + $i * HOUR_IN_SECONDS );
		}
		$this->seed_buckets( octk_table_sources(), $old );
		$this->seed_buckets( octk_table_clicks(), array( $old[0], $old[1] ) );

		// 1 row per delete, 2 deletes per table per run: the sources table
		// cannot be cleared in the first run.
		$this->assertSame( 2, octk_retention_run( 1, 2 ) );
		$this->assertSame( 1, $this->count_rows( octk_table_sources() ) );
		$this->assertSame( 2, $this->count_rows( octk_table_clicks() ), 'base rows wait: attributed clicks never outlive their base count' );

		// Next run: sources clears, then hourly is pruned.
		$this->assertSame( 3, octk_retention_run( 1, 2 ) );
		$this->assertSame( 0, $this->count_rows( octk_table_sources() ) );
		$this->assertSame( 0, $this->count_rows( octk_table_clicks() ) );
	}

	public function test_retention_leaves_hourly_alone_when_the_sources_table_cannot_be_read() {
		global $wpdb;
		update_option( 'octk_retention_months', 24 );
		$old = gmdate( 'Y-m-d 10:00:00', strtotime( '-30 months' ) );
		$this->seed_buckets( octk_table_sources(), array( $old ) );
		$this->seed_buckets( octk_table_clicks(), array( $old ) );

		$probe = 'SELECT link_id, bucket_start_utc, channel, campaign, entry_id, hits FROM';
		$break = static fn( $query ) => 0 === stripos( ltrim( $query ), $probe ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$this->assertSame( 0, octk_retention_run() );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}
		$this->assertSame( 1, $this->count_rows( octk_table_sources() ) );
		$this->assertSame( 1, $this->count_rows( octk_table_clicks() ), 'base rows wait while expired source rows may remain' );

		// Readable again: both are pruned.
		$this->assertSame( 2, octk_retention_run() );
		$this->assertSame( 0, $this->count_rows( octk_table_clicks() ) );
	}

	public function test_retention_prunes_hourly_when_the_sources_table_does_not_exist() {
		global $wpdb;
		update_option( 'octk_retention_months', 24 );
		$old = gmdate( 'Y-m-d 10:00:00', strtotime( '-30 months' ) );
		$this->seed_buckets( octk_table_clicks(), array( $old ) );

		// The table is gone: the probe fails, and the existence check finds nothing.
		$sources = octk_table_sources();
		$rename  = static function ( $query ) use ( $sources ) {
			if ( 0 === stripos( ltrim( $query ), 'SHOW TABLES LIKE' ) && false !== strpos( $query, 'sources' ) ) {
				return "SHOW TABLES LIKE 'octk\\_no\\_such\\_table'";
			}
			return str_replace( $sources, $sources . '_gone', $query );
		};
		add_filter( 'query', $rename );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$this->assertSame( 1, octk_retention_run() );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $rename );
			octk_schema_v4_ready( true );
		}
		$this->assertSame( 0, $this->count_rows( octk_table_clicks() ) );
	}

	/* ---------------- uninstall ---------------- */

	public function test_uninstall_opt_in_drops_the_sources_table_and_options() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		update_option( 'octk_uninstall_delete', '1' );
		update_option( 'octk_sources_mode', 'visit' );
		update_option( 'octk_sources_param', 'src' );
		update_option( 'octk_sources_campaigns', array( 'a' => 'paid' ) );
		octk_counter_bump( 'registration' );
		octk_counter_bump( 'source_write' );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		// The framework turns DROP TABLE into DROP TEMPORARY TABLE inside
		// tests, so the real tables survive; the statement is what is checked.
		add_filter( 'query', $capture );
		try {
			include WP_PLUGIN_DIR . '/hopcount-click-tracking/uninstall.php';
		} finally {
			remove_filter( 'query', $capture );
		}

		$drops = array_filter( $queries, static fn( $q ) => false !== stripos( $q, 'DROP' ) && false !== strpos( $q, octk_table_sources() ) );
		$this->assertCount( 1, $drops );
		foreach ( array( 'octk_sources_mode', 'octk_sources_param', 'octk_sources_campaigns', 'octk_fail_registration', 'octk_fail_source_write', 'octk_schema_version' ) as $option ) {
			wp_cache_delete( $option, 'options' );
			$this->assertFalse( get_option( $option, false ), $option );
		}
	}

	public function test_uninstall_without_opt_in_keeps_everything() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		update_option( 'octk_uninstall_delete', '0' );
		update_option( 'octk_sources_mode', 'visit' );

		include WP_PLUGIN_DIR . '/hopcount-click-tracking/uninstall.php';

		$this->assertSame( 'visit', get_option( 'octk_sources_mode' ) );
		$this->assertTrue( octk_schema_v4_ready( true ) );
	}

	/* ---------------- status ---------------- */

	public function test_status_page_shows_sources_rows_and_counters() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		update_option( 'octk_sources_mode', 'visit' );
		delete_transient( 'octk_status_counts' );
		octk_counters_reset();
		octk_counter_bump( 'registration' );
		add_filter( 'octk_sources_hook', '__return_true' );

		ob_start();
		octk_render_status_page();
		$html = ob_get_clean();
		remove_filter( 'octk_sources_hook', '__return_true' );

		$this->assertStringContainsString( 'Traffic-source schema (v4 objects)', $html );
		$this->assertStringContainsString( 'Whole visit', $html );
		$this->assertStringContainsString( 'Declared: the site provides window.octkSource', $html );
		$this->assertMatchesRegularExpression( '/Link registration failures.*?octk-dot-warn.*?1 since /s', $html );
		$this->assertMatchesRegularExpression( '/Traffic-source write failures.*?octk-dot-ok.*?None recorded/s', $html );
		$this->assertStringContainsString( 'Reset failure counters', $html );
		$this->assertStringContainsString( 'Off (octk_check_origin filter)', $html );
		wp_set_current_user( 0 );
	}
}
