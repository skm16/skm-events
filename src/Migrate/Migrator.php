<?php
declare( strict_types = 1 );

namespace SkmEvents\Migrate;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Events\EventSync;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Import\EventMapper;
use SkmEvents\Import\OrganizerMapper;
use SkmEvents\Import\SeriesMap;
use SkmEvents\Import\SeriesMapper;
use SkmEvents\Import\VenueMapper;

/**
 * Migrates The Events Calendar data from a TecSource into SKM Events.
 *
 * Phases run in order, each batched (offset/limit) and dry-runnable:
 *   terms     categories + event tags, with slugs, hierarchy and term meta
 *   relations venues, organizers, series referenced by an importable event
 *   events    every importable event
 *   removals  trash SKM copies of items trashed or deleted in TEC (within limits)
 *
 * Safety:
 * - Origin check first: the source must look like the origin of what is
 *   already migrated here, or nothing is read or written (origin_match()).
 * - Each item is written inside one transaction that fails on any database
 *   error in the item's own tables, thrown or only returned, so it lands whole
 *   or not at all. A database error outside them is a warning, unless it
 *   names no table or ended the transaction.
 * - The item's provenance, source stamp and state are its LAST writes. A soft
 *   failure (an image download, a linked item not migrated yet) marks it
 *   'retry' so the next run completes it.
 * - One committing batch at a time per site (lock()), so two runs can't both
 *   create the same item. Each item checks the lock is still this
 *   connection's before it writes; if not, the whole batch stops (LOCK_LOST).
 * - Nothing carries over between instances: AJAX builds one per batch.
 */
final class Migrator {

	public const PHASES = [ 'terms', 'relations', 'events', 'removals' ];

	/** SKM post type and source-ID meta key per kind (keys unchanged from the CSV importer). */
	public const KINDS = [
		'event'     => [ 'post_type' => 'skm_event', 'key' => '_skm_import_tec_id' ],
		'venue'     => [ 'post_type' => 'skm_event_venue', 'key' => '_skm_import_tec_venue_id' ],
		'organizer' => [ 'post_type' => 'skm_event_organizer', 'key' => '_skm_import_tec_org_id' ],
		'series'    => [ 'post_type' => 'skm_event_series', 'key' => '_skm_import_tec_series_id' ],
	];

	/** Source post_modified_gmt at the last COMPLETE write; drives change detection. */
	public const MODIFIED_KEY = '_skm_import_tec_modified';

	/** 'complete', or 'retry' after a soft failure the next run should try again. */
	public const STATE_KEY = '_skm_import_tec_state';

	/** Source siteurl at the last complete write: only that source may remove the item. */
	public const PROVENANCE_KEY = '_skm_import_tec_source';

	private const STATE_COMPLETE = 'complete';
	private const STATE_RETRY    = 'retry';

	/**
	 * Attachment meta: the source's upload path (its _wp_attached_file) a sideloaded
	 * image was downloaded for. A sideloaded copy is stored under THIS event's date
	 * folder, with a suffix when the name is taken, so its own path rarely equals the
	 * source's; without this record every update would download it again.
	 */
	private const SOURCE_FILE_KEY = '_skm_import_tec_file';

	/**
	 * Fields a mapper omits when the source value is empty. An update clears them
	 * so a value removed in TEC does not survive, and stale inclusion dates do not
	 * add phantom occurrences to an event that no longer recurs.
	 */
	private const CLEARABLE = [
		'event'     => [ 'event_website', 'cost', 'recurrence_inclusions', 'recurrence_exclusions' ],
		'venue'     => [ 'address_1', 'city', 'state', 'postal_code', 'country', 'phone', 'website', 'lat', 'lng' ],
		'organizer' => [ 'phone', 'website', 'email' ],
		'series'    => [ 'series_description' ],
	];

	/** Tables an item's writes touch; all must be transactional. */
	private const WRITE_TABLES = [ 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta' ];

	/**
	 * Server errors after which the item's transaction is gone, so every later
	 * statement would autocommit: deadlock (1213: InnoDB rolls back the whole
	 * transaction), lock wait timeout (1205: the whole transaction under
	 * innodb_rollback_on_timeout), server shutdown (1053) and a lost connection
	 * (2006, 2013, and 4031 when the server drops an idle client).
	 */
	private const TRANSACTION_ENDED = [ 1053, 1205, 1213, 2006, 2013, 4031 ];

	/** Exception code of the lock-lost error (assert_lock_held()): the phase loops rethrow it, so it stops the whole batch. */
	private const LOCK_LOST = 4231;

	/** The named lock this committing batch holds, or '' (dry run, or no batch running). */
	private string $lockName = '';

	private TermMirror $terms;
	private SeriesMap $series;
	private EventMapper $eventMapper;
	private VenueMapper $venueMapper;
	private OrganizerMapper $organizerMapper;
	private SeriesMapper $seriesMapper;

	/** @var array{0:int,1:int}|null */
	private ?array $origin = null;

	/** The other source most unmatched items were last written from, for the refusal message. */
	private string $mostlyFrom = '';

	/** @var array<string,array<int,true>>|null */
	private ?array $available = null;

	private bool $transactional = false;

	/** @var list<string> the last atomic() call's failed writes outside the item's tables; read with take_foreign_warnings() */
	private array $foreignWarnings = [];

	public function __construct( private TecSource $source ) {
		$this->terms           = new TermMirror( $source->site_url() );
		$this->series          = SeriesMap::from_pairs( $source->series_pairs() );
		$this->eventMapper     = new EventMapper();
		$this->venueMapper     = new VenueMapper();
		$this->organizerMapper = new OrganizerMapper();
		$this->seriesMapper    = new SeriesMapper();
	}

	/**
	 * Run one batch of one phase.
	 *
	 * @return array{processed:int,created:int,updated:int,trashed:int,unchanged:int,skipped:int,errors:int,
	 *               images:array{reused:int,sideloaded:int,failed:int},rows:list<array<string,mixed>>,
	 *               notices:list<string>,total:int,done:bool}
	 * @throws \RuntimeException when the source is not the origin, a read fails, commit lacks InnoDB,
	 *                           another committing run holds the lock (lock()), or the batch lost it (assert_lock_held())
	 */
	public function process( string $phase, int $offset, int $limit, bool $commit ): array {
		$limit = max( 1, $limit );
		$acc   = [
			'processed' => 0, 'created' => 0, 'updated' => 0, 'trashed' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0,
			'images'    => [ 'reused' => 0, 'sideloaded' => 0, 'failed' => 0 ],
			'rows'      => [], 'notices' => [], 'total' => 0, 'done' => false,
		];

		[ $matched, $migrated ] = $this->origin_match();
		if ( ! TecRows::same_origin( $matched, $migrated ) ) {
			throw new \RuntimeException( sprintf(
				'This source does not look like the origin of the content already migrated here: only %1$d of %2$d migrated items match it. It identifies as %3$s%4$s. Nothing was changed. Check that this is the right source database; if it really is that site under another address, re-run with --source-is=<that address>.',
				$matched,
				$migrated,
				$this->source->site_url() !== '' ? $this->source->site_url() : '(no siteurl)',
				$this->mostlyFrom !== '' ? '; most of the unmatched items were last written from ' . $this->mostlyFrom : ''
			) );
		}
		if ( $commit ) {
			$this->assert_transactional();
			$this->lockName = $this->lock();
		}

		// Content was already accepted by WordPress on the source site. Without a
		// user who has unfiltered_html (WP-CLI, multisite admins), kses would strip
		// every embed (<iframe>) and script from every description on write.
		$restoreKses = has_filter( 'content_save_pre', 'wp_filter_post_kses' ) !== false;
		kses_remove_filters();
		try {
			match ( $phase ) {
				'terms'     => $this->phase_terms( $offset, $limit, $commit, $acc ),
				'relations' => $this->phase_relations( $offset, $limit, $commit, $acc ),
				'events'    => $this->phase_events( $offset, $limit, $commit, $acc ),
				'removals'  => $this->phase_removals( $offset, $limit, $commit, $acc ),
				default     => throw new \InvalidArgumentException( 'Unknown phase: ' . $phase ),
			};
		} finally {
			if ( $restoreKses ) {
				kses_init_filters();
			}
			if ( $this->lockName !== '' ) {
				global $wpdb;
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lockName ) );
				$this->lockName = '';
			}
		}

