<?php
declare( strict_types = 1 );

namespace SkmEvents\Migrate;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Read-only access to The Events Calendar's data in a WordPress database: the
 * site's own, or another database on the same server (a production snapshot).
 *
 * Raw SQL only: get_post_meta(), get_the_terms() and friends read the SITE's
 * tables and need TEC's taxonomy registered (the old exporter silently dropped
 * every category once TEC was deactivated). Every query is checked: a failed
 * read throws, because read as "no rows" it would clear fields or look like
 * deletions.
 */
final class TecSource {

	public const POST_TYPES = [
		'event'     => 'tribe_events',
		'venue'     => 'tribe_venue',
		'organizer' => 'tribe_organizer',
		'series'    => 'tribe_event_series',
	];

	/** Statuses the mappers import. Trash is handled by removals; auto-draft is noise. */
	private const IMPORTABLE_SQL = "'publish','draft','pending','private','future'";

	private const POST_COLUMNS = 'ID, post_title, post_content, post_excerpt, post_date, post_date_gmt, post_status, post_name, post_modified_gmt, menu_order';

	private ?string $siteUrl     = null;
	private ?string $uploadsBase = null;

	public function __construct( private \wpdb $db, private string $prefix ) {}

	/** The site's own database. */
	public static function for_site(): self {
		global $wpdb;
		return new self( $wpdb, $wpdb->prefix );
	}

