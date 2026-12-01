<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

/**
 * Transient-backed cache for expanded query results. EventSync starts a new
 * generation whenever anything that could change a result is written.
 *
 * Invalidation is a GENERATION TOKEN: every key embeds the current token, and
 * flush_all() replaces it, so every earlier key becomes unreachable at once.
 * Superseded transients are never read again and expire on their own TTL
 * (WordPress sweeps expired transients daily).
 *
 * The token is random rather than a counter: two flushes racing on a counter
 * could both write N+1, and a reader that cached between them would survive
 * the second flush. Distinct tokens cannot collide.
 *
 * A cache_ttl of 0 turns the cache off: nothing is read or written. (Passing 0
 * to set_transient() would instead store entries that never expire.)
 */
final class Cache {

	private const PREFIX  = 'skm_ev_';
	private const VERSION = 'skm_ev_cache_ver';

	/**
	 * Bump when the shape of a cached result, or the way stored data is read,
	 * changes, so a plugin update never serves results computed by old code.
	 */
	public const DATA_VERSION = 2;

	/** Longest allowed TTL: one week. */
	public const MAX_TTL = 604800;

	/** Seconds results are kept; 0 means caching is off. */
	public static function ttl(): int {
		return Helpers::int_option( 'cache_ttl', 3600, 0, self::MAX_TTL );
	}

	public static function enabled(): bool {
		return self::ttl() > 0;
	}

	/**
	 * Build a deterministic key from query args, scoped to the current
	 * generation; '' (not cached) for a free-text search. Search terms are
	 * unbounded and rarely repeat, so caching them would only let anonymous
	 * visitors write an options row per distinct term.
	 */
	public static function key( array $args ): string {
		if ( isset( $args['search'] ) && trim( (string) $args['search'] ) !== '' ) {
			return '';
		}
		ksort( $args );
		return self::PREFIX . self::DATA_VERSION . '_' . substr( md5( self::generation() ), 0, 10 ) . '_' . md5( (string) wp_json_encode( $args ) );
	}

	/** @return mixed|null cached value, or null on a miss or when caching is off */
	public static function get( string $key ) {
		if ( $key === '' || ! self::enabled() ) {
			return null;
		}
		$value = get_transient( $key );
		return $value === false ? null : $value;
	}

	public static function set( string $key, $value ): void {
		$ttl = self::ttl();
		if ( $key === '' || $ttl <= 0 ) {
			return;
		}
		set_transient( $key, $value, $ttl );
	}

	/** Invalidate every cached query by starting a new generation. */
	public static function flush_all(): void {
		update_option( self::VERSION, wp_generate_uuid4(), true );
	}

	private static function generation(): string {
		return (string) get_option( self::VERSION, '1' );
	}
}
