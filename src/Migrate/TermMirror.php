<?php
declare( strict_types = 1 );

namespace SkmEvents\Migrate;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Mirrors TEC categories and event tags onto the SKM taxonomies, keeping TEC's
 * name, slug, hierarchy, description and every term meta value. The meta copy
 * is what carries a site.s own term fields, such as category colours,
 * without naming them.
 *
 * Identity is the source term_id stored in _skm_import_tec_term_id. Terms made
 * before that existed (by the CSV importer) are adopted by slug, then by name.
 */
final class TermMirror {

	public const TAXONOMY   = [ 'tribe_events_cat' => 'skm_event_category', 'post_tag' => 'skm_event_tag' ];
	public const SOURCE_KEY = '_skm_import_tec_term_id';

	/** Source siteurl at the last write (same key as on posts): only that source may change the term. */
	public const PROVENANCE_KEY = '_skm_import_tec_source';

	/** @var array<string,array{term_id:int,provenance:string}|null> "skm taxonomy:source id" => lookup() result */
	private array $cache = [];

	/** @param string $identity the source's TecSource::site_url(), recorded on every term this writes */
	public function __construct( private string $identity = '' ) {}

	/**
	 * @param array{term_id:int,taxonomy:string,name:string,slug:string,parent:int,description:string,meta:array<string,list<string>>} $src
	 * @return array{action:string, term_id:int, warnings:list<string>}
	 */
	public function sync( array $src, bool $commit ): array {
		$tax = self::TAXONOMY[ $src['taxonomy'] ] ?? '';
		if ( $tax === '' ) {
			return [ 'action' => 'error', 'term_id' => 0, 'warnings' => [ 'Unsupported source taxonomy: ' . $src['taxonomy'] ] ];
		}
		$found = $this->lookup( (int) $src['term_id'], $tax );
		if ( $found !== null && TecRows::from_other_source( $found['provenance'], $this->identity ) ) {
			return [ 'action' => 'skipped', 'term_id' => $found['term_id'], 'warnings' => [
				sprintf( 'last written from %1$s; this source is %2$s', $found['provenance'], $this->identity ),
			] ];
		}
		$warnings = [];
		$parent   = (int) $src['parent'] > 0 ? $this->lookup( (int) $src['parent'], $tax ) : null;
		if ( $parent !== null && TecRows::from_other_source( $parent['provenance'], $this->identity ) ) {
			$warnings[] = sprintf( 'Parent %1$d here was last written from %2$s, so it was not set as the parent.', (int) $src['parent'], $parent['provenance'] );
			$parent     = null;
		}
		$args = [
			'name'        => (string) $src['name'],
			'slug'        => (string) $src['slug'],
			'parent'      => $parent['term_id'] ?? 0,
			'description' => (string) $src['description'],
		];
		$id = ( $found['term_id'] ?? 0 ) ?: $this->adopt( $args['slug'], $args['name'], $tax );

		if ( $id === 0 ) {
			if ( ! $commit ) {
				return [ 'action' => 'created', 'term_id' => 0, 'warnings' => $warnings ];
			}
			// wp_insert_term() unslashes its input; slash so backslashes survive.
			$made = wp_insert_term( wp_slash( $args['name'] ), $tax, wp_slash( [
				'slug'        => $args['slug'],
				'parent'      => $args['parent'],
				'description' => $args['description'],
			] ) );
			if ( is_wp_error( $made ) ) {
				return [ 'action' => 'error', 'term_id' => 0, 'warnings' => [ $made->get_error_message() ] ];
			}
			$id = (int) $made['term_id'];
			$this->write_meta( $id, $src, $tax );
			return [ 'action' => 'created', 'term_id' => $id, 'warnings' => $warnings ];
		}

		if ( ! $this->differs( $id, $tax, $args, $src ) ) {
			if ( $commit ) {
				$this->stamp( $id, (int) $src['term_id'], $tax );
			}
			return [ 'action' => 'unchanged', 'term_id' => $id, 'warnings' => $warnings ];
		}
		if ( ! $commit ) {
			return [ 'action' => 'updated', 'term_id' => $id, 'warnings' => $warnings ];
		}
		$updated = wp_update_term( $id, $tax, wp_slash( $args ) );
		if ( is_wp_error( $updated ) ) {
			return [ 'action' => 'error', 'term_id' => $id, 'warnings' => [ $updated->get_error_message() ] ];
		}
		$this->write_meta( $id, $src, $tax );
		return [ 'action' => 'updated', 'term_id' => $id, 'warnings' => $warnings ];
	}

