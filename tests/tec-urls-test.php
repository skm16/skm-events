<?php
/**
 * "Use The Events Calendar's URLs": slug mapping, the TEC-active gate, the
 * setting read, and legacy /events/category|tag/ redirect targets.
 * Runs in an isolated destination (it creates terms and toggles an option).
 *
 * Run: wp eval-file app/public/wp-content/plugins/skm-events/tests/tec-urls-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

require_once __DIR__ . '/support/TecDestination.php';

use SkmEvents\Frontend\TecUrls;
use SkmTest\TecDestination;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

echo "=== slug_for ===\n";
$check( 'setting off: plugin default kept', TecUrls::slug_for( 'program-events', 'event', false, false ) === 'program-events' );
$check( 'on + TEC inactive: /event/', TecUrls::slug_for( 'program-events', 'event', true, false ) === 'event' );
$check( 'archive -> /events/', TecUrls::slug_for( 'program-events', 'archive', true, false ) === 'events' );
$check( 'venue -> /venue/', TecUrls::slug_for( 'event-venues', 'venue', true, false ) === 'venue' );
$check( 'organizer -> /organizer/', TecUrls::slug_for( 'event-organizers', 'organizer', true, false ) === 'organizer' );
$check( 'series keeps the plugin default', TecUrls::slug_for( 'event-series', 'series', true, false ) === 'event-series' );
$check( 'on + TEC still active: no collision, default kept', TecUrls::slug_for( 'program-events', 'event', true, true ) === 'program-events' );

$dest = TecDestination::isolate();
try {
	echo "\n=== the setting ===\n";
	update_option( 'options_use_tec_urls', '1' );
	$check( 'enabled when set', TecUrls::enabled() );
	update_option( 'options_use_tec_urls', '0' );
	$check( 'disabled when cleared', ! TecUrls::enabled() );

	echo "\n=== legacy archive targets ===\n";
	$u   = bin2hex( random_bytes( 3 ) );
	$cat = wp_insert_term( "FX URL Cat $u", 'skm_event_category', [ 'slug' => "skm-fx-url-$u" ] );
	$tag = wp_insert_term( "FX URL Tag $u", 'skm_event_tag', [ 'slug' => "skm-fx-urltag-$u" ] );
	$check( 'category archive', TecUrls::legacy_target( "/events/category/skm-fx-url-$u/" ) === get_term_link( (int) $cat['term_id'], 'skm_event_category' ) );
	$check( 'category without trailing slash', TecUrls::legacy_target( "/events/category/skm-fx-url-$u" ) === get_term_link( (int) $cat['term_id'], 'skm_event_category' ) );
	$check( 'tag archive', TecUrls::legacy_target( "/events/tag/skm-fx-urltag-$u/" ) === get_term_link( (int) $tag['term_id'], 'skm_event_tag' ) );
	$check( 'unknown category stays a 404', TecUrls::legacy_target( "/events/category/no-such-term-$u/" ) === null );
	$check( 'other paths are ignored', TecUrls::legacy_target( '/events/list/' ) === null && TecUrls::legacy_target( '/' ) === null );

	// Plugin::init() (where TecUrls::hooks() runs) has already fired on an
	// activation request, so Activation::activate() must register the slug
	// filter itself before it flushes, or the flush persists the plugin
	// defaults and the TEC addresses 404 until someone re-saves permalinks.
	echo "\n=== activation registers the slug filter ===\n";
	$tec_filters = static function (): array {
		global $wp_filter;
		$ids = [];
		foreach ( $wp_filter['skm_events_rewrite_slug']->callbacks[5] ?? [] as $id => $cb ) {
			if ( is_array( $cb['function'] ) && $cb['function'][0] instanceof TecUrls && 'filter_slug' === $cb['function'][1] ) {
				$ids[] = $id;
			}
		}
		return $ids;
	};
	foreach ( $tec_filters() as $id ) { // already hooked by Plugin::init(): start from a bare filter list
		remove_filter( 'skm_events_rewrite_slug', $id, 5 );
	}
	// A site theme can map the same slugs and would mask the result: set every
	// remaining filter aside and put it back afterwards.
	$theme_filters = [];
	foreach ( $GLOBALS['wp_filter']['skm_events_rewrite_slug']->callbacks ?? [] as $prio => $cbs ) {
		foreach ( $cbs as $cb ) {
			$theme_filters[] = [ $cb['function'], $prio, $cb['accepted_args'] ];
		}
	}
	foreach ( $theme_filters as [ $fn, $prio ] ) {
		remove_filter( 'skm_events_rewrite_slug', $fn, $prio );
	}
	// A hard flush would also rewrite the real site's .htaccess; keep it to the clone's option.
	add_filter( 'flush_rewrite_rules_hard', '__return_false' );
	update_option( 'options_use_tec_urls', '1' );

	\SkmEvents\Activation::activate();

	$check( 'activate() hooks TecUrls::filter_slug at priority 5', 1 === count( $tec_filters() ) );
	if ( TecUrls::tec_active() ) {
		echo "  [SKIP] flushed rules use /event/ (TEC is active here, so the setting does not apply)\n";
	} else {
		$bases = array_map( static fn( $k ) => explode( '/', (string) $k )[0], array_keys( (array) get_option( 'rewrite_rules' ) ) );
		// Only the TEC bases are asserted. This process registered the post types
		// at init with the default slug, and re-registering cannot remove the rules
		// that first registration added, so 'program-events' rules linger in THIS
		// flush. A real site flushes on the next request (TecUrls::maybe_flush),
		// where only the TEC slugs are ever registered.
		$check( 'flushed rules use /event/ and /events/ with the setting on', in_array( 'event', $bases, true ) && in_array( 'events', $bases, true ) );
	}

	remove_filter( 'flush_rewrite_rules_hard', '__return_false' );
	foreach ( $theme_filters as [ $fn, $prio, $args ] ) {
		add_filter( 'skm_events_rewrite_slug', $fn, $prio, $args );
	}
} finally {
	$dest->restore();
}

echo $fail === 0 ? "\nALL TEC URL CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
