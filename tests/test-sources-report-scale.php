<?php

/**
 * Traffic-source view at a realistic size (1.4.0 review). On MariaDB the
 * first version of the "unattributed" query got a plan that rebuilt the
 * whole source summary once per link: minutes on a production-sized table,
 * invisible on the handful of rows the other tests use. These tests seed
 * enough rows for that to show and check both speed and the numbers.
 */
class OCTK_Sources_Report_Scale_Test extends WP_UnitTestCase {

	const LINKS = 1500;
	const HOURS = 4;
	const START = '2026-08-01 00:00:00';
	const END   = '2026-08-08 00:00:00';

	/** Expected per-link unattributed clicks, keyed by destination host. */
	private $expected = array();
	private $attributed_total = 0;
	private $mariadb          = false;

	public function set_up() {
		parent::set_up();
		update_option( 'octk_sources_mode', 'visit' );
		$this->seed();
		// A regression must fail in seconds, not hang the suite for minutes.
		$this->mariadb = false !== stripos( (string) $GLOBALS['wpdb']->get_var( 'SELECT VERSION()' ), 'mariadb' );
		if ( $this->mariadb ) {
			$GLOBALS['wpdb']->query( 'SET SESSION max_statement_time = 30' );
		}
	}

	public function tear_down() {
		if ( $this->mariadb ) {
			$GLOBALS['wpdb']->query( 'SET SESSION max_statement_time = 0' );
		}
		parent::tear_down();
	}

	private function seed(): void {
		global $wpdb;
		$post = self::factory()->post->create( array( 'post_title' => 'Scale source' ) );

		$links = array();
		for ( $i = 1; $i <= self::LINKS; $i++ ) {
			$url     = 'https://m' . $i . '.example/p';
			$links[] = $wpdb->prepare(
				'(UNHEX(%s), UNHEX(%s), %s, %d, %s, %s, %s, UNHEX(%s), %s)',
				md5( 'tok' . $i ),
				hash( 'sha256', 'id' . $i ),
				'post',
				$post,
				'https://example.org/scale',
				$url,
				'm' . $i . '.example',
				hash( 'sha256', $url ),
				'2026-07-01 00:00:00'
			);
		}
		foreach ( array_chunk( $links, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test fixture; values prepared above.
			$wpdb->query( 'INSERT INTO ' . octk_table_links() . ' (public_token, identity_hash, source_type, source_id, source_url, destination_url, destination_host, destination_hash, created_at_utc) VALUES ' . implode( ',', $chunk ) );
		}
		$ids = $wpdb->get_results( 'SELECT id, destination_host FROM ' . octk_table_links() . " WHERE destination_host LIKE 'm%.example' ORDER BY id" );
		$this->assertCount( self::LINKS, $ids );

		// Every link has HOURS hourly rows of 3 clicks. Two of every three
		// link-hours have attributed rows: 1 paid + 1 organic, or 3 paid +
		// 1 organic (more than base: unattributed floors at 0 that hour).
		$base    = array();
		$sources = array();
		foreach ( $ids as $n => $link ) {
			$id                      = (int) $link->id;
			$host                    = $link->destination_host;
			$this->expected[ $host ] = 0;
			for ( $h = 0; $h < self::HOURS; $h++ ) {
				$bucket = gmdate( 'Y-m-d H:00:00', strtotime( self::START . ' UTC' ) + ( 24 * $h + $n % 24 ) * HOUR_IN_SECONDS );
				$base[] = $wpdb->prepare( '(%d, %s, 3)', $id, $bucket );
				switch ( ( $n + $h ) % 3 ) {
					case 0:
						$this->expected[ $host ] += 3;
						break;
					case 1:
						$sources[]               = $wpdb->prepare( '(%d, %s, 1, %s, 0, 1)', $id, $bucket, 'gads-rp' );
						$sources[]               = $wpdb->prepare( '(%d, %s, 3, %s, 0, 1)', $id, $bucket, '' );
						$this->expected[ $host ] += 1;
						$this->attributed_total += 2;
						break;
					default:
						$sources[]               = $wpdb->prepare( '(%d, %s, 1, %s, 0, 3)', $id, $bucket, '' );
						$sources[]               = $wpdb->prepare( '(%d, %s, 3, %s, 0, 1)', $id, $bucket, '' );
						$this->attributed_total += 4;
				}
			}
		}
		foreach ( array_chunk( $base, 1000 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test fixture; values prepared above.
			$wpdb->query( 'INSERT INTO ' . octk_table_clicks() . ' (link_id, bucket_start_utc, hits) VALUES ' . implode( ',', $chunk ) );
		}
		foreach ( array_chunk( $sources, 1000 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test fixture; values prepared above.
			$wpdb->query( 'INSERT INTO ' . octk_table_sources() . ' (link_id, bucket_start_utc, channel, campaign, entry_id, hits) VALUES ' . implode( ',', $chunk ) );
		}
		$this->expected = array_filter( $this->expected );
	}

	private function args( array $overrides = array() ): array {
		return array_merge(
			array(
				'start_utc' => self::START,
				'end_utc'   => self::END,
				'group'     => 'source',
				'channel'   => '',
				'campaign'  => '',
				'orderby'   => 'clicks',
				'order'     => 'desc',
				'per_page'  => 50,
				'page'      => 1,
			),
			$overrides
		);
	}

	/** Seconds a callback takes; fails the test past the limit. */
	private function within( float $limit, callable $fn, string $what ) {
		$start  = microtime( true );
		$result = $fn();
		$took   = microtime( true ) - $start;
		$this->assertLessThan( $limit, $took, sprintf( '%s took %.2f s', $what, $took ) );
		return $result;
	}

	public function test_totals_are_fast_and_correct_at_scale() {
		$totals = $this->within( 5.0, fn() => OCTK_Reporting::source_totals( $this->args() ), 'source_totals' );
		$this->assertNotNull( $totals );
		$this->assertSame( array_sum( $this->expected ), $totals->unattributed );
		$this->assertSame( $this->attributed_total, $totals->attributed );
	}

	public function test_screen_page_is_fast_and_unattributed_rows_are_exact() {
		$page = $this->within( 5.0, fn() => OCTK_Reporting::query_source_rows( $this->args() ), 'query_source_rows' );
		$this->assertNotNull( $page );
		$this->assertCount( 50, $page->rows );

		$rows = $this->within( 5.0, fn() => OCTK_Reporting::source_rows( $this->args( array( 'channel' => 'unattributed' ) ), 5000, 0 ), 'unattributed rows' );
		$this->assertIsArray( $rows );
		$got = array();
		foreach ( $rows as $row ) {
			$got[ $row->destination_host ] = (int) $row->clicks;
		}
		ksort( $got );
		$expected = $this->expected;
		ksort( $expected );
		$this->assertCount( count( $expected ), $rows, 'one row per link with unattributed clicks' );
		$this->assertSame( $expected, $got );
	}
}