	/**
	 * The SKM term for a source term in an SKM taxonomy, with the source site
	 * that last wrote it, or null. A checked read: get_terms() would turn a
	 * failed query into "not migrated yet", and the caller would then create a
	 * second copy.
	 *
	 * @return array{term_id:int,provenance:string}|null
	 * @throws \RuntimeException when the lookup fails
	 */
	public function lookup( int $srcTermId, string $taxonomy ): ?array {
		$key = $taxonomy . ':' . $srcTermId;
		if ( ! array_key_exists( $key, $this->cache ) ) {
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT tt.term_id, COALESCE( pv.meta_value, '' ) AS provenance FROM {$wpdb->term_taxonomy} tt
				 JOIN {$wpdb->termmeta} tm ON tm.term_id = tt.term_id AND tm.meta_key = %s AND tm.meta_value = %s
				 LEFT JOIN {$wpdb->termmeta} pv ON pv.term_id = tt.term_id AND pv.meta_key = %s
				 WHERE tt.taxonomy = %s ORDER BY tt.term_id LIMIT 1",
				self::SOURCE_KEY,
				(string) $srcTermId,
				self::PROVENANCE_KEY,
				$taxonomy
			), ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				throw new \RuntimeException( "Reading this site's database failed: " . $wpdb->last_error );
			}
			$this->cache[ $key ] = $row ? [ 'term_id' => (int) $row['term_id'], 'provenance' => (string) $row['provenance'] ] : null;
		}
		return $this->cache[ $key ];
	}

	/** SKM term ID for a source term in an SKM taxonomy (whoever wrote it), or 0. Throws if the lookup fails. */
	public function find( int $srcTermId, string $taxonomy ): int {
		return $this->lookup( $srcTermId, $taxonomy )['term_id'] ?? 0;
	}

	/**
	 * A term made before source IDs were recorded: same slug, else same name,
	 * with no source ID recorded (not claimed by another source term). A checked
	 * read for the same reason as lookup(): get_term_by() and get_term_meta() turn
	 * a failed query into "no such term" or "unclaimed", which creates a duplicate
	 * or steals a term another source term is linked to.
	 *
	 * @throws \RuntimeException when the read fails
	 */
	private function adopt( string $slug, string $name, string $tax ): int {
		global $wpdb;
		foreach ( [ 't.slug' => sanitize_title( $slug ), 't.name' => $name ] as $column => $value ) {
			if ( $value === '' ) {
				continue;
			}
			$id = $wpdb->get_var( $wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} t
				 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
				 LEFT JOIN {$wpdb->termmeta} claim ON claim.term_id = t.term_id AND claim.meta_key = %s
				 WHERE {$column} = %s AND claim.meta_id IS NULL ORDER BY t.term_id LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is one of the two literals above.
				$tax,
				self::SOURCE_KEY,
				$value
			) );
			if ( $wpdb->last_error !== '' ) {
				throw new \RuntimeException( "Reading this site's database failed: " . $wpdb->last_error );
			}
			if ( $id !== null ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/** @param array<string,mixed> $args @param array<string,mixed> $src */
	private function differs( int $id, string $tax, array $args, array $src ): bool {
		$term = get_term( $id, $tax );
		if ( ! $term instanceof \WP_Term ) {
			return true;
		}
		if ( $term->name !== $args['name'] || $term->slug !== $args['slug']
			|| (int) $term->parent !== (int) $args['parent'] || $term->description !== $args['description'] ) {
			return true;
		}
		foreach ( $src['meta'] as $key => $values ) {
			// Compare as stored: the API returns unserialized values, the source gives raw strings.
			$current = array_map( 'maybe_serialize', (array) get_term_meta( $id, (string) $key, false ) );
			$wanted  = array_map( static fn( $v ) => maybe_serialize( TecRows::meta_value( (string) $v ) ), $values );
			if ( $current !== $wanted ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,mixed> $src */
	private function write_meta( int $id, array $src, string $tax ): void {
		foreach ( $src['meta'] as $key => $values ) {
			delete_term_meta( $id, (string) $key );
			foreach ( $values as $value ) {
				// Unserialize first (or the meta API serializes it twice), then slash
				// because add_term_meta() unslashes.
				add_term_meta( $id, (string) $key, wp_slash( TecRows::meta_value( (string) $value ) ) );
			}
		}
		$this->stamp( $id, (int) $src['term_id'], $tax );
	}

	private function stamp( int $id, int $srcTermId, string $tax ): void {
		update_term_meta( $id, self::SOURCE_KEY, (string) $srcTermId );
		update_term_meta( $id, self::PROVENANCE_KEY, $this->identity );
		$this->cache[ $tax . ':' . $srcTermId ] = [ 'term_id' => $id, 'provenance' => $this->identity ];
	}
}
