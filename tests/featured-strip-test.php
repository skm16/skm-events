<?php
/**
 * Featured strip: EventRepository::featured_upcoming() and when ViewController
 * attaches it.
 *
 * Seeds its own fixtures — a one-off upcoming event, a past-only event and a
 * weekly event, all featured, plus two categories — written natively
 * (FieldStore, no ACF), checks the strip's invariants, then deletes them.
 * Runs only in a disposable skm_it* site (tests/support/wp-test.php).
 *
 * Run: SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/featured-strip-test.php
 */

require __DIR__ . '/support/wp-test.php';

use SkmEvents\Events\Cache;
use SkmEvents\Events\EventRepository;
use SkmEvents\Events\EventSync;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\ViewController;
use SkmEvents\Frontend\ViewState;

$repo  = new EventRepository();
$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s
", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

$made  = [];
$terms = [];
$event = static function ( string $title, array $fields ) use ( &$made ): int {
	$id = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => '[skm test] ' . $title ] );
	$made[] = $id;
	foreach ( $fields + [ 'featured' => true ] as $k => $v ) {
		FieldStore::set( $id, $k, $v );
	}
	EventSync::after_write( $id ); // index now, not at shutdown
	return $id;
};

try {
	$tz       = wp_timezone();
	$day      = static fn( string $mod ) => ( new DateTimeImmutable( $mod, $tz ) )->format( 'Y-m-d' );
	$nextWeek = $day( '+7 days' );
	foreach ( [ 'match', 'miss' ] as $k ) {
		$t           = wp_insert_term( '[skm test] strip ' . $k . ' ' . wp_generate_password( 4, false ), 'skm_event_category' );
		$terms[ $k ] = (int) $t['term_id'];
	}
	$oneoff    = $event( 'featured one-off', [ 'start_at' => $day( '+10 days' ) . ' 18:00:00', 'end_at' => $day( '+10 days' ) . ' 19:00:00' ] );
	$past      = $event( 'featured past', [ 'start_at' => $day( '-30 days' ) . ' 18:00:00', 'end_at' => $day( '-30 days' ) . ' 19:00:00' ] );
	$recurring = $event( 'featured weekly', [
		'start_at' => "$nextWeek 10:00:00", 'end_at' => "$nextWeek 11:00:00", 'all_day' => false,
		'recurrence_enabled' => true, 'recurrence_frequency' => 'weekly', 'recurrence_interval' => 1,
		'recurrence_weekly_days' => [ strtolower( ( new DateTimeImmutable( $nextWeek ) )->format( 'D' ) ) ],
		'recurrence_end_mode' => 'after_count', 'recurrence_count' => 4,
	] );
	wp_set_object_terms( $oneoff, [ $terms['match'] ], 'skm_event_category' );
	Cache::flush_all();

	printf( "fixtures: recurring #%d, one-off #%d, past #%d\n\n", $recurring, $oneoff, $past );

	// Precondition: without 2+ raw occurrences the dedupe check below is vacuous.
	$raw = count( $repo->query( [ 'post_id' => $recurring, 'paginate' => false ] )['occurrences'] );
	$check( "fixture recurs ($raw occurrences, expected 4)", $raw === 4 );

	$strip = $repo->featured_upcoming( [], 50 );
	$ids   = array_map( static fn( $o ) => $o->post_id, $strip );

	echo "\n=== contents ===\n";
	$check( 'recurring featured event is in the strip', in_array( $recurring, $ids, true ) );
	$check( 'one-off featured event is in the strip', in_array( $oneoff, $ids, true ) );
	$check( 'past-only featured event is NOT in the strip', ! in_array( $past, $ids, true ) );
	$check( 'every entry is a featured event', array_reduce( $ids, static fn( $ok, $id ) => $ok && get_post_meta( $id, 'featured', true ) === '1', true ) );

	echo "\n=== one entry per event, at its next occurrence ===\n";
	$check( 'no event appears twice', count( $ids ) === count( array_unique( $ids ) ) );
	foreach ( $strip as $occ ) {
		if ( $occ->post_id === $recurring ) {
			$check( 'recurring entry is its next occurrence', $occ->key() === $repo->next_occurrence( $recurring )->key() );
		}
	}
	$starts = array_map( static fn( $o ) => $o->start->getTimestamp(), $strip );
	$sorted = $starts;
	sort( $sorted );
	$check( 'soonest first', $starts === $sorted );

	echo "\n=== limit and facets ===\n";
	$check( 'limit is respected', count( $repo->featured_upcoming( [], 1 ) ) === 1 );

	$cats = wp_get_object_terms( $oneoff, 'skm_event_category', [ 'fields' => 'ids' ] );
	// A non-matching term must not be an ancestor of the event's terms:
	// tax_query includes children, so an ancestor legitimately matches.
	$related = $cats;
	foreach ( $cats as $tid ) {
		$related = array_merge( $related, get_ancestors( $tid, 'skm_event_category', 'taxonomy' ) );
	}
	$miss = array_values( array_diff( get_terms( [ 'taxonomy' => 'skm_event_category', 'fields' => 'ids', 'hide_empty' => false ] ), $related ) );
	if ( $cats !== [] ) {
		$slug = get_term( $cats[0] )->slug;
		$in   = array_map( static fn( $o ) => $o->post_id, $repo->featured_upcoming( [ 'category' => $slug ], 50 ) );
		$check( "category facet keeps a matching event ($slug)", in_array( $oneoff, $in, true ) );
	}
	if ( $miss !== [] ) {
		$slug = get_term( $miss[0] )->slug;
		$out  = array_map( static fn( $o ) => $o->post_id, $repo->featured_upcoming( [ 'category' => $slug ], 50 ) );
		$check( "category facet drops a non-matching event ($slug)", ! in_array( $oneoff, $out, true ) );
	}
	$check( 'ignores a caller from/to window', in_array( $oneoff, array_map( static fn( $o ) => $o->post_id, $repo->featured_upcoming( [ 'from' => '2020-01-01', 'to' => '2020-01-31' ], 50 ) ), true ) );

	echo "\n=== when the list view shows the strip ===\n";
	$strip_for = static function ( array $atts, array $get = [] ): bool {
		$state = ViewState::fromRequest( $atts + [ 'view' => 'list' ], $get, home_url( '/events/' ) );
		return ! empty( ( new ViewController() )->handle( $state )['result']['featured'] );
	};
	$check( 'list, page 1: shown', $strip_for( [] ) );
	$check( 'list, page 2: hidden', ! $strip_for( [], [ 'skm_page' => '2' ] ) );
	$check( 'featured-only list: hidden (would repeat the list)', ! $strip_for( [ 'featured' => 'true' ] ) );
	$check( 'month view: hidden', ! $strip_for( [ 'view' => 'month' ] ) );
	// An embed that pins its own window or size must not grow cards outside it.
	$check( 'from/to window embed: hidden', ! $strip_for( [ 'from' => '2027-01-01', 'to' => '2027-03-31' ] ) );
	$check( 'limit embed: hidden', ! $strip_for( [ 'limit' => '3' ] ) );
} finally {
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as $tid ) {
		wp_delete_term( $tid, 'skm_event_category' );
	}
	Cache::flush_all();
}

echo $fail === 0 ? "\nALL FEATURED STRIP CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
