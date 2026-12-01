<?php
/**
 * Cache::flush_all() must invalidate EVERY cached query, including one set by a
 * request that raced another.
 *
 * The old registry design did a non-atomic get/modify/set on a list of keys, so
 * two concurrent cache misses could drop a key from the list; flush_all() then
 * never deleted it and it served stale results for up to cache_ttl. Found live:
 * 79 such orphans, one of them a stale empty Featured strip.
 *
 * Run: SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/cache-flush-test.php
 */

require __DIR__ . '/support/wp-test.php'; // disposable-database tripwire: this test writes options

use SkmEvents\Events\Cache;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

$args = [ 'cache-flush-test' => wp_generate_uuid4() ];

Cache::set( Cache::key( $args ), 'stale' );
$check( 'a set value reads back', Cache::get( Cache::key( $args ) ) === 'stale' );

Cache::flush_all();
$check( 'flush_all invalidates it', Cache::get( Cache::key( $args ) ) === null );

// Reproduce the lost update deterministically: a racing request rewrites the
// key registry from a snapshot taken before our key was added.
Cache::set( Cache::key( $args ), 'stale' );
set_transient( 'skm_ev_cache_keys', [], WEEK_IN_SECONDS );
Cache::flush_all();
$check( 'flush_all invalidates a key a racing request dropped from the registry', Cache::get( Cache::key( $args ) ) === null );

Cache::flush_all();
delete_transient( 'skm_ev_cache_keys' );
echo $fail === 0 ? "\nALL CACHE CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
