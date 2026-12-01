<?php
/**
 * RSVP eligibility and storage (F04, F05, F06, F07) against a real database,
 * with events written natively (FieldStore — no ACF).
 *
 * Covers: who may register (publication, status, window, boundaries in the
 * event's timezone), explicit outcomes (saved / duplicate / closed / full /
 * invalid / storage_error), staff cancellation and capacity-checked
 * re-registration, per-date scope, legacy whole-event rows, the trusted
 * historical import, and injected database failures.
 *
 * Public registration on a DRAFT event is refused here; the old version of this
 * test registered on one. Trusted historical import is tested separately and
 * explicitly.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/rsvp-repository-test.php
 */

require __DIR__ . '/rsvp-fixtures.php';

use SkmEvents\Rsvp\RsvpAdmin;
use SkmEvents\Rsvp\RsvpEligibility as E;
use SkmEvents\Rsvp\RsvpRepository as R;
use SkmEvents\Rsvp\RsvpTable;
use SkmTest\RsvpFixtures;

$t    = new SkmTest\Checks();
$fx   = new RsvpFixtures();
$repo = new R();
$el   = new E();
global $wpdb;

echo 'ACF active: ' . ( function_exists( 'get_field' ) ? 'yes' : 'no' ) . PHP_EOL;
$chi = new DateTimeZone( 'America/Chicago' );
$at  = static fn( string $local ): DateTimeImmutable => new DateTimeImmutable( $local, $chi );