	/**
	 * Another database on the site's MySQL server, opened with the site's own
	 * credentials. For WP-CLI dev use, e.g. a production snapshot loaded beside a
	 * local site, so its events can be synced without replacing the local DB.
	 *
	 * @throws \InvalidArgumentException|\RuntimeException
	 */
	public static function for_database( string $name, string $prefix = '' ): self {
		global $wpdb;
		if ( ! TecRows::valid_db_name( $name ) ) {
			throw new \InvalidArgumentException( "Invalid database name: $name" );
		}
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = %s', $name ) );
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Reading the site database failed: ' . $wpdb->last_error );
		}
		if ( $exists !== $name ) {
			throw new \RuntimeException( "Database not found: $name" );
		}
		$db = new \wpdb( DB_USER, DB_PASSWORD, $name, DB_HOST );
		if ( empty( $db->ready ) ) {
			throw new \RuntimeException( "Could not connect to database: $name" );
		}
		if ( $prefix === '' ) {
			// Every read here goes through the checked helpers: a failed read must throw, never drop a table from the candidates.
			$probe      = new self( $db, '' );
			$candidates = [];
			// Only tables that look like options tables (an option_name column), so unrelated plugin tables ending in "options" are never queried.
			$tables = $probe->col( $db->prepare(
				'SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND COLUMN_NAME = %s AND TABLE_NAME LIKE %s',
				$name,
				'option_name',
				'%' . $db->esc_like( 'options' )
			) );
			foreach ( $tables as $table ) {
				if ( preg_match( '/^[A-Za-z0-9_]+$/D', $table )
					&& (int) $probe->value( "SELECT COUNT(*) FROM `$table` WHERE option_name = 'siteurl'" ) > 0 ) {
					$candidates[] = $table;
				}
			}
			$prefix = (string) TecRows::detect_prefix( $candidates );
		}
		if ( ! TecRows::valid_prefix( $prefix ) ) {
			throw new \InvalidArgumentException( "Could not determine a valid table prefix for $name; pass --source-prefix." );
		}
		return new self( $db, $prefix );
	}

	/** True when the source has a posts table with at least one TEC event. */
	public function is_available(): bool {
		$table = $this->prefix . 'posts';
		if ( $this->value( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) !== $table ) {
			return false;
		}
		return (int) $this->value( "SELECT COUNT(*) FROM {$this->t( 'posts' )} WHERE post_type = 'tribe_events'" ) > 0;
	}

	public function count_events(): int {
		return (int) $this->value(
			"SELECT COUNT(*) FROM {$this->t( 'posts' )} WHERE post_type = 'tribe_events' AND post_status IN (" . self::IMPORTABLE_SQL . ')'
		);
	}

	/** @return list<array<string,string>> importable events, ordered by ID */
	public function event_rows( int $offset, int $limit ): array {
		$posts = $this->rows( $this->db->prepare(
			'SELECT ' . self::POST_COLUMNS . " FROM {$this->t( 'posts' )}
			 WHERE post_type = 'tribe_events' AND post_status IN (" . self::IMPORTABLE_SQL . ')
			 ORDER BY ID LIMIT %d OFFSET %d',
			$limit,
			$offset
		) );
		return $this->shape( $posts, true );
	}

	/**
	 * Venues, organizers and series referenced by an importable event and
	 * themselves importable (not trashed) in the source, ordered venue ->
	 * organizer -> series, each by ID. Orphans (referenced by nothing, or only by
	 * trashed events) are not migrated. A trashed one is left out too: it is never
	 * migrated, so an event linking it gets a "not in the source" warning, not a
	 * retry that no run could complete (Migrator::available()).
	 *
	 * @return list<array{kind:string,id:int}>
	 */
	public function relation_work(): array {
		$posts = $this->t( 'posts' );
		$refs  = $this->rows(
			"SELECT DISTINCT m.meta_key, m.meta_value FROM {$this->t( 'postmeta' )} m
			 JOIN $posts p ON p.ID = m.post_id AND p.post_type = 'tribe_events' AND p.post_status IN (" . self::IMPORTABLE_SQL . ")
			 WHERE m.meta_key IN ('_EventVenueID','_EventOrganizerID') AND m.meta_value NOT IN ('', '0')"
		);
		$ids = [ 'venue' => [], 'organizer' => [], 'series' => [] ];
		foreach ( $refs as $r ) {
			$ids[ $r['meta_key'] === '_EventVenueID' ? 'venue' : 'organizer' ][] = (int) $r['meta_value'];
		}
		$events = array_flip( array_map( 'intval', $this->col(
			"SELECT ID FROM $posts WHERE post_type = 'tribe_events' AND post_status IN (" . self::IMPORTABLE_SQL . ')'
		) ) );
		foreach ( $this->series_pairs() as [ $event, $series ] ) {
			if ( isset( $events[ (int) $event ] ) ) {
				$ids['series'][] = (int) $series;
			}
		}

		$work = [];
		foreach ( $ids as $kind => $list ) {
			$list = array_values( array_unique( array_filter( $list ) ) );
			if ( $list === [] ) {
				continue;
			}
			$present = $this->col( $this->db->prepare(
				"SELECT ID FROM $posts WHERE post_type = %s AND post_status IN (" . self::IMPORTABLE_SQL . ") AND ID IN ({$this->in_ints( $list )}) ORDER BY ID",
				self::POST_TYPES[ $kind ]
			) );
			foreach ( $present as $id ) {
				$work[] = [ 'kind' => $kind, 'id' => (int) $id ];
			}
		}
		return $work;
	}

	/**
	 * @param list<array{kind:string,id:int}> $work
	 * @return list<array{kind:string,row:array<string,string>}>
	 */
	public function relation_rows( array $work ): array {
		$ids = array_values( array_unique( array_map( static fn( array $w ): int => (int) $w['id'], $work ) ) );
		if ( $ids === [] ) {
			return [];
		}
		$posts = $this->posts_by_id( $ids );
		$meta  = $this->meta_for( $ids );
		$out   = [];
		foreach ( $work as $w ) {
			$id = (int) $w['id'];
			if ( isset( $posts[ $id ] ) ) {
				$out[] = [ 'kind' => (string) $w['kind'], 'row' => TecRows::post_row( $posts[ $id ], $meta[ $id ] ?? [] ) ];
			}
		}
		return $out;
	}

	/** @return list<array{0:string,1:string}> [event_post_id, series_post_id]; [] without TEC Pro's table */
	public function series_pairs(): array {
		$table = $this->prefix . 'tec_series_relationships';
		if ( $this->value( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) !== $table ) {
			return [];
		}
		$rows = $this->rows( "SELECT event_post_id, series_post_id FROM `$table` ORDER BY relationship_id" );
		return array_map( static fn( array $r ): array => [ (string) $r['event_post_id'], (string) $r['series_post_id'] ], $rows );
	}

	/**
	 * Every TEC category, and every post tag attached to at least one TEC event
	 * (tags are shared with blog posts; blog-only tags are not migrated). Parents first.
	 *
	 * @return list<array{term_id:int,taxonomy:string,name:string,slug:string,parent:int,description:string,meta:array<string,list<string>>}>
	 */
	public function terms(): array {
		$rows = $this->rows(
			"SELECT t.term_id, t.name, t.slug, tt.parent, tt.description, tt.taxonomy
			 FROM {$this->t( 'terms' )} t
			 JOIN {$this->t( 'term_taxonomy' )} tt ON tt.term_id = t.term_id
			 WHERE tt.taxonomy = 'tribe_events_cat'
			    OR ( tt.taxonomy = 'post_tag' AND EXISTS (
			         SELECT 1 FROM {$this->t( 'term_relationships' )} r
			         JOIN {$this->t( 'posts' )} p ON p.ID = r.object_id AND p.post_type = 'tribe_events'
			         WHERE r.term_taxonomy_id = tt.term_taxonomy_id ) )"
		);
		if ( $rows === [] ) {
			return [];
		}
		$ids  = array_map( static fn( array $r ): int => (int) $r['term_id'], $rows );
		$meta = [];
		foreach ( $this->rows( "SELECT term_id, meta_key, meta_value FROM {$this->t( 'termmeta' )} WHERE term_id IN ({$this->in_ints( $ids )}) ORDER BY meta_id" ) as $m ) {
			$meta[ (int) $m['term_id'] ][ (string) $m['meta_key'] ][] = (string) $m['meta_value'];
		}
		$terms = [];
		foreach ( $rows as $r ) {
			$id      = (int) $r['term_id'];
			$terms[] = [
				'term_id'     => $id,
				'taxonomy'    => (string) $r['taxonomy'],
				'name'        => (string) $r['name'],
				'slug'        => (string) $r['slug'],
				'parent'      => (int) $r['parent'],
				'description' => (string) $r['description'],
				'meta'        => $meta[ $id ] ?? [],
			];
		}
		return TecRows::parents_first( $terms );
	}

	/** @return array<int,string> source post ID => post_status, for every post of the kind */
	public function statuses( string $kind ): array {
		$out = [];
		foreach ( $this->rows( $this->db->prepare( "SELECT ID, post_status FROM {$this->t( 'posts' )} WHERE post_type = %s", self::POST_TYPES[ $kind ] ) ) as $r ) {
			$out[ (int) $r['ID'] ] = (string) $r['post_status'];
		}
		return $out;
	}

	/**
	 * Title, slug and UTC publish date of the given source IDs of one kind, for
	 * the origin check (TecRows::same_item). IDs of another type are not returned.
	 *
	 * @param list<int> $ids
	 * @return array<int,array{title:string,slug:string,date_gmt:string}>
	 */
	public function identities( string $kind, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = [];
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$sql = $this->db->prepare(
				"SELECT ID, post_title, post_name, post_date_gmt FROM {$this->t( 'posts' )} WHERE post_type = %s AND ID IN ({$this->in_ints( $chunk )})",
				self::POST_TYPES[ $kind ]
			);
			foreach ( $this->rows( $sql ) as $r ) {
				$out[ (int) $r['ID'] ] = [ 'title' => (string) $r['post_title'], 'slug' => (string) $r['post_name'], 'date_gmt' => (string) $r['post_date_gmt'] ];
			}
		}
		return $out;
	}

	/**
	 * The source's identity for provenance: its siteurl option ('' if absent),
	 * unless identify_as() said otherwise.
	 */
	public function site_url(): string {
		return $this->siteUrl ??= $this->option( 'siteurl' );
	}

	/**
	 * Treat this source as the site at $url (CLI --source-is): an explicit
	 * statement that it IS that site under another address, e.g. a snapshot
	 * whose URLs were search-replaced. Items that site last wrote may then be
	 * updated and removed from this source.
	 */
	public function identify_as( string $url ): void {
		$this->siteUrl = $url;
	}

	/** The source site's uploads base URL (for downloading images it has and this site lacks). */
	public function uploads_base(): string {
		// The real siteurl, not identify_as(): files live where this database says.
		return $this->uploadsBase ??= TecRows::uploads_base( $this->option( 'siteurl' ), $this->option( 'upload_url_path' ) );
	}

	private function option( string $name ): string {
		return (string) $this->value( $this->db->prepare( "SELECT option_value FROM {$this->t( 'options' )} WHERE option_name = %s", $name ) );
	}

	// ---- checked query helpers: a failed read must stop the run ----

	/** @return list<array<string,mixed>> */
	private function rows( string $sql ): array {
		$result = $this->db->get_results( $sql, ARRAY_A );
		$this->check();
		return is_array( $result ) ? $result : [];
	}

	/** @return list<string> */
	private function col( string $sql ): array {
		$result = $this->db->get_col( $sql );
		$this->check();
		return array_map( 'strval', is_array( $result ) ? $result : [] );
	}

	private function value( string $sql ): ?string {
		$result = $this->db->get_var( $sql );
		$this->check();
		return $result === null ? null : (string) $result;
	}

	private function check(): void {
		if ( $this->db->last_error !== '' ) {
			throw new \RuntimeException( 'Reading the source database failed: ' . $this->db->last_error );
		}
	}

	private function t( string $table ): string {
		return '`' . $this->prefix . $table . '`';
	}

	/** @param list<int> $ids */
	private function in_ints( array $ids ): string {
		return implode( ',', array_map( 'intval', $ids ) );
	}

	/**
	 * @param list<array<string,mixed>> $posts
	 * @return list<array<string,string>>
	 */
	private function shape( array $posts, bool $withTerms ): array {
		if ( $posts === [] ) {
			return [];
		}
		$ids    = array_map( static fn( array $p ): int => (int) $p['ID'], $posts );
		$meta   = $this->meta_for( $ids );
		$terms  = $withTerms ? $this->term_ids_for( $ids ) : [];
		$thumbs = [];
		foreach ( $ids as $id ) {
			$thumb = (int) ( $meta[ $id ]['_thumbnail_id'][0] ?? 0 );
			if ( $thumb > 0 ) {
				$thumbs[ $id ] = $thumb;
			}
		}
		$files = $this->attached_files( array_values( $thumbs ) );
		$out   = [];
		foreach ( $posts as $p ) {
			$id    = (int) $p['ID'];
			$out[] = TecRows::post_row(
				$p,
				$meta[ $id ] ?? [],
				$terms[ $id ]['tribe_events_cat'] ?? [],
				$terms[ $id ]['post_tag'] ?? [],
				$files[ $thumbs[ $id ] ?? 0 ] ?? '',
				$this->uploads_base()
			);
		}
		return $out;
	}

	/** @param list<int> $ids @return array<int,array<string,list<string>>> */
	private function meta_for( array $ids ): array {
		if ( $ids === [] ) {
			return [];
		}
		$out = [];
		foreach ( $this->rows( "SELECT post_id, meta_key, meta_value FROM {$this->t( 'postmeta' )} WHERE post_id IN ({$this->in_ints( $ids )}) ORDER BY meta_id" ) as $r ) {
			$out[ (int) $r['post_id'] ][ (string) $r['meta_key'] ][] = (string) $r['meta_value'];
		}
		return $out;
	}

	/** @param list<int> $ids @return array<int,array<string,list<int>>> post => taxonomy => term_ids */
	private function term_ids_for( array $ids ): array {
		$out  = [];
		$rows = $this->rows(
			"SELECT tr.object_id, tt.taxonomy, tt.term_id
			 FROM {$this->t( 'term_relationships' )} tr
			 JOIN {$this->t( 'term_taxonomy' )} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 WHERE tr.object_id IN ({$this->in_ints( $ids )}) AND tt.taxonomy IN ('tribe_events_cat','post_tag')
			 ORDER BY tt.term_id"
		);
		foreach ( $rows as $r ) {
			$out[ (int) $r['object_id'] ][ (string) $r['taxonomy'] ][] = (int) $r['term_id'];
		}
		return $out;
	}

	/** @param list<int> $ids @return array<int,string> attachment ID => _wp_attached_file */
	private function attached_files( array $ids ): array {
		if ( $ids === [] ) {
			return [];
		}
		$out = [];
		foreach ( $this->rows( "SELECT post_id, meta_value FROM {$this->t( 'postmeta' )} WHERE meta_key = '_wp_attached_file' AND post_id IN ({$this->in_ints( $ids )})" ) as $r ) {
			$out[ (int) $r['post_id'] ] = (string) $r['meta_value'];
		}
		return $out;
	}

	/** @param list<int> $ids @return array<int,array<string,mixed>> */
	private function posts_by_id( array $ids ): array {
		$out = [];
		foreach ( $this->rows( 'SELECT ' . self::POST_COLUMNS . " FROM {$this->t( 'posts' )} WHERE ID IN ({$this->in_ints( $ids )})" ) as $r ) {
			$out[ (int) $r['ID'] ] = $r;
		}
		return $out;
	}
}
