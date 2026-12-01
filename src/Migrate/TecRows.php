<?php
declare( strict_types = 1 );

namespace SkmEvents\Migrate;

// CLI-tolerant guard: tests/tec-rows-test.php loads this without WordPress.
if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Pure shaping and decision helpers for the TEC migration.
 *
 * TecSource runs the SQL and hands raw rows here; Migrator asks its decision
 * questions here. Nothing in this class touches WordPress, so all of it is
 * unit-tested standalone.
 */
final class TecRows {

	/** TEC stores several venues/organizers as REPEATED meta rows; keep every value. */
	private const MULTI_VALUE_META = [ '_EventVenueID', '_EventOrganizerID' ];

	/** Missing-record removals may trash at most this percentage of one kind's migrated items. */
	private const MISSING_PERCENT = 10;

	/** Percentage of already-migrated items that must match a source for it to count as their origin. */
	private const ORIGIN_PERCENT = 80;

	/**
	 * One mapper row for a TEC post.
	 *
	 * Every meta key contributes its first non-empty value under its own name, so
	 * each mapper finds the keys it already reads (`_EventStartDate`,
	 * `_VenueCity`, `_OrganizerEmail`…) without this class listing them. Post
	 * columns use the names the old CSV export used (`ID`, `Title`, …) and win
	 * over any meta key of the same name.
	 *
	 * @param array<string,mixed>        $post  ID, post_title, post_content, post_excerpt, post_date, post_date_gmt,
	 *                                          post_status, post_name, post_modified_gmt, menu_order
	 * @param array<string,list<string>> $meta  meta_key => values in meta_id order
	 * @param list<int>                  $categoryIds source tribe_events_cat term_ids
	 * @param list<int>                  $tagIds      source post_tag term_ids
	 * @return array<string,string>
	 */
	public static function post_row( array $post, array $meta, array $categoryIds = [], array $tagIds = [], string $thumbnailFile = '', string $uploadsBase = '' ): array {
		$row = [];
		foreach ( $meta as $key => $values ) {
			$values = array_values( array_filter( array_map( 'strval', (array) $values ), static fn( string $v ): bool => $v !== '' ) );
			$row[ (string) $key ] = in_array( $key, self::MULTI_VALUE_META, true ) ? implode( '|', $values ) : ( $values[0] ?? '' );
		}

		return array_merge( $row, [
			'ID'                => (string) ( $post['ID'] ?? '' ),
			'Title'             => (string) ( $post['post_title'] ?? '' ),
			'Content'           => (string) ( $post['post_content'] ?? '' ),
			'Excerpt'           => (string) ( $post['post_excerpt'] ?? '' ),
			'Date'              => (string) ( $post['post_date'] ?? '' ),
			'date_gmt'          => (string) ( $post['post_date_gmt'] ?? '' ),
			'Status'            => (string) ( $post['post_status'] ?? '' ),
			'Menu Order'        => (string) ( $post['menu_order'] ?? '0' ),
			'post_name'         => (string) ( $post['post_name'] ?? '' ),
			'modified_gmt'      => (string) ( $post['post_modified_gmt'] ?? '' ),
			'category_term_ids' => implode( '|', array_map( 'intval', $categoryIds ) ),
			'tag_term_ids'      => implode( '|', array_map( 'intval', $tagIds ) ),
			'thumbnail_file'    => $thumbnailFile,
			'Image URL'         => self::image_url( $uploadsBase, $thumbnailFile ),
		] );
	}

