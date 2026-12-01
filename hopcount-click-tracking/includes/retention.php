<?php
/**
 * Aggregate-bucket retention (scope §9): scheduled pruning is the ONLY
 * deletion path (decision 36 - no immediate destructive action). Link rows
 * are never deleted (append-only, §11).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OCTK_RETENTION_HOOK       = 'octk_retention_cleanup';
const OCTK_RETENTION_BATCH      = 5000;
const OCTK_RETENTION_MAX_BATCHES = 20;

function octk_retention_months(): int {
	$months = (int) get_option( 'octk_retention_months', 24 );
	return max( 1, min( 120, $months ) );
}

function octk_schedule_retention(): void {
	if ( ! wp_next_scheduled( OCTK_RETENTION_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', OCTK_RETENTION_HOOK );
	}
}

function octk_unschedule_retention(): void {
	wp_clear_scheduled_hook( OCTK_RETENTION_HOOK );
}

/**
 * The oldest day that is kept, as a site-timezone date (1.4.0). One
 * definition for the retention cron, both aggregate tables and the Report's
 * earliest selectable day, so the oldest reportable day is never partly
 * pruned.
 *
 * The month offset is taken from the 1st and the day of month is then put
 * back (capped to the month's length). Plain "-N months" from the 29th to
 * 31st overshoots: 31 March minus one month is 3 March in PHP.
 */
function octk_retention_first_day( ?DateTimeImmutable $today = null ): DateTimeImmutable {
	$today = ( $today ?? new DateTimeImmutable( 'now', wp_timezone() ) )->setTime( 0, 0 );
	$month = $today->modify( 'first day of this month' )->modify( '-' . octk_retention_months() . ' months' );
	$day   = min( (int) $today->format( 'j' ), (int) $month->format( 't' ) );
	return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day );
}

/**
 * UTC bucket cutoff: buckets before this are pruned. The start of the
 * oldest kept day, floored to the hour (a half-hour timezone keeps a little
 * more, never less).
 */
function octk_retention_cutoff( ?DateTimeImmutable $today = null ): string {
	return octk_retention_first_day( $today )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:00:00' );
}

/**
 * Delete expired buckets from one table in bounded batches.
 *
 * @return array{0: int, 1: bool} Rows deleted, and whether the table is
 *                                now clear of expired rows (false when the
 *                                batch cap was reached or a query failed).
 */
function octk_retention_prune_table( string $table, string $cutoff, int $batch = OCTK_RETENTION_BATCH, int $max_batches = OCTK_RETENTION_MAX_BATCHES ): array {
	global $wpdb;

	$deleted = 0;
	for ( $i = 0; $i < $max_batches; $i++ ) {
		$result = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE bucket_start_utc < %s LIMIT %d',
				$table,
				$cutoff,
				$batch
			)
		);
		if ( false === $result ) {
			octk_log( 'retention delete failed: ' . $wpdb->last_error );
			return array( $deleted, false );
		}
		$deleted += (int) $result;
		if ( $result < $batch ) {
			return array( $deleted, true );
		}
	}
	return array( $deleted, false );
}

/**
 * True only when the sources table is known not to exist (schema v4 not yet
 * migrated). A failed check is not "absent".
 */
function octk_retention_sources_absent(): bool {
	global $wpdb;
	$suppress = $wpdb->suppress_errors( true );
	$found    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( octk_table_sources() ) ) );
	$error    = $wpdb->last_error;
	$wpdb->suppress_errors( $suppress );
	return '' === $error && null === $found;
}

/**
 * Bounded batch deletion of expired buckets.
 *
 * The sources table goes first, and the hourly table is only touched once
 * the sources table is clear. A run that stops at the batch cap therefore
 * never leaves attributed clicks for an hour whose base count is gone.
 *
 * @param int $batch       Rows per delete.
 * @param int $max_batches Deletes per table per run.
 * @return int rows deleted.
 */
function octk_retention_run( $batch = OCTK_RETENTION_BATCH, $max_batches = OCTK_RETENTION_MAX_BATCHES ): int {
	// Cron calls this with no arguments; the parameters exist for tests.
	$batch       = max( 1, (int) $batch );
	$max_batches = max( 1, (int) $max_batches );
	$cutoff      = octk_retention_cutoff();
	$deleted = 0;

	if ( octk_schema_v4_ready( true ) ) {
		list( $count, $clear ) = octk_retention_prune_table( octk_table_sources(), $cutoff, $batch, $max_batches );
		$deleted              += $count;
		if ( ! $clear ) {
			return $deleted; // The next run carries on; hourly waits.
		}
	} elseif ( ! octk_retention_sources_absent() ) {
		// The sources table could not be read (a timeout, a lock, a failed
		// check), so it may still hold expired rows: hourly waits too.
		octk_log( 'retention: sources table not readable; hourly prune left for the next run' );
		return $deleted;
	}

	list( $count ) = octk_retention_prune_table( octk_table_clicks(), $cutoff, $batch, $max_batches );
	return $deleted + $count;
}
add_action( OCTK_RETENTION_HOOK, 'octk_retention_run' );