		$acc['done'] = $acc['processed'] < $limit || ( $offset + $acc['processed'] ) >= $acc['total'];
		return $acc;
	}

	/**
	 * How many already-migrated items (all kinds) this source is the origin of
	 * (TecRows::is_origin_of: the site recorded as their provenance, or for
	 * items without provenance the same title, or slug and date):
	 * [matched, migrated]. Computed once per instance.
	 *
	 * @return array{0:int,1:int}
	 */
	public function origin_match(): array {
		if ( $this->origin === null ) {
			global $wpdb;
			$identity = $this->source->site_url();
			$matched  = 0;
			$migrated = 0;
			$others   = [];
			foreach ( self::KINDS as $kind => $cfg ) {
				$rows = $this->site_rows( $wpdb->prepare(
					"SELECT p.post_title, p.post_name, p.post_date_gmt, m.meta_value AS tec_id, COALESCE( pv.meta_value, '' ) AS provenance
					 FROM {$wpdb->posts} p
					 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					 LEFT JOIN {$wpdb->postmeta} pv ON pv.post_id = p.ID AND pv.meta_key = %s
					 WHERE p.post_type = %s",
					$cfg['key'],
					self::PROVENANCE_KEY,
					$cfg['post_type']
				) );
				if ( $rows === [] ) {
					continue;
				}
				$source = $this->source->identities( $kind, array_map( static fn( array $r ): int => (int) $r['tec_id'], $rows ) );
				foreach ( $rows as $r ) {
					++$migrated;
					$here = [ 'title' => (string) $r['post_title'], 'slug' => (string) $r['post_name'], 'date_gmt' => (string) $r['post_date_gmt'] ];
					if ( TecRows::is_origin_of( $identity, (string) $r['provenance'], $here, $source[ (int) $r['tec_id'] ] ?? null ) ) {
						++$matched;
					} elseif ( TecRows::from_other_source( (string) $r['provenance'], $identity ) ) {
						$others[ (string) $r['provenance'] ] = ( $others[ (string) $r['provenance'] ] ?? 0 ) + 1;
					}
				}
			}
			arsort( $others );
			$this->origin     = [ $matched, $migrated ];
			$this->mostlyFrom = (string) array_key_first( $others );
		}
		return $this->origin;
	}

	/**
	 * The caution to show before a run once The Events Calendar is inactive and
	 * something was migrated, or ''. After cutover TEC's tables stay behind, and
	 * a run from them re-creates events deleted in SKM and overwrites SKM edits.
	 * Meaningful only when the source is this site's own database.
	 */
	public function post_cutover_warning(): string {
		return ! class_exists( 'Tribe__Events__Main' ) && $this->origin_match()[1] > 0
			? "The Events Calendar is no longer active. Migrating again re-creates events that were deleted here and overwrites edits made here since with older Events Calendar data. Only run it if that's what you want."
			: '';
	}

	/** SKM post for a source item, in any status including trash, or 0. Throws if the lookup fails. */
	public function find( string $kind, int $tecId ): int {
		if ( $tecId <= 0 || ! isset( self::KINDS[ $kind ] ) ) {
			return 0;
		}
		return (int) ( $this->lookup( $kind, $tecId )['ID'] ?? 0 );
	}

	/**
	 * Permanently delete a batch of events migrated FROM THIS SOURCE. Kept from
	 * the CSV importer's "Delete all imported events", an explicit admin action
	 * for a clean re-run, with the same guarantees as the rest of the migration:
	 * hand-created events, events another source site wrote, and legacy items
	 * with no recorded source are never touched (source identity), and a batch
	 * holds the migration lock, so it cannot run while a migration does.
	 *
	 * @return array{deleted:int, remaining:int, done:bool}
	 * @throws \RuntimeException when another run holds the lock, or a read fails
	 */
	public function delete_imported_batch( int $limit ): array {
		global $wpdb;
		$lock = $this->lock();
		try {
			$deleted = 0;
			foreach ( array_slice( $this->own_migrated_events(), 0, $limit ) as $id ) {
				if ( wp_delete_post( $id, true ) ) {
					++$deleted;
				}
			}
			$remaining = count( $this->own_migrated_events() );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return [ 'deleted' => $deleted, 'remaining' => $remaining, 'done' => $remaining === 0 ];
	}

	/**
	 * IDs of events (any status, including trash) whose recorded provenance is
	 * this source. A checked read: a failed query must not look like "none left".
	 *
	 * @return list<int>
	 */
	private function own_migrated_events(): array {
		global $wpdb;
		$rows = $this->site_rows( $wpdb->prepare(
			"SELECT p.ID, pv.meta_value AS provenance
			 FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} src ON src.post_id = p.ID AND src.meta_key = %s
			 JOIN {$wpdb->postmeta} pv ON pv.post_id = p.ID AND pv.meta_key = %s
			 WHERE p.post_type = 'skm_event' AND p.post_status IN ('publish','pending','draft','future','private','trash')
			 ORDER BY p.ID",
			self::KINDS['event']['key'],
			self::PROVENANCE_KEY
		) );
		$site = $this->source->site_url();
		$ids  = [];
		foreach ( $rows as $r ) {
			$recorded = (string) $r['provenance'];
			if ( $recorded !== '' && ! TecRows::from_other_source( $recorded, $site ) ) {
				$ids[ (int) $r['ID'] ] = (int) $r['ID'];
			}
		}
		return array_values( $ids );
	}

	/**
	 * The SKM copy of a source item (any status including trash) with what the
	 * update decision needs, or null. A checked read: get_posts() would turn a
	 * failed query into "not migrated yet", and the create path would then
	 * write a second copy.
	 *
	 * @return array{ID:string,post_status:string,post_modified_gmt:string,post_title:string,post_name:string,post_date_gmt:string,state:string,stamp:string,provenance:string}|null
	 * @throws \RuntimeException when the lookup fails
	 */
	private function lookup( string $kind, int $tecId ): ?array {
		global $wpdb;
		$rows = $this->site_rows( $wpdb->prepare(
			"SELECT p.ID, p.post_status, p.post_modified_gmt, p.post_title, p.post_name, p.post_date_gmt,
			        COALESCE( st.meta_value, '' ) AS state, COALESCE( md.meta_value, '' ) AS stamp, COALESCE( pv.meta_value, '' ) AS provenance
			 FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} src ON src.post_id = p.ID AND src.meta_key = %s AND src.meta_value = %s
			 LEFT JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s
			 LEFT JOIN {$wpdb->postmeta} md ON md.post_id = p.ID AND md.meta_key = %s
			 LEFT JOIN {$wpdb->postmeta} pv ON pv.post_id = p.ID AND pv.meta_key = %s
			 WHERE p.post_type = %s AND p.post_status IN ('publish','pending','draft','future','private','trash')
			 ORDER BY p.ID LIMIT 1",
			self::KINDS[ $kind ]['key'],
			(string) $tecId,
			self::STATE_KEY,
			self::MODIFIED_KEY,
			self::PROVENANCE_KEY,
			self::KINDS[ $kind ]['post_type']
		) );
		return $rows[0] ?? null;
	}

	private function phase_terms( int $offset, int $limit, bool $commit, array &$acc ): void {
		$terms        = $this->source->terms();
		$acc['total'] = count( $terms );
		foreach ( array_slice( $terms, $offset, $limit ) as $term ) {
			++$acc['processed'];
			try {
				$r = $commit
					? $this->atomic( fn() => $this->terms->sync( $term, true ) )
					: $this->terms->sync( $term, false );
				$r['warnings'] = array_merge( $r['warnings'], $this->take_foreign_warnings() );
			} catch ( \Throwable $e ) {
				if ( $e->getCode() === self::LOCK_LOST ) {
					throw $e;
				}
				$this->terms = new TermMirror( $this->source->site_url() ); // its lookup cache may name a rolled-back term
				$r           = [ 'action' => 'error', 'term_id' => 0, 'warnings' => [ $e->getMessage() ] ];
			}
			++$acc[ $r['action'] === 'error' ? 'errors' : $r['action'] ];
			$acc['rows'][] = [
				'kind'     => $term['taxonomy'] === 'post_tag' ? 'tag' : 'category',
				'tec_id'   => (int) $term['term_id'],
				'title'    => (string) $term['name'],
				'action'   => $r['action'],
				'warnings' => $r['warnings'],
			];
		}
	}

	private function phase_relations( int $offset, int $limit, bool $commit, array &$acc ): void {
		$work         = $this->source->relation_work();
		$acc['total'] = count( $work );
		foreach ( $this->source->relation_rows( array_slice( $work, $offset, $limit ) ) as $item ) {
			++$acc['processed'];
			$acc['rows'][] = $this->migrate_item( $item['kind'], $item['row'], $commit, $acc );
		}
	}

	private function phase_events( int $offset, int $limit, bool $commit, array &$acc ): void {
		$acc['total'] = $this->source->count_events();
		foreach ( $this->source->event_rows( $offset, $limit ) as $row ) {
			++$acc['processed'];
			$acc['rows'][] = $this->migrate_item( 'event', $row, $commit, $acc );
		}
	}

	private function phase_removals( int $offset, int $limit, bool $commit, array &$acc ): void {
		[ $items, $notices ] = $this->removal_plan();
		$reversible          = TecRows::trash_is_reversible( (int) EMPTY_TRASH_DAYS );
		if ( ! $reversible && $items !== [] ) {
			$notices[] = 'Trash is disabled on this site (EMPTY_TRASH_DAYS is 0), so trashing would delete permanently. Nothing was removed; remove these items by hand if that is intended.';
		}
		$acc['total']   = count( $items );
		$acc['notices'] = $notices;
		foreach ( array_slice( $items, $offset, $limit ) as $item ) {
			++$acc['processed'];
			$report = [ 'kind' => $item['kind'], 'tec_id' => $item['tec_id'], 'title' => $item['title'], 'post_id' => $item['post_id'], 'reason' => $item['reason'], 'warnings' => [] ];
			if ( $item['status'] === 'trash' ) {
				++$acc['unchanged'];
				$acc['rows'][] = [ 'action' => 'unchanged' ] + $report;
				continue;
			}
			if ( ! $reversible ) {
				++$acc['skipped'];
				$acc['rows'][] = [ 'action' => 'skipped', 'reason' => 'trash is disabled on this site' ] + $report;
				continue;
			}
			if ( $commit ) {
				try {
					$this->atomic( static function () use ( $item ): void {
						if ( ! wp_trash_post( $item['post_id'] ) ) {
							throw new \RuntimeException( 'Could not move to the trash.' );
						}
					} );
				} catch ( \Throwable $e ) {
					if ( $e->getCode() === self::LOCK_LOST ) {
						throw $e;
					}
					++$acc['errors'];
					$acc['rows'][] = [ 'action' => 'error', 'error' => $e->getMessage() ] + $report;
					continue;
				}
			}
			++$acc['trashed'];
			$acc['rows'][] = [ 'action' => 'trashed', 'warnings' => $this->take_foreign_warnings() ] + $report;
		}
	}

	/**
	 * SKM items to remove: their source is trashed, or missing (within the
	 * per-kind limit), and they were last written from THIS source or from no
	 * recorded source (the old CSV importer). Another source's lack of an item
	 * proves nothing (e.g. a dev site synced from a production snapshot, then
	 * run against its own older TEC tables).
	 *
	 * A live copy with no recorded source is trashed because its source is
	 * TRASHED only if legacy_status() says it matches that source record by
	 * content: a shared ID alone is a coincidence, and the source record's status
	 * says nothing about an unrelated SKM item that happens to carry its ID.
	 * Any other answer (a mismatch, or a record gone since the status read) leaves
	 * it alone, with a notice. A copy already in the trash is not checked: nothing
	 * is left to decide, and WordPress renames a trashed post's slug
	 * ("...__trashed"), so a copy that matched by slug and date would stop
	 * matching the moment this run trashes it. An item whose source record is
	 * MISSING from the source altogether cannot be content-checked, so it stays
	 * a candidate under the per-kind limit.
	 *
	 * Already-trashed copies stay in the list (reported 'unchanged') so batch
	 * offsets stay stable while earlier batches trash items; they don't count
	 * toward the limit, so it can't flip mid-run or fill up over the years.
	 *
	 * @return array{0:list<array{kind:string,post_id:int,tec_id:int,title:string,status:string,reason:string}>,1:list<string>}
	 */
	private function removal_plan(): array {
		global $wpdb;
		$here    = $this->source->site_url();
		$items   = [];
		$notices = [];
		foreach ( self::KINDS as $kind => $cfg ) {
			$migrated = $this->site_rows( $wpdb->prepare(
				"SELECT p.ID, p.post_status, p.post_title, p.post_name, p.post_date_gmt, m.meta_value AS tec_id, COALESCE( s.meta_value, '' ) AS provenance
				 FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
				 WHERE p.post_type = %s ORDER BY p.ID",
				$cfg['key'],
				self::PROVENANCE_KEY,
				$cfg['post_type']
			) );
			if ( $migrated === [] ) {
				continue;
			}
			$source    = $this->source->statuses( $kind );
			$trashed   = [];
			$missing   = [];
			$elsewhere = 0;
			$unmatched = 0;
			foreach ( $migrated as $r ) {
				$srcStatus = $source[ (int) $r['tec_id'] ] ?? null;
				if ( $srcStatus !== null && $srcStatus !== 'trash' ) {
					continue; // live in the source
				}
				if ( TecRows::from_other_source( (string) $r['provenance'], $here ) ) {
					++$elsewhere;
					continue;
				}
				if ( $srcStatus === 'trash' && (string) $r['provenance'] === '' && $r['post_status'] !== 'trash'
					&& $this->legacy_status( $kind, (int) $r['tec_id'], $r ) !== 'match' ) {
					++$unmatched;
					continue;
				}
				$item = [ 'kind' => $kind, 'post_id' => (int) $r['ID'], 'tec_id' => (int) $r['tec_id'], 'title' => (string) $r['post_title'], 'status' => (string) $r['post_status'] ];
				if ( $srcStatus === 'trash' ) {
					$trashed[] = $item + [ 'reason' => 'trashed in The Events Calendar' ];
				} else {
					$missing[] = $item + [ 'reason' => 'deleted in The Events Calendar' ];
				}
			}
			if ( $elsewhere > 0 ) {
				$notices[] = sprintf( '%1$d migrated %2$s item(s) were last written from a different source, which this source cannot speak for, so they were left alone.', $elsewhere, $kind );
			}
			if ( $unmatched > 0 ) {
				$notices[] = sprintf( '%1$d migrated %2$s item(s) have no recorded source and could not be matched to the trashed source record with their ID, so they were left alone.', $unmatched, $kind );
			}
			$pending = count( array_filter( $missing, static fn( array $i ): bool => $i['status'] !== 'trash' ) );
			if ( $pending > 0 && ! TecRows::allow_missing_removals( $pending, count( $migrated ) ) ) {
				$notices[] = sprintf(
					'%1$d of %2$d migrated %3$s item(s) have no record in the source: more than 10%%, so none of them were trashed. Trash them by hand if they really were deleted.',
					$pending,
					count( $migrated ),
					$kind
				);
				$missing = array_values( array_filter( $missing, static fn( array $i ): bool => $i['status'] === 'trash' ) );
			}
			$items = array_merge( $items, $trashed, $missing );
		}
		return [ $items, $notices ];
	}

	/**
	 * Map and create (or report) one source item. A write failure rolls the item
	 * back and becomes an 'error' row; the batch carries on, unless the batch
	 * lost its lock (LOCK_LOST): that stops it.
	 *
	 * @param array<string,string> $row
	 * @return array<string,mixed>
	 */
	private function migrate_item( string $kind, array $row, bool $commit, array &$acc ): array {
		$report = [ 'kind' => $kind, 'tec_id' => (int) ( $row['ID'] ?? 0 ), 'title' => (string) ( $row['Title'] ?? '' ), 'action' => '', 'warnings' => [] ];
		try {
			$prepared           = $this->map( $kind, $row );
			$report['warnings'] = $prepared['warnings'];
			if ( ! $prepared['importable'] ) {
				++$acc['skipped'];
				return [ 'action' => 'skipped', 'reason' => $prepared['skip_reason'] ] + $report;
			}
			// Checked: a failed lookup throws here (an 'error' row), never "not migrated yet".
			$existing = $this->lookup( $kind, (int) $prepared['tec_id'] );
			if ( $existing !== null ) {
				return $this->existing_item( $kind, $existing, $prepared, $row, $commit, $acc, $report );
			}
			if ( ! $commit ) {
				++$acc['created'];
				if ( $kind === 'event' ) {
					$this->count_image( $this->thumbnail_plan( 0, $prepared, $row ), $acc );
				}
				return [ 'action' => 'created' ] + $report;
			}
			[ $postId, $warnings, $image ] = $this->atomic( fn() => $this->create( $kind, $prepared, $row ) );
			++$acc['created'];
			$this->count_image( $image, $acc );
			return [ 'action' => 'created', 'post_id' => $postId, 'needs_retry' => $this->needs_retry( $postId ), 'warnings' => array_merge( $warnings, $this->take_foreign_warnings() ) ] + $report;
		} catch ( \Throwable $e ) {
			if ( $e->getCode() === self::LOCK_LOST ) {
				throw $e;
			}
			++$acc['errors'];
			return [ 'action' => 'error', 'error' => $e->getMessage() ] + $report;
		}
	}

	/**
	 * An item that was already migrated: update it in place when TEC changed it
	 * since the stored stamp, or when its last write was incomplete ('retry'). A
	 * copy in the trash is restored only then (untrashing in TEC bumps the source
	 * stamp); one trashed here while TEC is unchanged stays trashed, so a re-run
	 * after cutover can't undo SKM-side deletions with stale TEC content. Never
	 * when another source site wrote it last: only that site may change it. Nor
	 * when it has no recorded source (the old CSV importer) and does not match
	 * this source's record with that ID by content (legacy_status()): a shared
	 * ID alone is a coincidence. Both are skipped with a reason, in preview and
	 * commit alike. The content match is checked only when an update is due, so
	 * an unchanged legacy item reports 'unchanged' without a source read.
	 * Every input comes from the checked lookup() row.
	 *
	 * @param array<string,string> $item     lookup() row
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @param array<string,mixed>  $report
	 * @return array<string,mixed>
	 */
	private function existing_item( string $kind, array $item, array $prepared, array $row, bool $commit, array &$acc, array $report ): array {
		$postId = (int) $item['ID'];
		if ( TecRows::from_other_source( $item['provenance'], $this->source->site_url() ) ) {
			++$acc['skipped'];
			return [ 'action' => 'skipped', 'post_id' => $postId, 'reason' => sprintf( 'last written from %1$s; this source is %2$s', $item['provenance'], $this->source->site_url() ) ] + $report;
		}
		$trashed = $item['post_status'] === 'trash';
		$retry   = $item['state'] === self::STATE_RETRY;
		$stale   = TecRows::needs_update( (string) ( $row['modified_gmt'] ?? '' ), $item['stamp'], $item['post_modified_gmt'], $retry ); // true on retry
		if ( ! $stale ) { // a copy trashed here stays trashed too
			++$acc['unchanged'];
			return [ 'action' => 'unchanged', 'post_id' => $postId ] + $report;
		}
		// Only now, with a write due: this reads the source once per item, and most legacy items are unchanged.
		if ( $item['provenance'] === '' && $this->legacy_status( $kind, (int) $prepared['tec_id'], $item ) === 'mismatch' ) {
			++$acc['skipped'];
			return [ 'action' => 'skipped', 'post_id' => $postId, 'reason' => "no recorded source, and it does not match this source's record with that ID" ] + $report;
		}
		$reason = $trashed ? 'restore from trash' : ( $retry ? 'retry an incomplete write' : 'changed in TEC' );
		if ( ! $commit ) {
			++$acc['updated'];
			return [ 'action' => 'updated', 'post_id' => $postId, 'reason' => $reason ] + $report;
		}
		[ $warnings, $image ] = $this->atomic( fn() => $this->update( $kind, $postId, $prepared, $row ) );
		++$acc['updated'];
		$this->count_image( $image, $acc );
		return [ 'action' => 'updated', 'post_id' => $postId, 'reason' => $reason, 'needs_retry' => $this->needs_retry( $postId ), 'warnings' => array_merge( $warnings, $this->take_foreign_warnings() ) ] + $report;
	}

	/** Whether a committed item was saved incomplete (a link or image to finish on the next run). */
	private function needs_retry( int $postId ): bool {
		return (string) get_post_meta( $postId, self::STATE_KEY, true ) === self::STATE_RETRY;
	}

	/**
	 * Overwrite an existing SKM item from its source, keeping the post ID so
	 * RSVPs, homepage picks and other references stay valid. Runs inside atomic().
	 *
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @return array{0:list<string>,1:string} warnings, image outcome
	 */
	private function update( string $kind, int $postId, array $prepared, array $row ): array {
		if ( get_post_status( $postId ) === 'trash' && ! wp_untrash_post( $postId ) ) {
			throw new \RuntimeException( 'Could not restore the item from the trash.' );
		}
		$postarr       = $this->postarr( $kind, $prepared, $row );
		$postarr['ID'] = $postId;
		// wp_update_post() unslashes its input; slash so backslashes survive.
		$result = wp_update_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
		foreach ( self::CLEARABLE[ $kind ] as $name ) {
			if ( ! array_key_exists( $name, $prepared['fields'] ) ) {
				FieldStore::delete( $postId, $name );
			}
		}
		$warnings = $prepared['warnings'];
		$image    = $this->write_body( $kind, 'updated', $postId, $prepared, $row, $warnings );
		return [ array_merge( $warnings, $this->slug_warning( $postId, $row ) ), $image ];
	}

	/** @param array<string,string> $row @return array<string,mixed> */
	private function map( string $kind, array $row ): array {
		return match ( $kind ) {
			'event'     => $this->eventMapper->map( $row ),
			'venue'     => $this->venueMapper->map( $row ),
			'organizer' => $this->organizerMapper->map( $row ),
			'series'    => $this->seriesMapper->map( $row ),
		};
	}

	/**
	 * Run one item's writes as a single transaction: all of it lands, or none.
	 *
	 * Failure is read from the database, not from return values: WordPress's
	 * metadata functions return false for "unchanged" and "failed" alike, and
	 * some failures (a value too long for its column) never raise anything.
	 * Every wpdb call clears $last_error just AFTER the 'query' filter runs, so a
	 * filter that reads it learns whether the PREVIOUS call failed; the last
	 * call is checked after $write returns. A killed process never commits, so
	 * MySQL rolls the item back on its own.
	 *
	 * An error in the item's own tables (WRITE_TABLES) fails the item. Only these
	 * six tables are guaranteed transactional, and an error elsewhere (another
	 * plugin's activity log refusing an over-long description, a core cache
	 * option) says nothing about the item. Those become warnings, read with
	 * take_foreign_warnings(). An error is attributed by what failed:
	 * - the server rejected a query: that query, as WordPress issued it (seen
	 *   first, before other 'query' filters) and as it ran. It is foreign only
	 *   when both name a table and neither names one of the item's;
	 * - wpdb refused a value before running anything (process_fields(): too long,
	 *   invalid text): the table of the insert/update/delete it was preparing,
	 *   which wpdb names through 'pre_get_col_charset'. When that table is not
	 *   known, the error fails the item.
	 * Whatever the table, an error that ends the transaction (TRANSACTION_ENDED:
	 * a deadlock, a lost connection) fails the item at once: the exception is
	 * thrown from the next hook, before its statement runs in autocommit.
	 * Each error is consumed once seen (last_error cleared, as wpdb itself would
	 * on the next query), so a later call can't claim it for another table.
	 *
	 * Reconnecting is off for the item: on a lost connection the server has
	 * already rolled back the open transaction, and wpdb would silently reconnect
	 * and run the rest of the item in autocommit, as orphans of a post that no
	 * longer exists (an image download can idle the connection that long). With
	 * no retries the query fails, or dead_db() stops the process. Between items
	 * reconnecting is on, and a reconnect there loses the batch's lock without a
	 * word, so a committing batch first checks it still holds it
	 * (assert_lock_held()), inside the transaction and before anything is written.
	 *
	 * @template T
	 * @param callable():T $write
	 * @return T
	 */
	private function atomic( callable $write ) {
		global $wpdb;
		$retries                 = $wpdb->reconnect_retries;
		$wpdb->reconnect_retries = 0;
		$held                    = false;
		try {
			if ( $wpdb->query( 'START TRANSACTION' ) === false ) {
				throw new \RuntimeException( 'Could not start a database transaction: ' . $wpdb->last_error );
			}
			// The item's index rows are written inside the transaction; the calendar
			// cache is refreshed only after it ends (released in finally, below).
			EventSync::hold();
			$held = true;
			$this->foreignWarnings = [];
			$hookStack = $GLOBALS['wp_current_filter'] ?? [];
			$itemTable = '/(?<![\w$])(?:' . implode( '|', array_map( static fn( string $t ): string => preg_quote( $wpdb->prefix . $t, '/' ), self::WRITE_TABLES ) ) . ')(?![\w$])/i';
			$fatal     = [];
			$ended     = false;   // the server ended the transaction: no later statement may run
			$current   = '';      // the latest query, as WordPress issued it
			$helper    = null;    // the table of the latest insert/update/replace/delete
			$latest    = 'query'; // which of the two came last
			$observe   = function () use ( $wpdb, $itemTable, &$fatal, &$ended, &$current, &$helper, &$latest ): void {
				$error = (string) $wpdb->last_error;
				if ( $error === '' ) {
					return;
				}
				$wpdb->last_error = '';
				try {
					$errno      = $wpdb->dbh instanceof \mysqli ? mysqli_errno( $wpdb->dbh ) : 0; // still the failed statement's: nothing has run since
					$fromServer = $errno !== 0 && mysqli_error( $wpdb->dbh ) === $error;
				} catch ( \Throwable $e ) {
					$errno      = 0;
					$fromServer = false;
				}
				if ( $fromServer && in_array( $errno, self::TRANSACTION_ENDED, true ) ) {
					// Throw now, before the statement this hook belongs to runs in autocommit.
					$ended   = true;
					$fatal[] = $error;
					throw new \RuntimeException( 'Database error, and the server ended the transaction: ' . $error );
				}
				$ran = $current . "\n" . $wpdb->last_query;
				if ( $fromServer ) {
					// Foreign only when every text of the failed statement names a table, and none names one of ours.
					$texts = array_filter( [ $current, (string) $wpdb->last_query ], static fn( string $q ): bool => $q !== '' );
					$ours  = $texts === [] || preg_match( $itemTable, $ran ) === 1
						|| array_filter( $texts, static fn( string $q ): bool => ! self::names_table( $q ) ) !== [];
				} else {
					// After a query, the refusal may still be that query's (or a helper's that queried column info): count both.
					$ours = $helper === null || preg_match( $itemTable, $latest === 'helper' ? $helper : $helper . "\n" . $ran ) === 1;
				}
				if ( $ours ) {
					$fatal[] = $error;
					return;
				}
				$warning = "A database error outside the item's tables (not part of the item): " . $error;
				if ( ! in_array( $warning, $this->foreignWarnings, true ) ) {
					$this->foreignWarnings[] = $warning;
				}
			};
			$onQuery  = static function ( $query ) use ( $observe, &$ended, &$current, &$latest ) {
				$observe();
				if ( $ended ) {
					return ''; // a caller swallowed the exception: wpdb skips an empty query
				}
				$current = (string) $query;
				$latest  = 'query';
				return $query;
			};
			$onHelper = static function ( $charset, $table ) use ( $observe, &$helper, &$latest ) {
				$observe();
				$helper = (string) $table;
				$latest = 'helper';
				return $charset;
			};
			add_filter( 'query', $onQuery, PHP_INT_MIN );
			add_filter( 'pre_get_col_charset', $onHelper, PHP_INT_MIN, 2 );
			$unwatch = static function () use ( $onQuery, $onHelper ): void {
				remove_filter( 'query', $onQuery, PHP_INT_MIN );
				remove_filter( 'pre_get_col_charset', $onHelper, PHP_INT_MIN );
			};
			try {
				$this->assert_lock_held();
				$result = $write();
				$observe(); // the write's last call: no later call will see it
				if ( $fatal !== [] ) {
					throw new \RuntimeException( 'Database error: ' . $fatal[0] );
				}
			} catch ( \Throwable $e ) {
				$unwatch();
				// A throw from inside a hook leaves that hook "running" (doing_action() true for the rest of the batch).
				$GLOBALS['wp_current_filter'] = $hookStack;
				$this->rollback();
				throw $e;
			}
			$unwatch();
			if ( $wpdb->query( 'COMMIT' ) === false ) {
				$error = $wpdb->last_error;
				$this->rollback();
				throw new \RuntimeException( 'Could not commit the item: ' . $error );
			}
			return $result;
		} finally {
			$wpdb->reconnect_retries = $retries;
			if ( $held ) {
				EventSync::release();
			}
		}
	}

	/** Whether a statement names a table to act on (a FROM, INTO, UPDATE, JOIN or TABLE target), string literals aside. */
	private static function names_table( string $sql ): bool {
		$sql = (string) preg_replace( '/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', "''", $sql );
		return preg_match( '/\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+(?!DUAL\b)[`\w$]/i', $sql ) === 1;
	}

	/** The last atomic() call's failed writes outside the item's tables, handed out once. @return list<string> */
	private function take_foreign_warnings(): array {
		$warnings              = $this->foreignWarnings;
		$this->foreignWarnings = [];
		return $warnings;
	}

	private function rollback(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		wp_cache_flush(); // cached copies of rows the rollback removed or restored
	}

	/** Writing requires transactional (InnoDB) tables, or "all or nothing" would be a lie. */
	private function assert_transactional(): void {
		if ( $this->transactional ) {
			return;
		}
		global $wpdb;
		$names   = array_map( static fn( string $t ): string => $wpdb->prefix . $t, self::WRITE_TABLES );
		$engines = $wpdb->get_col(
			"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", array_map( 'esc_sql', $names ) ) . "')"
		);
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( "Reading this site's database failed: " . $wpdb->last_error );
		}
		if ( count( (array) $engines ) !== count( $names ) || array_diff( array_map( 'strtolower', (array) $engines ), [ 'innodb' ] ) !== [] ) {
			throw new \RuntimeException( 'Migrating needs InnoDB tables (posts, postmeta, terms, term_taxonomy, term_relationships, termmeta) so each item is written all-or-nothing. Convert them first.' );
		}
		$this->transactional = true;
	}

	/**
	 * One committing batch at a time per site: two runs at once (admin and CLI,
	 * two tabs, a re-click while a timed-out batch still runs) could both find no
	 * copy of an item and both create it. A MySQL named lock on this connection,
	 * held for the batch: an item's lookup and its create happen in one process()
	 * call. Lock names are server-wide (shared hosting), so the name is unique per
	 * database and table prefix. Dry runs don't lock.
	 *
	 * @return string the lock name, for RELEASE_LOCK
	 * @throws \RuntimeException when another run holds it, or the lock query fails
	 */
	private function lock(): string {
		global $wpdb;
		$name = 'skm_tec_migrate_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 );
		$got  = $this->site_rows( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0) AS got', $name ) )[0]['got'] ?? null;
		if ( (string) $got !== '1' ) {
			throw new \RuntimeException( 'Another migration is running on this site. Nothing was changed; try again when it finishes.' );
		}
		return $name;
	}

	/**
	 * Throws LOCK_LOST unless this connection still holds the batch's lock (a
	 * committing batch only). Item lookups run in autocommit between items, where
	 * wpdb may reconnect after a dropped connection. The new connection does not
	 * hold the lock, and the server freed it when the old one died, so another run
	 * could take it and create the item this batch just looked up. Called inside
	 * the item's transaction, before its first write, where reconnecting is off: any
	 * loss of the lock stops the batch before it writes again.
	 */
	private function assert_lock_held(): void {
		if ( $this->lockName === '' ) {
			return;
		}
		global $wpdb;
		$held = $this->site_rows( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID() AS held', $this->lockName ) )[0]['held'] ?? null;
		if ( (string) $held !== '1' ) {
			throw new \RuntimeException( 'The migration lock was lost (the database connection was reset or another run took over). This batch stopped before writing anything else; run Migrate again.', self::LOCK_LOST );
		}
	}

	/** A checked read of THIS site's database. @return list<array<string,mixed>> */
	private function site_rows( string $sql ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( "Reading this site's database failed: " . $wpdb->last_error );
		}
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Source IDs that exist and will be migrated, by kind and by source taxonomy.
	 * A link to one of these that doesn't resolve yet is retried; a link to
	 * anything else is dangling in the source itself.
	 *
	 * @return array<string,array<int,true>>
	 */
	private function available(): array {
		if ( $this->available === null ) {
			$a = [ 'venue' => [], 'organizer' => [], 'series' => [], 'tribe_events_cat' => [], 'post_tag' => [] ];
			foreach ( $this->source->relation_work() as $w ) {
				$a[ $w['kind'] ][ (int) $w['id'] ] = true;
			}
			foreach ( $this->source->terms() as $t ) {
				$a[ $t['taxonomy'] ][ (int) $t['term_id'] ] = true;
			}
			$this->available = $a;
		}
		return $this->available;
	}

	/**
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @return array{0:int,1:list<string>,2:string} new post ID, warnings, image outcome
	 */
	private function create( string $kind, array $prepared, array $row ): array {
		$postarr               = $this->postarr( $kind, $prepared, $row );
		$postarr['meta_input'] = [ self::KINDS[ $kind ]['key'] => (string) $prepared['tec_id'] ];
		// wp_insert_post() unslashes its input; slash so backslashes survive.
		$postId = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $postId ) ) {
			throw new \RuntimeException( $postId->get_error_message() );
		}
		$postId   = (int) $postId;
		$warnings = $prepared['warnings'];
		$image    = $this->write_body( $kind, 'created', $postId, $prepared, $row, $warnings );
		return [ $postId, array_merge( $warnings, $this->slug_warning( $postId, $row ) ), $image ];
	}

	/**
	 * wp_insert_post() / wp_update_post() arguments for a mapped item.
	 *
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @return array<string,mixed>
	 */
	private function postarr( string $kind, array $prepared, array $row ): array {
		$postarr = [
			'post_type'   => self::KINDS[ $kind ]['post_type'],
			'post_status' => (string) ( $prepared['post']['post_status'] ?? 'publish' ),
			'post_title'  => wp_strip_all_tags( (string) ( $prepared['post']['post_title'] ?? '' ) ),
			'post_name'   => (string) ( $row['post_name'] ?? '' ),
		];
		if ( $kind === 'event' ) {
			$postarr['post_content'] = (string) ( $prepared['post']['post_content'] ?? '' );
			$postarr['post_excerpt'] = (string) ( $prepared['post']['post_excerpt'] ?? '' );
			if ( (string) ( $prepared['post']['post_date'] ?? '' ) !== '' ) {
				$postarr['post_date'] = (string) $prepared['post']['post_date'];
			}
			// Carry the source's own UTC time; otherwise WordPress derives it from
			// THIS site's timezone, and a mismatch can turn 'publish' into 'future'.
			$gmt = (string) ( $row['date_gmt'] ?? '' );
			if ( $gmt !== '' && $gmt !== '0000-00-00 00:00:00' ) {
				$postarr['post_date_gmt'] = $gmt;
			}
		}
		return $postarr;
	}

	/**
	 * Fields, links, terms and image; the migration hook; EventSync (indexes the
	 * event, the cache flushes); then, LAST, provenance, the source
	 * stamp and the state. Runs inside atomic(): any failure rolls it all back.
	 *
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @param list<string>         $warnings
	 * @return string image outcome
	 */
	private function write_body( string $kind, string $action, int $postId, array $prepared, array $row, array &$warnings ): string {
		foreach ( $prepared['fields'] as $name => $value ) {
			FieldStore::set( $postId, $name, $value ); // slashes for update_metadata() itself
		}
		$complete = true;
		$image    = 'none';
		if ( $kind === 'event' ) {
			$complete = $this->link_event( $postId, $prepared, $warnings ) && $complete;
			$complete = $this->assign_terms( $postId, $row, $warnings ) && $complete;
			$image    = $this->apply_thumbnail( $postId, $prepared, $row, $warnings );
			$complete = $image !== 'failed' && $complete;
		}
		// Site-specific extras, inside the transaction and before completion: a
		// callback that fails rolls the item back and the next run repeats it.
		do_action( 'skm_events_tec_migrated', $postId, (int) $prepared['tec_id'], $kind, $action, $this->source );
		// Index the event and refresh the calendar cache inside the transaction.
		EventSync::after_write( $postId );
		update_post_meta( $postId, self::PROVENANCE_KEY, $this->source->site_url() );
		update_post_meta( $postId, self::MODIFIED_KEY, (string) ( $row['modified_gmt'] ?? '' ) );
		update_post_meta( $postId, self::STATE_KEY, $complete ? self::STATE_COMPLETE : self::STATE_RETRY );
		return $image;
	}

	/**
	 * @param array<string,mixed> $prepared
	 * @param list<string>        $warnings
	 * @return bool false when a link must be retried (see linkable())
	 */
	private function link_event( int $postId, array $prepared, array &$warnings ): bool {
		$complete = true;
		$links    = [];
		foreach ( [ 'venue' => 'venue_tec_ids', 'organizer' => 'org_tec_ids' ] as $kind => $key ) {
			$links[ $kind ] = [];
			foreach ( (array) ( $prepared[ $key ] ?? [] ) as $tecId ) {
				$id = $this->linkable( $kind, (int) $tecId, $warnings, $complete );
				if ( $id > 0 && ! in_array( $id, $links[ $kind ], true ) ) {
					$links[ $kind ][] = $id;
				}
			}
		}
		FieldStore::set( $postId, 'venues', $links['venue'] );
		FieldStore::set( $postId, 'organizers', $links['organizer'] );
		// The full source lists, for reconciliation. Distinct from the single-ID
		// keys on the venue/organizer posts themselves.
		update_post_meta( $postId, '_skm_import_src_venue_ids', implode( '|', (array) ( $prepared['venue_tec_ids'] ?? [] ) ) );
		update_post_meta( $postId, '_skm_import_src_org_ids', implode( '|', (array) ( $prepared['org_tec_ids'] ?? [] ) ) );
		$seriesTec = (int) $this->series->series_id_for_event( (string) $prepared['tec_id'] );
		$seriesId  = $seriesTec > 0 ? $this->linkable( 'series', $seriesTec, $warnings, $complete ) : 0;
		FieldStore::set( $postId, 'series', $seriesId > 0 ? $seriesId : '' );
		return $complete;
	}

	/**
	 * @param array<string,string> $row
	 * @param list<string>         $warnings
	 * @return bool false when a term link must be retried (see linkable())
	 */
	private function assign_terms( int $postId, array $row, array &$warnings ): bool {
		$complete = true;
		foreach ( [ 'tribe_events_cat' => 'category_term_ids', 'post_tag' => 'tag_term_ids' ] as $srcTax => $column ) {
			$ids = [];
			foreach ( array_filter( array_map( 'intval', explode( '|', (string) ( $row[ $column ] ?? '' ) ) ) ) as $srcId ) {
				$id = $this->linkable( $srcTax, $srcId, $warnings, $complete );
				if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
			$set = wp_set_object_terms( $postId, $ids, TermMirror::TAXONOMY[ $srcTax ], false );
			if ( is_wp_error( $set ) ) {
				throw new \RuntimeException( $set->get_error_message() );
			}
		}
		return $complete;
	}

	/**
	 * The SKM venue, organizer, series or term an event may link to for a source
	 * ID, or 0 with a warning. Clears $complete (the event is left 'retry') when:
	 * - the item isn't migrated here yet but the source has it: the next run
	 *   links it (unresolved());
	 * - the SKM item with that source ID was last written from a DIFFERENT
	 *   source: it isn't this source's item, so linking it would be a guess.
	 *   It stays unlinked until that's resolved (e.g. with --source-is).
	 * - a venue, organizer or series with NO recorded source doesn't match this
	 *   source's record with that ID (legacy_status()): the same reason.
	 * A link to something the source doesn't have at all is a warning only.
	 *
	 * @param string       $kind     venue|organizer|series, or a TEC taxonomy (tribe_events_cat|post_tag)
	 * @param list<string> $warnings
	 */
	private function linkable( string $kind, int $srcId, array &$warnings, bool &$complete ): int {
		$isTerm = isset( TermMirror::TAXONOMY[ $kind ] );
		$found  = $isTerm
			? $this->terms->lookup( $srcId, TermMirror::TAXONOMY[ $kind ] )
			: $this->lookup( $kind, $srcId );
		if ( $found === null ) {
			$complete = $this->unresolved( $kind, $srcId, $warnings ) && $complete;
			return 0;
		}
		if ( TecRows::from_other_source( (string) $found['provenance'], $this->source->site_url() ) ) {
			$warnings[] = sprintf(
				'%1$s %2$d here was last written from %3$s, not this source (%4$s), so it was not linked; the event will be retried.',
				$this->label( $kind ),
				$srcId,
				$found['provenance'],
				$this->source->site_url()
			);
			$complete = false;
			return 0;
		}
		// Terms need no such check: the terms phase stamps their provenance before events link.
		if ( ! $isTerm && (string) $found['provenance'] === '' ) {
			$legacy = $this->legacy_status( $kind, $srcId, $found );
			if ( $legacy === 'missing' ) {
				$complete = $this->unresolved( $kind, $srcId, $warnings ) && $complete;
				return 0;
			}
			if ( $legacy === 'mismatch' ) {
				$warnings[] = sprintf(
					'%1$s %2$d here has no recorded source and does not match this source\'s %3$s %2$d, so it was not linked; the event will be retried.',
					$this->label( $kind ),
					$srcId,
					$kind
				);
				$complete = false;
				return 0;
			}
		}
		return (int) ( $found['term_id'] ?? $found['ID'] );
	}

	/**
	 * Whether a legacy SKM item (no recorded provenance: written by the old CSV
	 * importer) is this source's record with that ID. A shared ID alone is a
	 * coincidence: another site's IDs overlap freely. So it counts only when the
	 * source's record matches it by content (TecRows::same_item: same title, or
	 * same slug and the same non-zero publish date).
	 *
	 * @param array<string,string> $item a row with post_title, post_name and post_date_gmt (lookup() or removal_plan())
	 * @return string 'match' | 'missing' (no source record of this kind) | 'mismatch'
	 * @throws \RuntimeException when the source read fails
	 */
	private function legacy_status( string $kind, int $srcId, array $item ): string {
		$source = $this->source->identities( $kind, [ $srcId ] )[ $srcId ] ?? null;
		if ( $source === null ) {
			return 'missing';
		}
		// WordPress appends "__trashed" to a trashed post's slug; compare the slug it had, or a trashed copy could never match by slug.
		$slug = (string) preg_replace( '/__trashed$/', '', (string) $item['post_name'] );
		$here = [ 'title' => (string) $item['post_title'], 'slug' => $slug, 'date_gmt' => (string) $item['post_date_gmt'] ];
		return TecRows::same_item( $here, $source ) ? 'match' : 'mismatch';
	}

	/**
	 * A link that didn't resolve. If the source has the item, it just isn't
	 * migrated here yet (its own write failed): returns false so the event is
	 * left 'retry' and linked on the next run. If the source doesn't have it,
	 * no retry can help: a warning only.
	 *
	 * @param list<string> $warnings
	 */
	private function unresolved( string $kind, int $srcId, array &$warnings ): bool {
		if ( isset( $this->available()[ $kind ][ $srcId ] ) ) {
			$warnings[] = sprintf( '%s %d is not migrated yet; it will be linked on the next run.', $this->label( $kind ), $srcId );
			return false;
		}
		$warnings[] = sprintf( '%s %d is not in the source, so it could not be linked.', $this->label( $kind ), $srcId );
		return true;
	}

	private function label( string $kind ): string {
		return ucfirst( [ 'tribe_events_cat' => 'category', 'post_tag' => 'tag' ][ $kind ] ?? $kind );
	}

	/**
	 * What to do with the featured image: 'none' (no source image), 'unchanged',
	 * 'remove', 'reuse' (the same file is already in this media library), 'sideload'.
	 *
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 */
	private function thumbnail_plan( int $postId, array $prepared, array $row ): string {
		$file    = (string) ( $row['thumbnail_file'] ?? '' );
		$current = $postId > 0 ? (int) get_post_thumbnail_id( $postId ) : 0;
		if ( $file === '' ) {
			return $current > 0 ? 'remove' : 'none';
		}
		if ( $current > 0 && ( (string) get_post_meta( $current, '_wp_attached_file', true ) === $file
			|| (string) get_post_meta( $current, self::SOURCE_FILE_KEY, true ) === $file ) ) {
			return 'unchanged';
		}
		$thumbId = (int) ( $prepared['thumb_id'] ?? 0 );
		// Reuse only when THIS site's attachment with that ID is the same file: a
		// snapshot's attachment IDs can belong to different media here.
		if ( $thumbId > 0 && get_post_type( $thumbId ) === 'attachment'
			&& (string) get_post_meta( $thumbId, '_wp_attached_file', true ) === $file ) {
			return 'reuse';
		}
		return 'sideload';
	}

	/**
	 * @param array<string,mixed>  $prepared
	 * @param array<string,string> $row
	 * @param list<string>         $warnings
	 * @return string the plan carried out, or 'failed'
	 */
	private function apply_thumbnail( int $postId, array $prepared, array $row, array &$warnings ): string {
		$plan = $this->thumbnail_plan( $postId, $prepared, $row );
		if ( $plan === 'remove' ) {
			delete_post_thumbnail( $postId );
		} elseif ( $plan === 'reuse' ) {
			set_post_thumbnail( $postId, (int) $prepared['thumb_id'] );
		} elseif ( $plan === 'sideload' && ! $this->sideload( (string) ( $prepared['image_url'] ?? '' ), $postId, (string) ( $row['thumbnail_file'] ?? '' ) ) ) {
			$warnings[] = 'Featured image could not be attached (' . ( $row['thumbnail_file'] ?? '' ) . '); it will be retried on the next run.';
			return 'failed';
		}
		return $plan;
	}

	private function count_image( string $plan, array &$acc ): void {
		$key = [ 'reuse' => 'reused', 'sideload' => 'sideloaded', 'failed' => 'failed' ][ $plan ] ?? '';
		if ( $key !== '' ) {
			++$acc['images'][ $key ];
		}
	}

	/** Download $url into the media library and make it the featured image; $sourceFile is recorded on the attachment (SOURCE_FILE_KEY). */
	private function sideload( string $url, int $postId, string $sourceFile ): bool {
		if ( $url === '' ) {
			return false;
		}
		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$id = media_sideload_image( $url, $postId, null, 'id' );
		if ( is_wp_error( $id ) ) {
			return false;
		}
		update_post_meta( (int) $id, self::SOURCE_FILE_KEY, $sourceFile ); // inside the item's transaction: a rollback removes it with the item
		return (bool) set_post_thumbnail( $postId, (int) $id );
	}

	/** @param array<string,string> $row @return list<string> */
	private function slug_warning( int $postId, array $row ): array {
		$want = (string) ( $row['post_name'] ?? '' );
		$got  = (string) get_post_field( 'post_name', $postId );
		return ( $want !== '' && $got !== $want ) ? [ sprintf( "Slug '%s' was taken; saved as '%s'.", $want, $got ) ] : [];
	}
}
