<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;

/**
 * Keeps the derived event data in step with the fields, whoever wrote them —
 * the native editor, WP-CLI, the migration, REST, another plugin, or ACF.
 *
 * 1. The query index. The repository queries numeric meta, not the editorial
 *    fields: _skm_start_ts, _skm_end_ts, _skm_all_day, _skm_recurring,
 *    _skm_recurrence_until_ts, and one flat _skm_organizer_id / _skm_venue_id
 *    row per related post. sync() recomputes them from the fields.
 *
 * 2. The occurrence cache. Every change that could alter what the calendar
 *    shows starts a new cache generation (Cache::flush_all()): saves, status
 *    transitions (including Quick Edit), trash/restore/delete, term assignment
 *    and term edits, and plugin/timezone setting changes.
 *
 * Field writes are watched at the metadata layer, so no writer has to remember
 * to call anything. A post's index is recomputed once, after its writes: at
 * save_post (priority 20, after the editor has saved its fields at 10), or at
 * shutdown for writes made outside a post save. The migration calls
 * after_write() itself so the index lands inside its transaction.
 *
 * The generation is bumped AFTER a write is complete. A request that read the
 * old generation can only cache into that old generation, which is never read
 * again; bumping first would let a concurrent reader cache half-written data
 * into the new one.
 */
final class EventSync {

	/** Post types whose changes can alter what the calendar shows. */
	public const RELATED_TYPES = [ Fields::EVENT, Fields::VENUE, Fields::ORGANIZER, Fields::SERIES ];

	public const TAXONOMIES = [ 'skm_event_category', 'skm_event_tag' ];

	/** Event fields the index is computed from (repeater rows match by prefix). */
	private const INDEX_SOURCES = '/^(start_at|end_at|all_day|timezone|recurrence_[a-z_0-9]+|venues|organizers)$/';

	/** Settings that change how stored dates resolve: the index must be rebuilt. */
	private const TZ_OPTIONS = [ 'timezone_string', 'gmt_offset', 'options_default_timezone' ];

	/** Other WordPress settings that change cached results (occurrence permalinks). */
	private const WP_OPTIONS = [ 'permalink_structure' ];

	/** @var array<int,true> events whose index must be recomputed */
	private static array $dirty = [];

	/** A cache generation bump is owed for changes not yet followed by one. */
	private static bool $stale = false;

	public function hooks(): void {
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			add_action( $hook, [ $this, 'on_post_meta' ], 10, 3 );
		}
		add_action( 'save_post', [ $this, 'on_save_post' ], 20, 2 );
		add_action( 'transition_post_status', [ $this, 'on_status' ], 10, 3 );
		add_action( 'trashed_post', [ $this, 'on_post_removed' ] );
		add_action( 'untrashed_post', [ $this, 'on_post_removed' ] );
		add_action( 'deleted_post', [ $this, 'on_post_removed' ], 10, 2 );

