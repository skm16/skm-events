<?php
/**
 * Capacity + uniqueness enforcement for the RSVP store, sequentially, through
 * the real repository and the real table (version-2 schema).
 *
 * The Events Calendar counted attendees with a read-then-write and oversold real
 * events (capacity 65 -> 67 attendees, capacity 105 -> 106).
 * This test proves the sequential rules per registration scope. SIMULTANEOUS
 * requests are proven separately, with real competing processes, by
 * tests/rsvp-concurrency-test.php.
 *
 * Events are published and open (public registration on a draft is refused);
 * they are written with FieldStore, no ACF.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/rsvp-capacity-test.php
 */

require __DIR__ . '/rsvp-fixtures.php';

use SkmEvents\Rsvp\RsvpEligibility;
use SkmEvents\Rsvp\RsvpRepository as R;
use SkmEvents\Rsvp\RsvpTable;
use SkmTest\RsvpFixtures;

$t    = new SkmTest\Checks();
$fx   = new RsvpFixtures();
$repo = new R();
global $wpdb;

try {
	$t->section( 'Whole-event capacity 10, 15 distinct people' );
	$ev       = $fx->event( [ 'rsvp_capacity' => 10 ] );
	$accepted = 0;
	$full     = 0;
	for ( $i = 1; $i <= 15; $i++ ) {
		$r = $repo->register( $ev, '', "Person $i", "person{$i}@example.com" );
		$accepted += $r['result'] === R::SAVED ? 1 : 0;
		$full     += $r['result'] === R::FULL ? 1 : 0;
	}
	$stored = $repo->count_confirmed( $ev );
	printf( "  accepted=%d full=%d stored=%d capacity=10\n", $accepted, $full, $stored );
	$t->check( 'accepts exactly capacity', $accepted === 10 );
	$t->check( 'the rest are told it is full', $full === 5 );
	$t->check( 'never stores more than capacity', $stored === 10 && count( $fx->rows( $ev ) ) === 10 );

	$t->section( 'Cancellation and re-registration keep the bound' );
	$p1 = $repo->find( $ev, '', 'person1@example.com' );
	$repo->cancel( (int) $p1->id );
	$t->check( 'a cancellation frees exactly one seat', $repo->count_confirmed( $ev ) === 9 );
	$t->check( 'someone new takes it', $repo->register( $ev, '', 'After Cancel', 'after-cancel@example.com' )['result'] === R::SAVED );
	$t->check( 'the canceled person cannot come back while full', $repo->register( $ev, '', 'Person 1', 'person1@example.com' )['result'] === R::FULL );
	$t->check( 'still at capacity', $repo->count_confirmed( $ev ) === 10 );

	$t->section( 'Per-date capacity 2 on a two-date event' );
	$first = RsvpFixtures::at( '+5 days', '10:00:00' );
	$two   = $fx->event( [
		'start_at'              => $first,
		'end_at'                => RsvpFixtures::at( '+5 days', '11:00:00' ),
		'recurrence_enabled'    => true,
		'recurrence_frequency'  => 'daily',
		'recurrence_interval'   => 1,
		'recurrence_end_mode'   => 'after_count',
		'recurrence_count'      => 2,
		'rsvp_scope'            => 'occurrence',
		'rsvp_capacity'         => 2,
	] );
	$dates = array_column( ( new RsvpEligibility() )->event( $two )['sessions'], 'date' );
	$t->check( 'two dates offered', count( $dates ) === 2 );
	foreach ( $dates as $d ) {
		$ok = 0;
		for ( $i = 1; $i <= 5; $i++ ) {
			$ok += $repo->register( $two, $d, "P$i", "p{$i}@example.com" )['result'] === R::SAVED ? 1 : 0;
		}
		$t->check( "date $d: exactly 2 of 5 accepted", $ok === 2 && $repo->count_confirmed( $two, $two . ':' . $d ) === 2 );
	}
	$t->check( 'the same two people hold a place on both dates', $repo->find( $two, $two . ':' . $dates[0], 'p1@example.com' ) && $repo->find( $two, $two . ':' . $dates[1], 'p1@example.com' ) );

	$t->section( 'Uniqueness is enforced by the table itself' );
	$table = RsvpTable::table_name();
	$wpdb->suppress_errors( true );
	$dup   = $wpdb->insert( $table, [ 'event_id' => $two, 'occurrence_key' => $two . ':' . $dates[0], 'email' => 'p1@example.com', 'full_name' => 'Raw', 'created_at' => current_time( 'mysql' ) ] );
	$errno = mysqli_errno( $wpdb->dbh );
	$wpdb->suppress_errors( false );
	$t->check( 'a raw duplicate (event, date, email) insert fails with MySQL 1062', $dup === false && $errno === 1062 );
	$t->check( 'the same email on another scope of the event is allowed', (bool) $wpdb->insert( $table, [ 'event_id' => $two, 'occurrence_key' => '', 'email' => 'p1@example.com', 'full_name' => 'Raw', 'created_at' => current_time( 'mysql' ) ] ) );
} finally {
	$fx->cleanup();
}

$t->done();