try {
	// ------------------------------------------------------------ eligibility
	$t->section( 'Eligibility: only published, scheduled skm_events with RSVP on (F05)' );

	$ok      = $fx->event( [ 'rsvp_capacity' => 0 ] );
	$draft   = $fx->event( [], 'draft' );
	$private = $fx->event( [], 'private' );
	$pending = $fx->event( [], 'pending' );
	$trashed = $fx->event();
	wp_trash_post( $trashed );
	$off      = $fx->event( [ 'rsvp_enabled' => false ] );
	$canceled = $fx->event( [ 'event_status' => 'canceled' ] );
	$postponed = $fx->event( [ 'event_status' => 'postponed' ] );
	$page     = $fx->post( 'page', [ 'rsvp_enabled' => '1', 'start_at' => RsvpFixtures::at( '+30 days', '18:00:00' ) ] );

	$t->check( 'published scheduled event is open', $el->event( $ok )['state'] === E::OPEN );
	foreach ( [ 'draft' => $draft, 'private' => $private, 'pending' => $pending, 'trashed' => $trashed, 'rsvp off' => $off, 'non-event page' => $page, 'missing post' => 987654321 ] as $label => $id ) {
		$t->check( "$label: no registration (not applicable)", $el->event( $id )['state'] === E::NOT_APPLICABLE );
		$r = $repo->register( $id, '', 'Eve Visitor', 'eve@example.com' );
		$t->check( "$label: direct registration refused (closed)", $r['result'] === R::CLOSED, $r['result'] );
	}
	$t->check( 'canceled event state', $el->event( $canceled )['state'] === E::CANCELED );
	$t->check( 'postponed event state', $el->event( $postponed )['state'] === E::POSTPONED );
	foreach ( [ 'canceled' => $canceled, 'postponed' => $postponed ] as $label => $id ) {
		$r = $repo->register( $id, '', 'Eve Visitor', 'eve@example.com' );
		$t->check( "$label: direct registration refused", $r['result'] === R::CLOSED );
	}
	$refused_rows = 0;
	foreach ( [ $draft, $private, $pending, $trashed, $off, $page, $canceled, $postponed, 987654321 ] as $id ) {
		$refused_rows += count( $fx->rows( $id ) );
	}
	$t->check( 'no row written for any refused target', $refused_rows === 0 );

	$t->section( 'Window boundaries in the event timezone (America/Chicago; site is New York)' );
	$start = RsvpFixtures::at( '+30 days', '18:00:00' );
	$ev    = $fx->event( [ 'start_at' => $start ] );
	$t->check( 'blank close: open 1s before start', $el->event( $ev, $at( $start )->modify( '-1 second' ) )['state'] === E::OPEN );
	$t->check( 'blank close: closed exactly AT start', $el->event( $ev, $at( $start ) )['state'] === E::CLOSED );
	$t->check( 'blank close: closes = start', $el->event( $ev )['closes'] == $at( $start ) );
	$r = $repo->register( $ev, '', 'Late Larry', 'larry@example.com', [], $at( $start ) );
	$t->check( 'registration at the start instant refused', $r['result'] === R::CLOSED );
	// 18:30 in New York is 17:30 in Chicago: still open under the EVENT's zone
	// (it would be closed if the start were read as New York time).
	$ny = ( new DateTimeImmutable( substr( $start, 0, 10 ) . ' 18:30:00', new DateTimeZone( 'America/New_York' ) ) );
	$t->check( 'start read in the event timezone, not the site timezone', $el->event( $ev, $ny )['state'] === E::OPEN );

	$opens = RsvpFixtures::at( '+10 days', '09:00:00' );
	$close = RsvpFixtures::at( '+20 days', '12:00:00' );
	$fx->update( $ev, [ 'rsvp_opens_at' => $opens, 'rsvp_closes_at' => $close ] );
	$t->check( 'not yet open 1s before opens_at', $el->event( $ev, $at( $opens )->modify( '-1 second' ) )['state'] === E::NOT_YET_OPEN );
	$t->check( 'open exactly AT opens_at', $el->event( $ev, $at( $opens ) )['state'] === E::OPEN );
	$t->check( 'open 1s before explicit close', $el->event( $ev, $at( $close )->modify( '-1 second' ) )['state'] === E::OPEN );
	$t->check( 'closed exactly AT explicit close', $el->event( $ev, $at( $close ) )['state'] === E::CLOSED );
	$r = $repo->register( $ev, '', 'Early Ed', 'ed@example.com', [], $at( $opens )->modify( '-1 second' ) );
	$t->check( 'registration before opens_at refused', $r['result'] === R::CLOSED && $r['reason'] === E::NOT_YET_OPEN );

	$nostart = $fx->event( [ 'start_at' => '' ] );
	$t->check( 'missing start and no close: closed', $el->event( $nostart )['state'] === E::CLOSED );
	$bad = $fx->event();
	update_post_meta( $bad, 'rsvp_closes_at', 'next tuesday-ish' );
	$t->check( 'unreadable stored close date: closed (never open-ended)', $el->event( $bad )['state'] === E::CLOSED );
	$weird = $fx->event( [ 'event_status' => 'rescheduled' ] );
	$t->check( 'unknown event status: closed', $el->event( $weird )['state'] === E::CLOSED );

	// ------------------------------------------------------------ outcomes
	$t->section( 'Outcomes, duplicates, capacity (F04)' );
	$cap3 = $fx->event( [ 'rsvp_capacity' => 3 ] );
	$ada  = $repo->register( $cap3, '', 'Ada Lovelace', 'ada@example.com', [ 'affiliation' => 'Analytical Engine' ] );
	$t->check( 'first registration saved', $ada['result'] === R::SAVED && $ada['id'] > 0 && $ada['occurrence_key'] === '' );
	$dupe = $repo->register( $cap3, '', 'Ada Again', ' ADA@Example.com ', [] );
	$t->check( 'same email (any case) is a duplicate, nothing written', $dupe['result'] === R::DUPLICATE && count( $fx->rows( $cap3 ) ) === 1 );
	$repo->register( $cap3, '', 'Grace Hopper', 'grace@example.com' );
	$repo->register( $cap3, '', 'Katherine Johnson', 'katherine@example.com' );
	$over = $repo->register( $cap3, '', 'One Too Many', 'over@example.com' );
	$t->check( 'over capacity: full', $over['result'] === R::FULL );
	$t->check( 'confirmed count never exceeds capacity', $repo->count_confirmed( $cap3 ) === 3 );
	$inv = $repo->register( $cap3, '', '', 'not-an-email' );
	$t->check( 'invalid name/email: invalid', $inv['result'] === R::INVALID );
	$rows    = $fx->rows( $cap3 );
	$decoded = json_decode( (string) $rows[0]->fields, true );
	$t->check( 'answers stored', ( $decoded['affiliation'] ?? '' ) === 'Analytical Engine' );

	$t->section( 'Staff cancellation and re-registration (F07)' );
	$t->check( 'cancel frees a seat', $repo->cancel( $ada['id'] ) === 'canceled' && $repo->count_confirmed( $cap3 ) === 2 );
	$t->check( 'repeat cancel is a safe no-op', $repo->cancel( $ada['id'] ) === 'already' && $repo->count_confirmed( $cap3 ) === 2 );
	$t->check( 'cancel of a missing row', $repo->cancel( 999999999 ) === 'not_found' );
	$before = $fx->rows( $cap3 )[0];
	sleep( 1 ); // updated_at must differ from created_at
	$back = $repo->register( $cap3, '', 'Ada King', 'ada@example.com', [ 'affiliation' => 'Royal Society' ] );
	$after = $repo->get( $ada['id'] );
	$t->check( 're-register restores THE SAME row', $back['result'] === R::SAVED && ! empty( $back['restored'] ) && $back['id'] === $ada['id'] );
	$t->check( 'restore keeps created_at, sets updated_at, updates name/answers',
		$after->created_at === $before->created_at && $after->updated_at !== null && $after->full_name === 'Ada King'
		&& ( json_decode( (string) $after->fields, true )['affiliation'] ?? '' ) === 'Royal Society' && $after->status === R::STATUS_CONFIRMED );
	$t->check( 'still exactly one row per person (Ada, Grace, Katherine)', count( $fx->rows( $cap3 ) ) === 3 );
	$grace = $repo->find( $cap3, '', 'grace@example.com' );
	$repo->cancel( (int) $grace->id );
	$t->check( 'freed seat taken by someone new', $repo->register( $cap3, '', 'New Person', 'new@example.com' )['result'] === R::SAVED );
	$g2 = $repo->register( $cap3, '', 'Grace Hopper', 'grace@example.com' );
	$t->check( 'canceled person stays canceled when full', $g2['result'] === R::FULL && $repo->get( (int) $grace->id )->status === R::STATUS_CANCELLED );
	$t->check( 'count still at capacity', $repo->count_confirmed( $cap3 ) === 3 );

	// ------------------------------------------------------------ historical import
	$t->section( 'Trusted historical import (explicit path, no window/capacity, no mail)' );
	$past = $fx->event( [ 'rsvp_capacity' => 1, 'start_at' => RsvpFixtures::at( '-400 days', '18:00:00' ), 'end_at' => '' ], 'draft' );
	$fx->reset_counts();
	$h1 = $repo->import_historical( $past, 'Hist One', 'h1@example.com', [ 'source' => 'tec-import', 'legacy_tec_id' => 501, 'created_at' => '2025-03-01 10:00:00' ] );
	$h2 = $repo->import_historical( $past, 'Hist Two', 'h2@example.com', [ 'source' => 'tec-import', 'legacy_tec_id' => 502, 'created_at' => '2025-03-02 10:00:00' ] );
	$t->check( 'imports into a past draft event beyond capacity (oversold history kept)', $h1['result'] === R::SAVED && $h2['result'] === R::SAVED && $repo->count_confirmed( $past ) === 2 );
	$row = $repo->find_by_legacy_id( 502 );
	$t->check( 'provenance kept: source, legacy id, original date, whole-event', $row && $row->source === 'tec-import' && $row->created_at === '2025-03-02 10:00:00' && $row->occurrence_key === '' );
	$t->check( 'repeat import keeps the existing row (duplicate)', $repo->import_historical( $past, 'Changed', 'h1@example.com', [ 'legacy_tec_id' => 999 ] )['result'] === R::DUPLICATE
		&& $repo->find( $past, '', 'h1@example.com' )->full_name === 'Hist One' );
	$t->check( 'import sends no mail and fires no creation hook', $fx->mails === 0 && $fx->created === 0 );
	$t->check( 'public registration on that draft is refused', $repo->register( $past, '', 'Public', 'pub@example.com' )['result'] === R::CLOSED );

	// ------------------------------------------------------------ per-date scope
	$t->section( 'Per-date registration scope (F06)' );
	$first  = RsvpFixtures::at( '+7 days', '18:00:00' );
	$weekly = $fx->event( [
		'start_at'             => $first,
		'end_at'               => RsvpFixtures::at( '+7 days', '19:30:00' ),
		'recurrence_enabled'   => true,
		'recurrence_frequency' => 'weekly',
		'recurrence_interval'  => 1,
		'recurrence_weekly_days' => [ strtolower( $at( $first )->format( 'D' ) ) ],
		'recurrence_end_mode'  => 'after_count',
		'recurrence_count'     => 4,
		'rsvp_scope'           => 'occurrence',
		'rsvp_capacity'        => 1,
	] );
	$e  = $el->event( $weekly );
	$ds = array_column( $e['sessions'], 'date' );
	$t->check( 'four upcoming dates offered', count( $ds ) === 4, implode( ',', $ds ) );
	[ $d1, $d2, $d3 ] = $ds;
	$a1 = $repo->register( $weekly, $d1, 'Ada', 'ada@example.com' );
	$a2 = $repo->register( $weekly, $d2, 'Ada', 'ada@example.com' );
	$t->check( 'one email registers for two dates', $a1['result'] === R::SAVED && $a2['result'] === R::SAVED );
	$t->check( 'stored key is "{event}:{date}"', $a1['occurrence_key'] === $weekly . ':' . $d1 && $repo->find( $weekly, $weekly . ':' . $d2, 'ada@example.com' ) !== null );
	$t->check( 'same email, same FULL date: "full" like anyone else (never reveals who is registered), nothing written', $repo->register( $weekly, $d1, 'Ada', 'ada@example.com' )['result'] === R::FULL && count( $fx->rows( $weekly ) ) === 2 );
	$t->check( 'a full date refuses others', $repo->register( $weekly, $d1, 'Bob', 'bob@example.com' )['result'] === R::FULL );
	$t->check( 'a full date does not block another date', $repo->register( $weekly, $d3, 'Bob', 'bob@example.com' )['result'] === R::SAVED );
	$t->check( 'capacity is per date', $repo->count_confirmed( $weekly, $weekly . ':' . $d1 ) === 1 && $repo->count_confirmed( $weekly, $weekly . ':' . $d3 ) === 1 );
	$repo->cancel( $a1['id'] );
	$t->check( 'per-date cancel frees only that date', $repo->count_confirmed( $weekly, $weekly . ':' . $d1 ) === 0 && $repo->count_confirmed( $weekly, $weekly . ':' . $d2 ) === 1 );
	$t->check( 'someone else takes the freed date', $repo->register( $weekly, $d1, 'Bob', 'bob@example.com' )['result'] === R::SAVED );
	$t->check( 'the canceled person stays canceled while that date is full', $repo->register( $weekly, $d1, 'Ada', 'ada@example.com' )['result'] === R::FULL && $repo->get( $a1['id'] )->status === R::STATUS_CANCELLED );
	$repo->cancel( (int) $repo->find( $weekly, $weekly . ':' . $d1, 'bob@example.com' )->id );
	$back = $repo->register( $weekly, $d1, 'Ada', 'ada@example.com' );
	$t->check( 'and is restored (same row) once a place frees up', $back['result'] === R::SAVED && $back['id'] === $a1['id'] && ! empty( $back['restored'] ) );
	foreach ( [ 'missing date' => '', 'a date that is not an occurrence' => gmdate( 'Y-m-d', strtotime( $d1 . ' +1 day' ) ), 'a past date' => gmdate( 'Y-m-d', strtotime( '-3 days' ) ), 'garbage' => 'x' ] as $label => $d ) {
		$r = $repo->register( $weekly, $d, 'Mallory', 'mallory@example.com' );
		$t->check( "posted $label refused (invalid/session)", $r['result'] === R::INVALID && $r['reason'] === 'session' );
	}
	// An explicit close can only bring a date's close forward.
	$fx->update( $weekly, [ 'rsvp_closes_at' => RsvpFixtures::at( '+400 days', '00:00:00' ) ] );
	$t->check( 'late explicit close never reopens a started date', $el->event( $weekly, $at( $first )->modify( '+1 hour' ) )['sessions'][0]['date'] === $d2 );
	$fx->update( $weekly, [ 'rsvp_closes_at' => $d3 . ' 09:00:00' ] );
	$sess = $el->event( $weekly )['sessions'];
	$t->check( 'early explicit close is a deadline for every date (min of close and start)', array_column( $sess, 'date' ) === $ds
		&& $sess[1]['closes'] == $at( $d2 . ' 18:00:00' ) && $sess[2]['closes'] == $at( $d3 . ' 09:00:00' ) && $sess[3]['closes'] == $at( $d3 . ' 09:00:00' ) );
	$t->check( 'after that deadline no date is open', $el->event( $weekly, $at( $d3 . ' 09:00:00' ) )['state'] === E::CLOSED );
	$fx->update( $weekly, [ 'rsvp_closes_at' => '' ] );

	$t->section( 'Legacy whole-event rows stay whole-event (F06)' );
	$legacy = $repo->import_historical( $weekly, 'Legacy Lou', 'lou@example.com', [ 'source' => 'tec-import', 'legacy_tec_id' => 777 ] );
	$t->check( 'legacy row has occurrence_key ""', $legacy['result'] === R::SAVED && $repo->find( $weekly, '', 'lou@example.com' )->occurrence_key === '' );
	$t->check( 'legacy row does not consume a date\'s capacity', $repo->register( $weekly, $ds[3], 'Lou', 'lou@example.com' )['result'] === R::SAVED );
	$admin = new RsvpAdmin( $repo );
	$t->check( 'staff label: whole event', $admin->session_label( $weekly, '' ) === 'Whole event' );
	$t->check( 'staff label: the chosen date', strpos( $admin->session_label( $weekly, $weekly . ':' . $d1 ), $at( $d1 )->format( 'F j, Y' ) ) !== false );

	$t->section( 'Date edits never move or delete registrations (F06)' );
	$keys_before = array_map( static fn( $r ) => $r->occurrence_key, $fx->rows( $weekly ) );
	$fx->update( $weekly, [ 'start_at' => RsvpFixtures::at( '+8 days', '18:00:00' ), 'end_at' => RsvpFixtures::at( '+8 days', '19:30:00' ), 'recurrence_weekly_days' => [ strtolower( $at( RsvpFixtures::at( '+8 days', '18:00:00' ) )->format( 'D' ) ) ] ] );
	$keys_after = array_map( static fn( $r ) => $r->occurrence_key, $fx->rows( $weekly ) );
	$t->check( 'stored keys unchanged after the schedule moved', $keys_before === $keys_after );
	$admin2 = new RsvpAdmin( $repo );
	$t->check( 'staff see "Session no longer scheduled: <date>"', $admin2->session_label( $weekly, $weekly . ':' . $d1 ) === 'Session no longer scheduled: ' . $d1 );

	// ------------------------------------------------------------ failures
	$t->section( 'Injected storage failures are never success (F04)' );
	$lim   = $fx->event( [ 'rsvp_capacity' => 5 ] );
	$unlim = $fx->event( [ 'rsvp_capacity' => 0 ] );
	$table = RsvpTable::table_name();
	foreach ( [ 'limited' => $lim, 'unlimited' => $unlim ] as $label => $id ) {
		$f = $fx->break_queries( '/^\s*INSERT INTO ' . preg_quote( $table, '/' ) . '/i' );
		$r = $repo->register( $id, '', 'Ins Fail', "ins-$label@example.com" );
		$fx->unfilter( 'query', $f );
		$t->check( "$label: failed INSERT -> storage_error, no row", $r['result'] === R::STORAGE_ERROR && $fx->rows( $id ) === [] );

		$f = $fx->break_queries( '/^SELECT \* FROM ' . preg_quote( $table, '/' ) . ' WHERE event_id/i' );
		$r = $repo->register( $id, '', 'Read Fail', "read-$label@example.com" );
		$fx->unfilter( 'query', $f );
		$t->check( "$label: failed duplicate lookup -> storage_error (not \"no duplicate\")", $r['result'] === R::STORAGE_ERROR && $fx->rows( $id ) === [] );

		$f = $fx->break_queries( '/GET_LOCK/' );
		$r = $repo->register( $id, '', 'Lock Fail', "lock-$label@example.com" );
		$fx->unfilter( 'query', $f );
		$t->check( "$label: lock unavailable -> storage_error (busy)", $r['result'] === R::STORAGE_ERROR && ( $r['reason'] ?? '' ) === 'busy' );
	}
	$f = $fx->break_queries( '/FROM ' . preg_quote( $table, '/' ) . '\b/i' );
	$t->check( 'failed count read is null, never 0', $repo->count_confirmed( $lim ) === null && $repo->counts_by_scope( $lim ) === null && $repo->for_event( $lim ) === null );
	$fx->unfilter( 'query', $f );
	$repo->register( $lim, '', 'Dup Check', 'dupcheck@example.com' );
	// A duplicate-key error is a duplicate only when a lookup confirms the row:
	// force the pre-check to miss, so the INSERT itself hits the unique key.
	$f = $fx->filter( 'query', static function ( $sql ) use ( $table ) {
		static $done = false;
		if ( ! $done && strpos( $sql, 'SELECT * FROM ' . $table . ' WHERE event_id' ) === 0 && strpos( $sql, 'dupcheck@' ) !== false ) {
			$done = true; // only the pre-check misses; the confirming lookup is real
			return str_replace( 'dupcheck@example.com', 'nobody-here@example.com', $sql );
		}
		return $sql;
	} );
	$r = $repo->register( $lim, '', 'Dup Check', 'dupcheck@example.com' );
	$fx->unfilter( 'query', $f );
	$t->check( 'MySQL 1062 confirmed by lookup -> duplicate', $r['result'] === R::DUPLICATE && count( $fx->rows( $lim ) ) === 1 );

	$wpdb->query( "RENAME TABLE {$table} TO {$table}_away" );
	$r1 = $repo->register( $lim, '', 'Gone', 'gone@example.com' );
	$r2 = $repo->register( $unlim, '', 'Gone', 'gone@example.com' );
	$c  = $repo->count_confirmed( $lim );
	$wpdb->query( "RENAME TABLE {$table}_away TO {$table}" );
	$t->check( 'missing table: storage_error for limited and unlimited', $r1['result'] === R::STORAGE_ERROR && $r2['result'] === R::STORAGE_ERROR );
	$t->check( 'missing table: count is null, not 0', $c === null );
	$t->check( 'cancel against a broken read reports storage_error', ( function () use ( $fx, $repo, $table ) {
		$f = $fx->break_queries( '/^SELECT \* FROM ' . preg_quote( $table, '/' ) . ' WHERE id/i' );
		$out = $repo->cancel( 1 );
		$fx->unfilter( 'query', $f );
		return $out;
	} )() === R::STORAGE_ERROR );

	$t->section( 'The RSVP tools refuse to run over the web, cleanly (F19)' );
	// A CGI request to php-cgi stands in for a browser requesting the file:
	// a web SAPI, so no STDERR, and the response status is printed.
	$cgi = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . ( PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi' );
	if ( ! is_file( $cgi ) ) {
		echo '  [SKIP] no php-cgi next to ' . PHP_BINARY . "\n";
	} else {
		foreach ( [ 'import-tec-rsvps.php', 'verify-rsvp-import.php' ] as $tool ) {
			$env  = getenv() + [ 'REDIRECT_STATUS' => '200', 'REQUEST_METHOD' => 'GET', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SCRIPT_FILENAME' => dirname( __DIR__ ) . '/tools/' . $tool ];
			$proc = proc_open( [ $cgi, '-n', '-d', 'display_errors=1' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, $env );
			fclose( $pipes[0] );
			$out  = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $proc );
			$t->check( "$tool over the web: 403 and a plain message; no error, no server path", strpos( $out, 'Status: 403' ) !== false && strpos( $out, 'runs only from WP-CLI' ) !== false && stripos( $out, 'error' ) === false && strpos( $out, $tool ) === false, trim( $out ) );
		}
	}
} finally {
	$fx->cleanup();
}

$t->done();