		add_action( 'set_object_terms', [ $this, 'on_object_terms' ], 10, 4 );
		foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
			add_action( $hook, [ $this, 'on_term' ], 10, 3 );
		}
		foreach ( [ 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ] as $hook ) {
			add_action( $hook, [ $this, 'on_term_meta' ], 10, 2 );
		}

		foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
			add_action( $hook, [ $this, 'on_option' ], 10, 1 );
		}

		// "Use The Events Calendar's URLs" only applies while TEC is inactive, so
		// (de)activating TEC changes every cached permalink.
		add_action( 'activated_plugin', [ $this, 'on_plugin_toggle' ] );
		add_action( 'deactivated_plugin', [ $this, 'on_plugin_toggle' ] );

		add_action( 'shutdown', [ self::class, 'flush' ], 0 );
	}

	/**
	 * Recompute an event's index from its fields and start a new cache
	 * generation. For venues/organizers/series only the cache is refreshed.
	 * Call after writing a post's fields outside a normal post save.
	 */
	public static function after_write( int $post_id ): void {
		$type = get_post_type( $post_id );
		if ( $type === Fields::EVENT ) {
			self::sync( $post_id );
		}
		if ( in_array( $type, self::RELATED_TYPES, true ) ) {
			self::bump();
		}
	}

	/** Recompute pending indexes and pay any owed cache bump. Runs at shutdown. */
	public static function flush(): void {
		foreach ( array_keys( self::$dirty ) as $post_id ) {
			self::sync( (int) $post_id );
		}
		if ( self::$stale ) {
			self::bump();
		}
	}

	/**
	 * Recompute an event's index now. The cache generation is bumped by the
	 * caller, or at shutdown (tools, tests, batched maintenance).
	 */
	public static function reindex( int $post_id ): void {
		self::sync( $post_id );
	}

	/** Whether an event's index rows exist (an event without them is invisible). */
	public static function is_indexed( int $post_id ): bool {
		return metadata_exists( 'post', $post_id, '_skm_start_ts' );
	}

	// ------------------------------------------------------------------ hooks

	/**
	 * @param int|int[] $meta_id
	 * @param int       $object_id
	 * @param string    $meta_key
	 */
	public function on_post_meta( $meta_id, $object_id, $meta_key ): void {
		$meta_key = (string) $meta_key;
		// Our own index rows, edit locks and reference rows never mark anything:
		// writing the index must not re-trigger the index.
		if ( $meta_key === '' || $meta_key[0] === '_' ) {
			return;
		}
		$type = get_post_type( (int) $object_id );
		if ( ! in_array( $type, self::RELATED_TYPES, true ) ) {
			return; // includes revisions and autosaves (post type 'revision')
		}
		if ( get_post_status( (int) $object_id ) === 'auto-draft' ) {
			return; // an unsaved "Add New" screen is not in any result
		}
		self::$stale = true;
		if ( $type === Fields::EVENT && preg_match( self::INDEX_SOURCES, self::base_name( $meta_key ) ) ) {
			self::$dirty[ (int) $object_id ] = true;
		}
	}

	/** @param int $post_id @param \WP_Post $post */
	public function on_save_post( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, self::RELATED_TYPES, true ) || $post->post_status === 'auto-draft' ) {
			return; // opening "Add New" must not empty the calendar cache
		}
		// Always index an event on save, even when no field changed: that is
		// also how an event saved before indexing existed gets its rows.
		if ( $post->post_type === Fields::EVENT ) {
			self::sync( (int) $post_id );
		}
		self::bump();
	}

	/** @param string $new @param string $old @param \WP_Post $post */
	public function on_status( $new, $old, $post ): void {
		// Results only ever contain published posts, so only a change into or
		// out of 'publish' matters (not "Add New" creating an auto-draft, nor
		// draft -> pending). The status column is written before this fires.
		if ( $new !== $old && ( $new === 'publish' || $old === 'publish' )
			&& $post instanceof \WP_Post && in_array( $post->post_type, self::RELATED_TYPES, true ) ) {
			self::bump();
		}
	}

	/**
	 * Trash, restore and permanent delete. On deleted_post the row is already
	 * gone, so prefer the passed post object for its type.
	 *
	 * @param int|string    $post_id
	 * @param \WP_Post|null $post
	 */
	public function on_post_removed( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		unset( self::$dirty[ (int) $post_id ] );
		if ( in_array( $type, self::RELATED_TYPES, true ) ) {
			self::bump();
		}
	}

	/** @param int $object_id @param array $terms @param array $tt_ids @param string $taxonomy */
	public function on_object_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( in_array( (string) $taxonomy, self::TAXONOMIES, true ) ) {
			self::bump();
		}
	}

	/** @param int|\WP_Term $term @param int $tt_id @param string $taxonomy */
	public function on_term( $term, $tt_id, $taxonomy ): void {
		if ( in_array( (string) $taxonomy, self::TAXONOMIES, true ) ) {
			self::bump();
		}
	}

	/** @param int|int[] $meta_id @param int $term_id */
	public function on_term_meta( $meta_id, $term_id ): void {
		$term = get_term( (int) $term_id );
		if ( $term instanceof \WP_Term && in_array( $term->taxonomy, self::TAXONOMIES, true ) ) {
			self::bump();
		}
	}

	/** @param string $option */
	public function on_option( $option ): void {
		$option = (string) $option;
		$prefix = Fields::OPTION_PREFIX;
		$ours   = strncmp( $option, $prefix, strlen( $prefix ) ) === 0
			&& Fields::find( 'settings', substr( $option, strlen( $prefix ) ) ) !== null;
		if ( in_array( $option, self::TZ_OPTIONS, true ) && Helpers::tz()->getName() !== Maintenance::indexed_tz() ) {
			// Index timestamps of events without their own valid timezone were
			// computed in the old zone: rebuild them (batched, resumable) — but
			// only when the effective zone really changed, not on every save of
			// an unchanged settings form.
			Maintenance::request_full_reindex();
		}
		if ( $ours || in_array( $option, self::TZ_OPTIONS, true ) || in_array( $option, self::WP_OPTIONS, true ) ) {
			self::bump();
		}
	}

	/** @param string $plugin */
	public function on_plugin_toggle( $plugin ): void {
		if ( strpos( (string) $plugin, 'the-events-calendar/' ) === 0 ) {
			self::bump();
		}
	}

	// -------------------------------------------------------------- internals

	/** Nesting depth of hold(): while > 0, bumps are owed, not made. */
	private static int $held = 0;

	/**
	 * Hold cache bumps until release(). For a writer inside a database
	 * transaction: a new generation published before COMMIT (immediately
	 * visible through a persistent object cache) would let other requests
	 * cache the still-committed OLD data under it. Index rows are still
	 * written inside the transaction.
	 */
	public static function hold(): void {
		self::$held++;
	}

	/** End a hold(); pays an owed bump once the last hold ends (call after COMMIT or ROLLBACK). */
	public static function release(): void {
		self::$held = max( 0, self::$held - 1 );
		if ( self::$held === 0 && self::$stale ) {
			self::bump();
		}
	}

	private static function bump(): void {
		if ( self::$held > 0 ) {
			self::$stale = true;
			return;
		}
		self::$stale = false;
		Cache::flush_all();
	}

	/** 'recurrence_inclusions_3_date' -> 'recurrence_inclusions'. */
	private static function base_name( string $meta_key ): string {
		return (string) preg_replace( '/_\d+_[a-z_]+$/', '', $meta_key );
	}

	/** Write an event's index rows from its fields. */
	private static function sync( int $post_id ): void {
		unset( self::$dirty[ $post_id ] );
		if ( get_post_type( $post_id ) !== Fields::EVENT ) {
			return;
		}

		$tz      = Helpers::tz( (string) FieldStore::get( $post_id, 'timezone', '' ) );
		$start   = Helpers::parse( (string) FieldStore::get( $post_id, 'start_at', '' ), $tz );
		$end     = Helpers::parse( (string) FieldStore::get( $post_id, 'end_at', '' ), $tz );
		$all_day = FieldStore::get( $post_id, 'all_day', false ) ? 1 : 0;

		$start_ts = $start ? $start->getTimestamp() : 0;
		// If no end, treat end as start (a zero-length event sorts/intersects fine).
		$end_ts = $end ? $end->getTimestamp() : $start_ts;

		$recurring = (bool) FieldStore::get( $post_id, 'recurrence_enabled', false )
			&& (string) FieldStore::get( $post_id, 'recurrence_frequency', 'none' ) !== 'none';

		// A non-recurring event can still carry inclusion dates (TEC "irregular
		// schedule": no repeating rule, just a hand-picked date list). Those extra
		// dates go through the repository's one-off pass, which filters on
		// _skm_end_ts >= window.start — so end_ts must reach the LATEST inclusion,
		// or an August inclusion on a January-dated event is never selected.
		if ( ! $recurring ) {
			$latest = self::latest_inclusion_ts( $post_id, $tz );
			if ( $latest > $end_ts ) {
				$end_ts = $latest;
			}
		}

		update_post_meta( $post_id, '_skm_start_ts', $start_ts );
		update_post_meta( $post_id, '_skm_end_ts', $end_ts );
		update_post_meta( $post_id, '_skm_all_day', $all_day );
		update_post_meta( $post_id, '_skm_recurring', $recurring ? '1' : '0' );
		update_post_meta( $post_id, '_skm_recurrence_until_ts', self::recurrence_until_ts( $post_id, $start, $tz ) );

		self::sync_relation_index( $post_id, 'organizers', '_skm_organizer_id' );
		self::sync_relation_index( $post_id, 'venues', '_skm_venue_id' );

		self::$stale = true; // the caller's bump (or shutdown) pays this
	}

	/**
	 * Mirror a multi-value relation into flat, queryable meta rows.
	 *
	 * The relation is stored as ONE serialized array, which meta_query cannot
	 * match reliably — a LIKE on a serialized blob would match id 131280 when
	 * looking for 13128. Writing one row per id, the way WordPress models any
	 * repeatable relation, makes an exact index-backed lookup possible. This is
	 * what lets the front end filter by organizer ("Host") at all.
	 */
	private static function sync_relation_index( int $post_id, string $field, string $meta_key ): void {
		$wanted = array_values( array_unique( array_map( 'intval', (array) FieldStore::get( $post_id, $field, [] ) ) ) );
		$wanted = array_values( array_filter( $wanted, static fn( int $id ) => $id > 0 ) );

		$existing = array_map( 'intval', (array) get_post_meta( $post_id, $meta_key, false ) );
		sort( $existing );
		$compare = $wanted;
		sort( $compare );
		if ( $existing === $compare ) {
			return; // already in sync — avoid churning meta on every save
		}

		delete_post_meta( $post_id, $meta_key );
		foreach ( $wanted as $id ) {
			add_post_meta( $post_id, $meta_key, $id );
		}
	}

	/**
	 * The last possible occurrence timestamp:
	 *   - not recurring        -> the start ts (so it behaves like a one-off)
	 *   - end_mode never       -> PHP_INT_MAX sentinel (always passes window filter)
	 *   - end_mode on_date     -> end of that date
	 *   - end_mode after_count -> PHP_INT_MAX (cheap; real bound enforced by expander)
	 */
	private static function recurrence_until_ts( int $post_id, ?\DateTimeImmutable $start, \DateTimeZone $tz ): int {
		if ( ! FieldStore::get( $post_id, 'recurrence_enabled', false ) ) {
			return $start ? $start->getTimestamp() : 0;
		}
		if ( (string) FieldStore::get( $post_id, 'recurrence_end_mode', 'never' ) === 'on_date' ) {
			$d = Helpers::parse( (string) FieldStore::get( $post_id, 'recurrence_end_date', '' ), $tz );
			if ( $d ) {
				return $d->setTime( 23, 59, 59 )->getTimestamp(); // same-day occurrences pass
			}
		}
		return PHP_INT_MAX;
	}

	/** Latest inclusion date (end of that day), or 0 when there are none. */
	private static function latest_inclusion_ts( int $post_id, \DateTimeZone $tz ): int {
		$max = 0;
		foreach ( (array) FieldStore::get( $post_id, 'recurrence_inclusions', [] ) as $row ) {
			$raw = is_array( $row ) ? ( $row['date'] ?? '' ) : (string) $row;
			$d   = Helpers::parse( (string) $raw, $tz );
			if ( $d ) {
				$max = max( $max, $d->setTime( 23, 59, 59 )->getTimestamp() );
			}
		}
		return $max;
	}
}