	/** Public URL of an uploaded file, each path segment encoded; '' when either part is missing. */
	public static function image_url( string $uploadsBase, string $file ): string {
		if ( $uploadsBase === '' || $file === '' ) {
			return '';
		}
		$path = implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $file, '/' ) ) ) );
		return rtrim( $uploadsBase, '/' ) . '/' . $path;
	}

	/** A site's uploads base URL: upload_url_path when set, else siteurl + /wp-content/uploads. */
	public static function uploads_base( string $siteUrl, string $uploadUrlPath ): string {
		if ( $uploadUrlPath !== '' ) {
			return rtrim( $uploadUrlPath, '/' );
		}
		return $siteUrl === '' ? '' : rtrim( $siteUrl, '/' ) . '/wp-content/uploads';
	}

	/**
	 * Whether a migrated item must be rewritten from its source.
	 *
	 * An item marked for retry (a soft failure such as an image download) always
	 * is. Otherwise the source's post_modified_gmt is compared with the stamp the
	 * last complete write recorded. Items written by the old CSV importer (no
	 * stamp, always finished) fall back to the SKM post's own post_modified_gmt.
	 * All values are 'Y-m-d H:i:s' UTC, so string order is time order.
	 */
	public static function needs_update( string $sourceModifiedGmt, string $storedStamp, string $skmModifiedGmt, bool $retry = false ): bool {
		if ( $retry ) {
			return true;
		}
		if ( $sourceModifiedGmt === '' || $sourceModifiedGmt === '0000-00-00 00:00:00' ) {
			return false;
		}
		$baseline = $storedStamp !== '' ? $storedStamp : $skmModifiedGmt;
		return $baseline === '' || strcmp( $sourceModifiedGmt, $baseline ) > 0;
	}

	/**
	 * Whether migrated items with NO source record may be trashed: at most 10% of
	 * that kind, with no absolute floor. A source that lacks more than that is a
	 * partial dump or the wrong database far more often than a real mass deletion;
	 * small collections (fewer than 10) are never auto-trashed this way.
	 */
	public static function allow_missing_removals( int $missing, int $migrated ): bool {
		return $missing * 100 <= $migrated * self::MISSING_PERCENT; // integer math: no float rounding at the boundary
	}

	/**
	 * Whether a source is the origin of what is already migrated here: at least
	 * 80% of migrated items must pass is_origin_of(). A first run (nothing
	 * migrated yet) has nothing to contradict, so it is allowed.
	 */
	public static function same_origin( int $matched, int $migrated ): bool {
		return $migrated === 0 || $matched * 100 >= $migrated * self::ORIGIN_PERCENT;
	}

	/**
	 * Whether a source is the origin of one migrated item.
	 *
	 * An item with recorded provenance belongs to the site that last wrote it,
	 * and only that site (still holding the ID with the same type) qualifies;
	 * content is not compared, so renames never matter, and an unrelated site
	 * can't pass by sharing a common slug or title. Items without provenance
	 * (the old CSV importer) are bootstrapped by content: same_item().
	 *
	 * @param array{title:string,slug:string,date_gmt:string}      $here
	 * @param array{title:string,slug:string,date_gmt:string}|null $source the source record with that ID and type
	 */
	public static function is_origin_of( string $identity, string $provenance, array $here, ?array $source ): bool {
		if ( $source === null ) {
			return false;
		}
		if ( $provenance !== '' ) {
			return ! self::from_other_source( $provenance, $identity );
		}
		return self::same_item( $here, $source );
	}

	/**
	 * Content match for items with no recorded provenance: the same normalised
	 * title, or the same slug AND the same non-zero UTC publish date. A rename in
	 * TEC keeps a published post's slug and date; a common slug alone ("board-
	 * meeting") is not evidence, and neither is a date alone.
	 *
	 * @param array{title:string,slug:string,date_gmt:string} $here
	 * @param array{title:string,slug:string,date_gmt:string} $source
	 */
	public static function same_item( array $here, array $source ): bool {
		$title = self::norm_title( (string) $here['title'] );
		if ( $title !== '' && $title === self::norm_title( (string) $source['title'] ) ) {
			return true;
		}
		$date = (string) $here['date_gmt'];
		return (string) $here['slug'] !== '' && (string) $here['slug'] === (string) $source['slug']
			&& $date !== '' && $date !== '0000-00-00 00:00:00' && $date === (string) $source['date_gmt'];
	}

	/**
	 * Whether an item was last written from a different source site than the
	 * current one. No record (the old CSV importer) is not "different". Scheme,
	 * case and a trailing slash are ignored.
	 */
	public static function from_other_source( string $recorded, string $current ): bool {
		$norm = static fn( string $url ): string => strtolower( rtrim( (string) preg_replace( '#^https?://#i', '', trim( $url ) ), '/' ) );
		return $recorded !== '' && $norm( $recorded ) !== $norm( $current );
	}

	/** wp_trash_post() deletes permanently when EMPTY_TRASH_DAYS is 0. */
	public static function trash_is_reversible( int $emptyTrashDays ): bool {
		return $emptyTrashDays > 0;
	}

	/**
	 * A raw meta_value as the meta API should receive it. Serialized values are
	 * unserialized (objects become incomplete classes and are never
	 * instantiated); everything else is unchanged. Writing a serialized string
	 * through add_*_meta() would serialize it a second time.
	 *
	 * @return mixed
	 */
	public static function meta_value( string $raw ) {
		if ( $raw === 'b:0;' ) {
			return false;
		}
		if ( ! preg_match( '/^(?:[aOsibdC]:|N;)/', $raw ) ) {
			return $raw;
		}
		$value = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions,WordPress.PHP.NoSilencedErrors
		return $value === false ? $raw : $value;
	}

	/** A title as compared by the origin check: tags stripped, entities decoded, whitespace collapsed, lowercased. */
	public static function norm_title( string $title ): string {
		$t = html_entity_decode( strip_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $t ) : strtolower( $t );
	}

	/**
	 * The table prefix, given the `*options` tables that hold a `siteurl` row.
	 * Exactly one candidate is required; anything else is ambiguous.
	 *
	 * @param list<string> $optionsTables
	 */
	public static function detect_prefix( array $optionsTables ): ?string {
		if ( count( $optionsTables ) !== 1 || substr( $optionsTables[0], -7 ) !== 'options' ) {
			return null;
		}
		return substr( $optionsTables[0], 0, -7 );
	}

	/** A database name safe to use in SQL identifiers (no quoting tricks, no newline). */
	public static function valid_db_name( string $name ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_\-]{1,64}$/D', $name );
	}

	/** A table prefix safe to concatenate into table names. */
	public static function valid_prefix( string $prefix ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $prefix );
	}

	/**
	 * Terms ordered so every parent precedes its children; categories before tags.
	 * A parent cycle in bad data cannot hang the sort (depth is capped).
	 *
	 * @param list<array<string,mixed>> $terms each with term_id, parent, taxonomy
	 * @return list<array<string,mixed>>
	 */
	public static function parents_first( array $terms ): array {
		$parentOf = [];
		foreach ( $terms as $t ) {
			$parentOf[ (int) $t['term_id'] ] = (int) $t['parent'];
		}
		$depth = static function ( int $id ) use ( $parentOf ): int {
			$d    = 0;
			$seen = [];
			while ( ( $parentOf[ $id ] ?? 0 ) > 0 && ! isset( $seen[ $id ] ) && $d < 50 ) {
				$seen[ $id ] = true;
				$id          = $parentOf[ $id ];
				$d++;
			}
			return $d;
		};
		$key = static fn( array $t ): array => [ $t['taxonomy'] === 'post_tag' ? 1 : 0, $depth( (int) $t['term_id'] ), (int) $t['term_id'] ];
		usort( $terms, static fn( array $a, array $b ): int => $key( $a ) <=> $key( $b ) );
		return $terms;
	}
}
