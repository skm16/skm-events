<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

/**
 * Small, resumable upkeep that runs in bounded batches — on admin requests and
 * through a chained WP-Cron event, so it finishes without anyone visiting
 * wp-admin — until it has nothing left to do, then records that it finished:
 *
 * 1. Index rebuild. The calendar queries derived index rows (_skm_start_ts…),
 *    not the fields. Every event is re-indexed once after an update that
 *    changes how dates resolve (VERSION 2: an event without a valid timezone
 *    of its own now resolves to the WordPress site timezone including a fixed
 *    UTC offset; 1.8 used the named timezone setting or else New York, so a
 *    site set to an offset was read as New York) and again whenever the
 *    effective timezone changes (EventSync calls request_full_reindex()).
 *    Nothing waits for a wp-admin visit: init schedules the WP-Cron event. That also
 *    indexes events that never had rows (created by another tool, or before
 *    indexing existed), so nobody has to re-save events. Indexing reads the
 *    fields and writes only the derived _skm_* rows: it never changes a field.
 *    A cursor (the last event ID done) makes it resumable.
 *
 * 2. Cache rows that never expire. Earlier versions passed a cache_ttl of 0
 *    straight to set_transient(), which stores the entry with NO expiry (and
 *    autoloads it on every request). Those rows are unreachable once the
 *    generation changes but would never be swept. Only this plugin's own
 *    skm_ev_ transients without a timeout row are deleted.
 *
 * Both are idempotent: running again finds nothing. `wp skm-events reindex`
 * runs the same work from the command line, with --dry-run to report first.
 */
final class Maintenance {

	/** Bump to make every site run the work (including a full re-index) again after an update. */
	public const VERSION = '2';

	private const DONE         = 'skm_events_maintenance_done';
	/** The fallback timezone the index was last fully built in. */
	private const INDEX_TZ     = 'skm_events_index_tz';
	private const CURSOR       = 'skm_events_reindex_cursor';
	private const CRON         = 'skm_events_maintenance';
	private const EVENTS_BATCH = 50;
	private const CRON_BATCH   = 200;
	private const ROWS_BATCH   = 500;

	public function hooks(): void {
		add_action( 'admin_init', [ $this, 'run' ] );
		add_action( self::CRON, [ $this, 'run_cron' ] );
		add_action( 'init', [ $this, 'maybe_schedule' ] );
	}

	/** Pending work is picked up by WP-Cron even if nobody opens wp-admin. */
	public function maybe_schedule(): void {
		if ( (string) get_option( self::DONE ) !== self::VERSION ) { // autoloaded: free once done
			self::schedule();
		}
	}

	/** The fallback timezone the index was last fully built in ('' if never). */
	public static function indexed_tz(): string {
		return (string) get_option( self::INDEX_TZ, '' );
	}

	public function run(): void {
		if ( ! wp_doing_ajax() ) {
			self::work( self::EVENTS_BATCH );
		}
	}

	public function run_cron(): void {
		self::work( self::CRON_BATCH );
	}

	/** Re-index every event, starting over (batched; see the class docblock). */
	public static function request_full_reindex(): void {
		update_option( self::CURSOR, 0, false );
		delete_option( self::DONE );
		self::schedule();
		// Don't wait for WP-Cron (which a site may have disabled): do the first
		// batch at the end of this request — all of it on a small site.
		if ( ! has_action( 'shutdown', [ self::class, 'shutdown_batch' ] ) ) {
			add_action( 'shutdown', [ self::class, 'shutdown_batch' ], 1 );
		}
	}

	public static function shutdown_batch(): void {
		self::work( self::EVENTS_BATCH );
	}

	/** Whether a full re-index is still in progress. */
	public static function reindex_pending(): bool {
		return get_option( self::CURSOR, null ) !== null;
	}

	private static function work( int $batch ): void {
		if ( (string) get_option( self::DONE ) === self::VERSION ) {
			return;
		}
		if ( ! self::reindex_pending() ) {
			update_option( self::CURSOR, 0, false ); // first run after an update
		}
		$indexed = self::reindex_batch( $batch );
		$purged  = self::purge_cache_rows( self::ROWS_BATCH );
		if ( $indexed < $batch && $purged < self::ROWS_BATCH ) {
			delete_option( self::CURSOR );
			update_option( self::DONE, self::VERSION, true );
			update_option( self::INDEX_TZ, Helpers::tz()->getName(), true );
			return;
		}
		self::schedule();
	}

