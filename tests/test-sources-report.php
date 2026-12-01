<?php

/**
 * Traffic-source view and CSV (1.4.0), plus the report-link encoding fix (R1).
 */
class OCTK_Sources_Report_Test extends WP_UnitTestCase {

	private $post_a;
	private $post_b;
	private $entry;

	const H1 = '2026-08-02 10:00:00';
	const H2 = '2026-08-02 11:00:00';
	const H3 = '2026-08-03 09:00:00';

	public function set_up() {
		parent::set_up();
		OCTK_Registry::reset_memo();
		delete_transient( 'octk_status_counts' );
		update_option( 'octk_enabled', '1' );
		update_option( 'octk_sources_mode', 'visit' );
		$this->post_a = self::factory()->post->create( array( 'post_title' => 'Widget deep dive' ) );
		$this->post_b = self::factory()->post->create( array( 'post_title' => 'Magnesium guide' ) );
		$this->entry  = self::factory()->post->create( array( 'post_title' => 'Fish oil & you' ) );
	}

	/** Register a link and return its id. */
	private function link( int $post_id, string $url ): int {
		global $wpdb;
		$tokens = OCTK_Registry::tokens_for( 'post', $post_id, array( octk_normalize_destination( $url ) ) );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . octk_table_links() . ' WHERE public_token = UNHEX(%s)', array_values( $tokens )[0] ) );
	}

	private function base( int $link_id, string $bucket, int $hits ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . octk_table_clicks() . ' (link_id, bucket_start_utc, hits) VALUES (%d, %s, %d)', $link_id, $bucket, $hits ) );
	}

	private function attributed( int $link_id, string $bucket, string $channel, string $campaign, int $entry, int $hits ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . octk_table_sources() . ' (link_id, bucket_start_utc, channel, campaign, entry_id, hits) VALUES (%d, %s, %d, %s, %d, %d)', $link_id, $bucket, OCTK_CHANNELS[ $channel ], $campaign, $entry, $hits ) );
	}

	private function args( array $overrides = array() ): array {
		return array_merge(
			array(
				'start_utc' => '2026-08-01 00:00:00',
				'end_utc'   => '2026-08-08 00:00:00',
				'group'     => 'source',
				'channel'   => '',
				'campaign'  => '',
				'orderby'   => 'clicks',
				'order'     => 'desc',
				'per_page'  => 100,
				'page'      => 1,
			),
			$overrides
		);
	}

	/** Rows as "host|channel|campaign|entry|clicks" strings, in result order. */
	private function rows( array $args ): array {
		$rows = OCTK_Reporting::source_rows( $args, 1000, 0 );
		$this->assertIsArray( $rows );
		return array_map(
			static fn( $r ) => implode( '|', array( $r->destination_host, octk_channel_slug( (int) $r->channel ), $r->campaign, (int) $r->entry_id, (int) $r->clicks ) ),
			$rows
		);
	}

	private function seed_standard(): array {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$m2 = $this->link( $this->post_b, 'https://m2.example/b' );
		$m3 = $this->link( $this->post_b, 'https://m3.example/c' );

		// m1: 10 base clicks; 4 paid (campaign, entry), 2 paid generic, 1 organic.
		$this->base( $m1, self::H1, 10 );
		$this->attributed( $m1, self::H1, 'paid', 'gads-rp', $this->entry, 4 );
		$this->attributed( $m1, self::H1, 'paid', '', $this->post_a, 2 );
		$this->attributed( $m1, self::H1, 'organic_search', '', $this->post_a, 1 );
		// m2: fully attributed.
		$this->base( $m2, self::H1, 3 );
		$this->attributed( $m2, self::H1, 'email', 'news-1', 0, 3 );
		// m3: clicks from before the upgrade, no source rows at all.
		$this->base( $m3, self::H1, 5 );

		return array( $m1, $m2, $m3 );
	}

	/* ---------------- rows ---------------- */

	public function test_row_grain_and_unattributed_rows() {
		$this->seed_standard();

		$this->assertSame(
			array(
				'm3.example|unattributed||0|5',
				'm1.example|paid|gads-rp|' . $this->entry . '|4',
				'm1.example|unattributed||0|3',
				'm2.example|email|news-1|0|3',
				'm1.example|paid||' . $this->post_a . '|2',
				'm1.example|organic_search||' . $this->post_a . '|1',
			),
			$this->rows( $this->args() )
		);
	}

	public function test_attributed_plus_unattributed_equals_base_per_link_and_in_total() {
		$this->seed_standard();
		$args = $this->args();

		$by_host = array();
		foreach ( OCTK_Reporting::source_rows( $args, 1000, 0 ) as $row ) {
			$by_host[ $row->destination_host ] = ( $by_host[ $row->destination_host ] ?? 0 ) + (int) $row->clicks;
		}
		$this->assertSame( array( 'm3.example' => 5, 'm1.example' => 10, 'm2.example' => 3 ), $by_host );

		$totals = OCTK_Reporting::source_totals( $args );
		$this->assertSame( 10, $totals->attributed );
		$this->assertSame( 8, $totals->unattributed );
		$this->assertSame( 18, OCTK_Reporting::summary( $args )->clicks, 'the base total, from its own query, agrees' );
	}

	public function test_rows_carry_no_internal_ids() {
		$this->seed_standard();
		foreach ( OCTK_Reporting::source_rows( $this->args(), 1000, 0 ) as $row ) {
			foreach ( array( 'id', 'link_id', 'public_token', 'identity_hash', 'destination_hash' ) as $forbidden ) {
				$this->assertObjectNotHasProperty( $forbidden, $row );
			}
		}
	}

	public function test_unattributed_is_floored_at_zero_per_hour() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		// Hour 1: more attributed than base (should never happen; a prune that
		// stopped half-way could do it). Hour 2: 2 unattributed.
		$this->base( $m1, self::H1, 2 );
		$this->attributed( $m1, self::H1, 'paid', '', 0, 5 );
		$this->base( $m1, self::H2, 3 );
		$this->attributed( $m1, self::H2, 'paid', '', 0, 1 );

		$this->assertSame(
			array( 'm1.example|paid||0|6', 'm1.example|unattributed||0|2' ),
			$this->rows( $this->args() ),
			'hour 1 contributes 0, not -3'
		);
		$this->assertSame( 2, OCTK_Reporting::source_totals( $this->args() )->unattributed );
	}

	public function test_fully_attributed_link_has_no_unattributed_row() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$this->base( $m1, self::H1, 4 );
		$this->attributed( $m1, self::H1, 'social', '', 0, 4 );
		$this->assertSame( array( 'm1.example|social||0|4' ), $this->rows( $this->args() ) );
	}

	public function test_unattributed_last_activity_is_the_last_hour_with_an_unattributed_click() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$this->base( $m1, self::H1, 5 );
		$this->attributed( $m1, self::H1, 'paid', '', 0, 5 );   // none unattributed
		$this->base( $m1, self::H2, 3 );
		$this->attributed( $m1, self::H2, 'paid', '', 0, 1 );   // 2 unattributed
		$this->base( $m1, self::H3, 2 );
		$this->attributed( $m1, self::H3, 'paid', '', 0, 2 );   // none unattributed, later

		$rows = OCTK_Reporting::source_rows( $this->args( array( 'channel' => 'unattributed' ) ), 10, 0 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 2, (int) $rows[0]->clicks );
		$this->assertSame( self::H2, $rows[0]->last_bucket );

		$paid = OCTK_Reporting::source_rows( $this->args( array( 'channel' => 'paid' ) ), 10, 0 );
		$this->assertSame( self::H3, $paid[0]->last_bucket );
	}

	public function test_date_range_applies_to_both_tables() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$this->base( $m1, self::H1, 4 );
		$this->attributed( $m1, self::H1, 'paid', '', 0, 1 );
		$this->base( $m1, '2026-08-08 00:00:00', 9 );            // outside the half-open range
		$this->attributed( $m1, '2026-08-08 00:00:00', 'paid', '', 0, 9 );

		$this->assertSame( array( 'm1.example|unattributed||0|3', 'm1.example|paid||0|1' ), $this->rows( $this->args() ) );
	}

	/* ---------------- filters ---------------- */

	public function test_channel_filter_shows_only_that_channel() {
		$this->seed_standard();
		$this->assertSame(
			array( 'm1.example|paid|gads-rp|' . $this->entry . '|4', 'm1.example|paid||' . $this->post_a . '|2' ),
			$this->rows( $this->args( array( 'channel' => 'paid' ) ) )
		);
		$totals = OCTK_Reporting::source_totals( $this->args( array( 'channel' => 'paid' ) ) );
		$this->assertSame( 6, $totals->attributed );
		$this->assertSame( 0, $totals->unattributed );
	}

	public function test_unattributed_filter_is_computed_from_all_attributed_clicks() {
		$this->seed_standard();
		$this->assertSame(
			array( 'm3.example|unattributed||0|5', 'm1.example|unattributed||0|3' ),
			$this->rows( $this->args( array( 'channel' => 'unattributed' ) ) )
		);
	}

	public function test_campaign_filter_and_removed_codes_stay_filterable() {
		$this->seed_standard();
		// The settings list no longer has gads-rp: rows and the filter keep it.
		update_option( 'octk_sources_campaigns', array( 'news-1' => 'email' ) );

		$this->assertSame(
			array( 'm1.example|paid|gads-rp|' . $this->entry . '|4' ),
			$this->rows( $this->args( array( 'campaign' => 'gads-rp' ) ) )
		);
		$this->assertSame( array( 'gads-rp', 'news-1' ), OCTK_Reporting::source_campaigns( '2026-08-01 00:00:00', '2026-08-08 00:00:00' ) );
		$this->assertSame( array(), OCTK_Reporting::source_campaigns( '2026-09-01 00:00:00', '2026-09-08 00:00:00' ), 'only codes with clicks in the range' );
	}

	public function test_campaign_with_unattributed_is_empty_not_an_error() {
		$this->seed_standard();
		$args = $this->args( array( 'channel' => 'unattributed', 'campaign' => 'gads-rp' ) );
		$this->assertSame( array(), OCTK_Reporting::source_rows( $args, 10, 0 ) );
		$this->assertSame( 0, OCTK_Reporting::query_source_rows( $args )->total );
	}

	public function test_link_filters_apply_to_both_halves() {
		$this->seed_standard();

		$this->assertSame(
			array( 'm1.example|paid|gads-rp|' . $this->entry . '|4', 'm1.example|unattributed||0|3', 'm1.example|paid||' . $this->post_a . '|2', 'm1.example|organic_search||' . $this->post_a . '|1' ),
			$this->rows( $this->args( array( 'host' => 'm1.example' ) ) )
		);
		$this->assertSame(
			array( 'm3.example|unattributed||0|5', 'm2.example|email|news-1|0|3' ),
			$this->rows( $this->args( array( 'source_ids' => array( $this->post_b ) ) ) )
		);
		$this->assertSame(
			array( 'm3.example|unattributed||0|5', 'm2.example|email|news-1|0|3' ),
			$this->rows( $this->args( array( 'all_search' => 'magnesium' ) ) ),
			'all-mode search (title join) works on the source view'
		);
		$this->assertSame(
			array( 'm3.example|unattributed||0|5' ),
			$this->rows( $this->args( array( 'destination_search' => 'm3.example/c' ) ) )
		);
		$totals = OCTK_Reporting::source_totals( $this->args( array( 'host' => 'm1.example' ) ) );
		$this->assertSame( array( 7, 3 ), array( $totals->attributed, $totals->unattributed ) );
	}

	/* ---------------- order and paging ---------------- */

	public function test_tied_rows_page_in_a_stable_disjoint_order() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$m2 = $this->link( $this->post_b, 'https://m2.example/b' );
		foreach ( array( $m1, $m2 ) as $id ) {
			$this->base( $id, self::H1, 9 );
			$this->attributed( $id, self::H1, 'paid', 'b-code', 0, 3 );
			$this->attributed( $id, self::H1, 'paid', 'a-code', 0, 3 );
			$this->attributed( $id, self::H1, 'email', '', $this->entry, 3 );
		}
		$args = $this->args();
		$all  = $this->rows( $args );
		$this->assertCount( 6, $all );
		$this->assertSame( $all, array_values( array_unique( $all ) ) );

		$paged = array();
		for ( $offset = 0; $offset < 6; $offset += 2 ) {
			foreach ( OCTK_Reporting::export_rows( $args, 2, $offset ) as $r ) {
				$paged[] = implode( '|', array( $r->destination_host, octk_channel_slug( (int) $r->channel ), $r->campaign, (int) $r->entry_id, (int) $r->clicks ) );
			}
		}
		$this->assertSame( $all, $paged, 'batches of 2 reproduce the full order with no repeats or gaps' );
		// Ties broken by link, then channel, campaign, entry.
		$this->assertSame(
			array( 'm1.example|paid|a-code|0|3', 'm1.example|paid|b-code|0|3', 'm1.example|email||' . $this->entry . '|3' ),
			array_slice( $all, 0, 3 )
		);
	}

	public function test_query_source_rows_paginates_and_counts() {
		$this->seed_standard();
		$page_1 = OCTK_Reporting::query_source_rows( $this->args( array( 'per_page' => 25 ) ) );
		$this->assertSame( 6, $page_1->total );
		$this->assertCount( 6, $page_1->rows );

		$asc = $this->rows( $this->args( array( 'order' => 'asc' ) ) );
		$this->assertSame( 'm1.example|organic_search||' . $this->post_a . '|1', $asc[0] );
		$recent = $this->rows( $this->args( array( 'orderby' => 'last_activity' ) ) );
		$this->assertCount( 6, $recent );
	}

	/* ---------------- request parsing ---------------- */

	private function request_for( array $get ): array {
		$previous = $_GET;
		$_GET     = wp_slash( $get );
		try {
			return octk_report_request();
		} finally {
			$_GET = $previous;
		}
	}

	public function test_request_accepts_group_source_and_validates_its_filters() {
		$request = $this->request_for( array( 'group' => 'source', 'channel' => 'paid', 'campaign' => 'GADS-RP' ) );
		$this->assertSame( 'source', $request['group'] );
		$this->assertSame( 'source', $request['args']['group'] );
		$this->assertSame( 'paid', $request['args']['channel'] );
		$this->assertSame( 'gads-rp', $request['args']['campaign'] );

		$request = $this->request_for( array( 'group' => 'source', 'channel' => 'unattributed' ) );
		$this->assertSame( 'unattributed', $request['channel'] );

		$request = $this->request_for( array( 'group' => 'source', 'channel' => 'bogus', 'campaign' => "x' OR 1=1" ) );
		$this->assertSame( '', $request['args']['channel'] );
		$this->assertSame( '', $request['args']['campaign'] );
	}

	public function test_other_groupings_are_unchanged_and_ignore_source_filters() {
		$this->assertSame( 'link', $this->request_for( array() )['group'] );
		$this->assertSame( 'link', $this->request_for( array( 'group' => 'nonsense' ) )['group'] );
		$request = $this->request_for( array( 'group' => 'page', 'channel' => 'paid', 'campaign' => 'gads-rp' ) );
		$this->assertSame( 'page', $request['group'] );
		$this->assertSame( '', $request['args']['channel'] );
		$this->assertSame( '', $request['args']['campaign'] );
	}

	/* ---------------- CSV ---------------- */

	private function stream( array $args ): string {
		ob_start();
		octk_export_csv_stream( $args );
		return ob_get_clean();
	}

	private function csv( string $output ): array {
		$output = preg_replace( '/^\xEF\xBB\xBF/', '', $output );
		return array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), array_filter( explode( "\n", $output ), 'strlen' ) );
	}

	public function test_source_csv_header_rows_and_filename() {
		$this->seed_standard();
		$rows = $this->csv( $this->stream( $this->args() ) );

		$this->assertSame(
			array( 'clicked_on_post_id', 'clicked_on_title', 'clicked_on_url', 'destination_host', 'destination_url', 'label', 'channel', 'campaign', 'entry_post_id', 'entry_title', 'entry_url', 'clicks', 'last_activity_utc', 'last_activity_site_tz' ),
			$rows[0]
		);
		$this->assertCount( 7, $rows );

		// Unattributed row: channel named, campaign and entry blank.
		$this->assertSame(
			array( (string) $this->post_b, 'Magnesium guide', get_permalink( $this->post_b ), 'm3.example', 'https://m3.example/c', '', 'unattributed', '', '', '', '', '5', self::H1, self::H1 ),
			$rows[1]
		);
		// Attributed row with an entry page: title decoded for CSV.
		$this->assertSame(
			array( (string) $this->post_a, 'Widget deep dive', get_permalink( $this->post_a ), 'm1.example', 'https://m1.example/a', '', 'paid', 'gads-rp', (string) $this->entry, 'Fish oil & you', get_permalink( $this->entry ), '4', self::H1, self::H1 ),
			$rows[2]
		);
		// Attributed row with an unknown entry: 0, no title.
		$this->assertSame( array( 'email', 'news-1', '0', '', '' ), array_slice( $rows[4], 6, 5 ) );

		$this->assertSame( 'clicks-by-source_2026-08-01_2026-08-07.csv', octk_export_filename( array( 'group' => 'source', 'from' => '2026-08-01', 'to' => '2026-08-07' ) ) );
	}

	public function test_source_csv_respects_filters() {
		$this->seed_standard();
		$rows = $this->csv( $this->stream( $this->args( array( 'channel' => 'paid' ) ) ) );
		$this->assertCount( 3, $rows );
		$this->assertSame( array( 'paid', 'paid' ), array( $rows[1][6], $rows[2][6] ) );
	}

	public function test_source_csv_when_table_is_missing_is_an_aborted_file_never_a_link_export() {
		global $wpdb;
		$this->seed_standard();
		$sources = octk_table_sources();
		$wpdb->query( 'COMMIT' ); // RENAME commits anyway; make the seed data's fate explicit.
		$this->assertNotFalse( $wpdb->query( "RENAME TABLE {$sources} TO {$sources}_hidden" ) );
		$suppress = $wpdb->suppress_errors( true );
		try {
			octk_schema_v4_ready( true );
			$output = $this->stream( $this->args() );

			// The admin-post handler refuses outright, before any CSV header.
			$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
			wp_set_current_user( $admin );
			$previous                  = array( $_GET, $_REQUEST );
			$_GET                      = array( 'group' => 'source' );
			$_REQUEST['_wpnonce']      = wp_create_nonce( 'octk_export_csv' );
			$died                      = '';
			try {
				octk_handle_export_csv();
			} catch ( WPDieException $e ) {
				$died = $e->getMessage();
			}
			list( $_GET, $_REQUEST ) = $previous;

			// Default exports are unaffected.
			$link_csv = $this->csv( $this->stream( $this->args( array( 'group' => 'link' ) ) ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			$wpdb->query( "RENAME TABLE {$sources}_hidden TO {$sources}" );
			octk_schema_v4_ready( true );
			// The seed was committed: remove it for the rest of the suite.
			$wpdb->query( 'DELETE FROM ' . octk_table_clicks() );
			$wpdb->query( 'DELETE FROM ' . octk_table_sources() );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . octk_table_links() . ' WHERE source_id IN (%d, %d)', $this->post_a, $this->post_b ) );
			wp_delete_post( $this->post_a, true );
			wp_delete_post( $this->post_b, true );
			wp_delete_post( $this->entry, true );
			if ( isset( $admin ) ) {
				wp_delete_user( $admin );
			}
			wp_set_current_user( 0 );
			$wpdb->query( 'COMMIT' );
		}

		$rows = $this->csv( $output );
		$this->assertSame( 'clicked_on_post_id', $rows[0][0], 'still the source header' );
		$this->assertCount( 2, $rows );
		$this->assertStringStartsWith( '(export aborted', $rows[1][0] );
		$this->assertStringContainsString( 'traffic-source table is unavailable', $died );
		$this->assertSame( 'source_post_id', $link_csv[0][0] );
		$this->assertCount( 4, $link_csv );
	}

	public function test_default_export_headers_filenames_and_markers_are_unchanged() {
		$grab = static function ( $group ): string {
			$out = fopen( 'php://memory', 'w+' );
			octk_export_csv_header( $out, $group );
			rewind( $out );
			return (string) stream_get_contents( $out );
		};
		$link = "\xEF\xBB\xBFsource_post_id,source_title,source_url,destination_host,destination_url,clicks,last_activity_utc,last_activity_site_tz,label\n";
		$page = "\xEF\xBB\xBFsource_post_id,source_title,source_url,links,clicks,last_activity_utc,last_activity_site_tz\n";
		$this->assertSame( $link, $grab( 'link' ) );
		$this->assertSame( $link, $grab( false ), 'pre-1.4.0 bool argument still works' );
		$this->assertSame( $page, $grab( 'page' ) );
		$this->assertSame( $page, $grab( true ) );

		$this->assertSame( 'clicks_2026-08-01_2026-08-07.csv', octk_export_filename( array( 'group' => 'link', 'from' => '2026-08-01', 'to' => '2026-08-07' ) ) );
		$this->assertSame( 'clicks_2026-08-01_2026-08-07.csv', octk_export_filename( array( 'from' => '2026-08-01', 'to' => '2026-08-07' ) ) );
		$this->assertSame( 'clicks-by-page_2026-08-01_2026-08-07.csv', octk_export_filename( array( 'group' => 'page', 'from' => '2026-08-01', 'to' => '2026-08-07' ) ) );

		// The functions and marker texts flh-plugin's export endpoint relies on.
		$this->assertTrue( is_callable( array( 'OCTK_Reporting', 'schema_ready' ) ) );
		$this->assertSame( 0, ( new ReflectionFunction( 'octk_report_request' ) )->getNumberOfRequiredParameters() );
		$this->assertSame( 1, ( new ReflectionFunction( 'octk_export_csv_stream' ) )->getNumberOfRequiredParameters() );
		$source = file_get_contents( WP_PLUGIN_DIR . '/hopcount-click-tracking/includes/export.php' );
		$this->assertStringContainsString( "'(export aborted: report query failed)'", $source );
		$this->assertStringContainsString( "'(export truncated at %d rows - narrow the filters)'", $source );
	}

	public function test_link_export_is_identical_with_sources_data_present() {
		$m1 = $this->link( $this->post_a, 'https://m1.example/a' );
		$this->base( $m1, self::H1, 10 );
		$before = $this->stream( $this->args( array( 'group' => 'link' ) ) );
		$this->attributed( $m1, self::H1, 'paid', 'gads-rp', $this->entry, 4 );
		$this->assertSame( $before, $this->stream( $this->args( array( 'group' => 'link' ) ) ), 'totals in existing exports never change' );
		$this->assertSame( 10, OCTK_Reporting::summary( $this->args( array( 'group' => 'link' ) ) )->clicks );
	}

	/* ---------------- screen ---------------- */

	private function render_report( array $get ): string {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$previous = $_GET;
		$_GET     = wp_slash( array_merge( array( 'page' => 'octk-report' ), $get ) );
		ob_start();
		try {
			octk_render_report_page();
		} finally {
			$html = ob_get_clean();
			$_GET = $previous;
			wp_set_current_user( 0 );
		}
		return $html;
	}

	public function test_source_tab_renders_rows_totals_filters_and_export() {
		$this->seed_standard();
		$html = $this->render_report( array( 'group' => 'source', 'range' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-07' ) );

		$this->assertMatchesRegularExpression( '/nav-tab nav-tab-active"[^>]*>Traffic sources</', $html );
		$this->assertStringContainsString( 'Clicked-on page', $html );
		$this->assertStringContainsString( 'Entry page', $html );
		$this->assertStringContainsString( 'Clicks in this view: 10 attributed, 8 unattributed.', $html );
		$this->assertStringContainsString( '>gads-rp<', $html );
		$this->assertMatchesRegularExpression( '/Fish oil &(amp|#038); you/', $html );
		$this->assertStringContainsString( '<em>Unattributed</em>', $html );
		$this->assertStringContainsString( 'name="channel"', $html );
		$this->assertStringContainsString( '<option value="news-1">news-1</option>', $html );
		$this->assertStringContainsString( 'name="group" value="source"', $html );
		$this->assertMatchesRegularExpression( '/admin-post\.php\?action=octk_export_csv[^"]*group=source/', $html );
		$this->assertStringNotContainsString( 'Traffic sources are switched off', $html );
		$this->assertStringNotContainsString( '—', $html, 'no em dashes in user-facing strings' );
	}

	public function test_source_tab_says_when_sources_are_off_and_click_tab_is_unchanged() {
		update_option( 'octk_sources_mode', 'off' );
		$this->seed_standard();
		$range = array( 'range' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-07' );

		$this->assertStringContainsString( 'Traffic sources are switched off', $this->render_report( array_merge( array( 'group' => 'source' ), $range ) ) );

		$by_page = $this->render_report( array_merge( array( 'group' => 'page' ), $range ) );
		$this->assertMatchesRegularExpression( '/nav-tab nav-tab-active" href="[^"]*group=page[^"]*">Clicks</', $by_page, 'the Clicks tab keeps the page grouping' );

		$clicks = $this->render_report( $range );
		$this->assertMatchesRegularExpression( '/nav-tab nav-tab-active"[^>]*>Clicks</', $clicks );
		$this->assertStringContainsString( 'Total clicks', $clicks );
		$this->assertStringContainsString( 'name="group" id="octk-group"', $clicks );
		$this->assertStringNotContainsString( 'name="channel"', $clicks );
	}

	/* ---------------- R1: links keep the search intact ---------------- */

	public function searches(): array {
		return array(
			'ampersand' => array( 'https://www.amazon.com/dp/B01?tag=flh-20&th=1' ),
			'hash'      => array( 'page#section two' ),
			'plus'      => array( 'vitamin c+d' ),
			'encoded'   => array( 'https%3A%2F%2Fmerchant.example%2Fdeal' ),
			'apostrophe' => array( "Brecka's diet" ),
			'percent'   => array( '50% off & more' ),
			'quotes'    => array( 'say "hi" back\\slash' ),
		);
	}

	/** Follow a URL: put its query into $_GET as PHP would and parse it. */
	private function follow( string $url ): array {
		$query = (string) wp_parse_url( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), PHP_URL_QUERY );
		parse_str( $query, $get );
		return $this->request_for( $get );
	}

	/**
	 * @dataProvider searches
	 */
	public function test_export_url_round_trips_the_search( string $search ) {
		foreach ( array( 'link', 'page', 'source' ) as $group ) {
			$request = $this->request_for( array( 'search' => $search, 'search_in' => 'destination', 'group' => $group, 'host' => 'm1.example', 'channel' => 'paid', 'campaign' => 'gads-rp', 'orderby' => 'last_activity', 'order' => 'asc' ) );
			$this->assertSame( $search, $request['search'] );

			$followed = $this->follow( octk_export_url( $request ) );
			$this->assertSame( $search, $followed['search'], "export link, group {$group}" );
			$this->assertSame( 'destination', $followed['search_in'] );
			$this->assertSame( $group, $followed['group'] );
			$this->assertSame( 'm1.example', $followed['args']['host'] );
			$this->assertSame( 'last_activity', $followed['args']['orderby'] );
			$this->assertSame( 'asc', $followed['args']['order'] );
			if ( 'source' === $group ) {
				$this->assertSame( array( 'paid', 'gads-rp' ), array( $followed['channel'], $followed['campaign'] ) );
			}
		}
	}

	/**
	 * @dataProvider searches
	 */
	public function test_links_built_from_the_current_request_round_trip_the_search( string $search ) {
		$previous = $_GET;
		$_GET     = wp_slash( array( 'page' => 'octk-report', 'search' => $search, 'search_in' => 'all', 'source_id' => '7', 'paged' => '3' ) );
		try {
			$links = array(
				'sort'       => octk_report_link( array( 'orderby' => 'clicks', 'order' => 'asc', 'paged' => 1 ) ),
				'clear pin'  => octk_report_link( array( 'source_id' => false, 'paged' => false ) ),
				'search all' => octk_report_link( array( 'search_in' => 'all', 'paged' => false ) ),
				'page pin'   => octk_report_link( array( 'source_id' => 9, 'paged' => false, 'group' => 'link' ) ),
				'source tab' => octk_report_link( array( 'group' => 'source', 'paged' => false ) ),
			);
			$dropped = octk_report_link( array( 'source_id' => 9, 'paged' => false, 'search' => false, 'search_in' => false ) );
		} finally {
			$_GET = $previous;
		}

		foreach ( $links as $name => $url ) {
			$this->assertStringStartsWith( admin_url( 'admin.php?page=octk-report' ), $url );
			$this->assertSame( $search, $this->follow( esc_url( $url ) )['search'], $name );
		}
		$this->assertSame( 0, $this->follow( $links['clear pin'] )['source_id'] );
		$this->assertSame( 9, $this->follow( $links['page pin'] )['source_id'] );
		$this->assertSame( 'source', $this->follow( $links['source tab'] )['group'] );
		$this->assertSame( '', $this->follow( $dropped )['search'], 'the link row pin drops the search on purpose' );
	}

	/**
	 * @dataProvider searches
	 */
	public function test_rendered_sort_and_pin_links_round_trip_the_search( string $search ) {
		$row = (object) array(
			'source_type'      => 'post',
			'source_id'        => $this->post_a,
			'source_url'       => '',
			'destination_url'  => 'https://m1.example/a',
			'destination_host' => 'm1.example',
			'label'            => null,
			'label_origin'     => '',
			'links'            => 1,
			'clicks'           => 3,
			'last_bucket'      => self::H1,
		);
		$previous = $_GET;
		foreach ( array( 'link', 'page' ) as $group ) {
			$_GET = wp_slash( array( 'page' => 'octk-report', 'search' => $search, 'search_in' => 'destination', 'group' => $group ) );
			try {
				$request = octk_report_request();
				ob_start();
				octk_report_table( (object) array( 'rows' => array( $row ), 'total' => 1 ), $request );
				$html = ob_get_clean();
			} finally {
				$_GET = $previous;
			}

			$this->assertSame( 1, preg_match_all( '/<th[^>]*><a href="([^"]+)">Clicks/', $html, $sort ) );
			$this->assertSame( $search, $this->follow( $sort[1][0] )['search'], "sort link, group {$group}" );

			$this->assertSame( 1, preg_match( '/<a href="([^"]+)">See all links<\/a>/', $html, $pin ) );
			$followed = $this->follow( $pin[1] );
			$this->assertSame( $this->post_a, $followed['source_id'] );
			$this->assertSame( 'page' === $group ? $search : '', $followed['search'], "pin link, group {$group}" );
		}
	}

	public function test_report_link_ignores_odd_keys_and_never_echoes_a_rejected_search() {
		$previous = $_GET;
		$_GET     = array(
			'page'       => 'octk-report',
			'search'     => str_repeat( 'a', OCTK_Reporting::SEARCH_MAX + 1 ),
			'bad key<>'  => 'x',
			'arr'        => array( 'x' ),
		);
		try {
			$url = octk_report_link();
		} finally {
			$_GET = $previous;
		}
		$this->assertSame( admin_url( 'admin.php?page=octk-report' ), $url );
	}

	public function test_no_report_link_is_built_from_raw_get_any_more() {
		foreach ( glob( WP_PLUGIN_DIR . '/hopcount-click-tracking/includes/*.php' ) as $file ) {
			$this->assertStringNotContainsString( 'array_merge( $_GET', file_get_contents( $file ), basename( $file ) );
		}
	}
}