	private static function schedule(): void {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/**
	 * Re-index the next $limit events after the cursor; returns how many.
	 * Every editable status, so a draft is right when it is published.
	 */
	public static function reindex_batch( int $limit ): int {
		global $wpdb;
		$after = (int) get_option( self::CURSOR, 0 );
		$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_type = 'skm_event' AND post_status NOT IN ('auto-draft','trash','inherit') AND ID > %d
			 ORDER BY ID LIMIT %d",
			$after,
			$limit
		) ) );
		foreach ( $ids as $id ) {
			EventSync::reindex( $id );
		}
		if ( $ids !== [] ) {
			update_option( self::CURSOR, end( $ids ), false );
			Cache::flush_all();
		}
		return count( $ids );
	}

	/**
	 * IDs of events (any editable status) with no index rows.
	 *
	 * @return list<int>
	 */
	public static function unindexed( int $limit ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_skm_start_ts'
			 WHERE p.post_type = 'skm_event' AND p.post_status NOT IN ('auto-draft','trash','inherit')
			   AND m.meta_id IS NULL
			 ORDER BY p.ID LIMIT %d",
			$limit
		) ) );
	}

	/** Index up to $limit unindexed events; returns how many were indexed. */
	public static function backfill( int $limit ): int {
		$ids = self::unindexed( $limit );
		foreach ( $ids as $id ) {
			EventSync::reindex( $id );
		}
		if ( $ids !== [] ) {
			Cache::flush_all();
		}
		return count( $ids );
	}

	/**
	 * Option names of this plugin's transients that have no expiry row.
	 *
	 * @return list<string>
	 */
	public static function stale_cache_rows( int $limit ): array {
		global $wpdb;
		if ( wp_using_ext_object_cache() ) {
			return []; // transients are not stored in the options table
		}
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT o.option_name FROM {$wpdb->options} o
			 LEFT JOIN {$wpdb->options} t ON t.option_name = CONCAT('_transient_timeout_', SUBSTRING(o.option_name, 12))
			 WHERE o.option_name LIKE %s AND t.option_id IS NULL
			 LIMIT %d",
			$wpdb->esc_like( '_transient_skm_ev_' ) . '%',
			$limit
		) ) );
	}

	/** Delete up to $limit never-expiring skm_ev_ cache rows; returns how many. */
	public static function purge_cache_rows( int $limit ): int {
		$rows = self::stale_cache_rows( $limit );
		foreach ( $rows as $option ) {
			delete_option( $option );
		}
		return count( $rows );
	}

	/**
	 * Index events that have no index rows, and remove never-expiring cache rows.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be done without writing anything.
	 *
	 * [--all]
	 * : Re-index EVERY event, not only those without index rows.
	 *
	 * ## EXAMPLES
	 *
	 *     wp skm-events reindex --dry-run
	 *     wp skm-events reindex
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public static function cli( array $args, array $assoc ): void {
		$dry = ! empty( $assoc['dry-run'] );
		$all = ! empty( $assoc['all'] );

		if ( $all ) {
			$ids = array_map( 'intval', get_posts( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ] ) );
		} else {
			$ids = self::unindexed( PHP_INT_MAX );
		}
		$rows = self::stale_cache_rows( PHP_INT_MAX );
		\WP_CLI::log( sprintf( '%d event(s) to index, %d never-expiring cache row(s) to remove.', count( $ids ), count( $rows ) ) );
		if ( $dry ) {
			foreach ( $ids as $id ) {
				\WP_CLI::log( sprintf( '  would index #%d %s', $id, get_the_title( $id ) ) );
			}
			\WP_CLI::success( 'Dry run: nothing written.' );
			return;
		}
		foreach ( $ids as $id ) {
			EventSync::reindex( $id );
		}
		foreach ( $rows as $option ) {
			delete_option( $option );
		}
		Cache::flush_all();
		if ( $all ) {
			delete_option( self::CURSOR );
			update_option( self::DONE, self::VERSION, true );
			update_option( self::INDEX_TZ, Helpers::tz()->getName(), true );
		}
		\WP_CLI::success( sprintf( 'Indexed %d event(s); removed %d cache row(s).', count( $ids ), count( $rows ) ) );
	}
}
