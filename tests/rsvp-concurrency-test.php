<?php
/**
 * F08: the capacity and uniqueness guarantees under GENUINELY simultaneous
 * registrations — separate PHP processes, each with its own database
 * connection, released together from a starting gate.
 *
 * How: the parent takes a MySQL named lock (the gate) and launches N copies of
 * tests/rsvp-concurrency-child.php through the same WP-CLI / PHP binary it runs
 * under. Each child loads WordPress, warms up, then blocks on GET_LOCK(gate).
 * When information_schema shows all N waiting, the parent releases the gate
 * and every child runs its registration at once. Results are read back from
 * the children AND from the table.
 *
 * Scenarios: the last seat (capacity 1) and a small capacity with distinct
 * emails; the same email from many processes (unlimited and limited);
 * re-registration of a canceled row racing new people for one seat; a staff
 * cancellation racing new registrations; per-date capacity on two dates. A
 * final DIAGNOSTIC race runs the bare INSERT ... SELECT without the named lock
 * (each held 200 ms so they overlap) to record how this server behaves
 * without serialization: informational — the shipped code always takes the
 * lock. On MySQL 8.0.35 / InnoDB / REPEATABLE-READ it does not oversell, but
 * all but one overlapping statement fail with deadlock 1213 — failures the
 * 1.8 code reported to visitors as success.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/rsvp-concurrency-test.php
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

$table = RsvpTable::table_name();
printf(
	"MySQL %s, isolation %s, table engine %s, autocommit %s\n",
	$wpdb->get_var( 'SELECT @@version' ),
	$wpdb->get_var( 'SELECT @@transaction_isolation' ),
	$wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ),
	$wpdb->get_var( 'SELECT @@autocommit' )
);

/**
 * Launch one child per spec, release them together, return their results.
 *
 * @param list<array<string,string>> $specs SKM_RACE_* environment per child
 * @return list<array<string,mixed>>
 */
$race = static function ( array $specs ) use ( $wpdb ): array {
	$gate = 'skm_gate_' . md5( DB_NAME . uniqid( '', true ) );
	if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $gate ) ) !== '1' ) {
		throw new RuntimeException( 'could not take the gate' );
	}
	// Re-launch WP-CLI exactly as this test was launched, with the child file.
	$argv = $_SERVER['argv'];
	$cmd  = [ PHP_BINARY, '-c', (string) php_ini_loaded_file(), '-d', 'display_errors=stderr', $argv[0] ];
	foreach ( array_slice( $argv, 1 ) as $a ) {
		if ( strpos( $a, '--' ) === 0 ) {
			$cmd[] = $a;
		}
	}
	array_push( $cmd, 'eval-file', __DIR__ . '/rsvp-concurrency-child.php' );

	$procs = [];
	foreach ( $specs as $spec ) {
		$env   = array_merge( getenv(), [ 'SKM_RACE_GATE' => $gate ], $spec );
		$p     = proc_open( $cmd, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, $env );
		$procs[] = [ $p, $pipes ];
	}

	// Wait until every child is blocked on the gate.
	$waiting  = 0;
	$deadline = microtime( true ) + 180;
	while ( microtime( true ) < $deadline ) {
		$waiting = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE %s AND ID <> CONNECTION_ID()',
			'SELECT GET_LOCK(\'' . $gate . '\'%'
		) );
		if ( $waiting >= count( $specs ) ) {
			break;
		}
		usleep( 100000 );
	}
	$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $gate ) );

	$results = [];
	foreach ( $procs as [ $p, $pipes ] ) {
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $p );
		if ( preg_match( '/^RACE (\{.*\})\r?$/m', (string) $out, $m ) ) {
			$results[] = json_decode( $m[1], true ) + [ 'gate_waiting' => $waiting ];
		} else {
			$results[] = [ 'result' => 'child failed', 'gate_waiting' => $waiting, 'error' => trim( (string) $out . ' ' . preg_replace( '/^.*(already defined|imagick).*$/m', '', (string) $err ) ) ];
		}
	}
	return $results;
};

/** Print and summarise one race. */
$report = static function ( string $label, array $results, int $stored ) use ( $t ): array {
	$by = [];
	$dl = 0;
	$lw = 0;
	$ms = [];
	foreach ( $results as $r ) {
		$by[ $r['result'] ] = ( $by[ $r['result'] ] ?? 0 ) + 1;
		$dl += (int) ( $r['deadlocks'] ?? 0 );
		$lw += (int) ( $r['lockwaits'] ?? 0 );
		$ms[] = (float) ( $r['ms'] ?? 0 );
		if ( $r['result'] === 'child failed' ) {
			echo '    child error: ' . substr( (string) $r['error'], 0, 400 ) . PHP_EOL;
		}
	}
	ksort( $by );
	$outcomes = implode( ', ', array_map( static fn( $k, $v ) => "$k=$v", array_keys( $by ), $by ) );
	printf(
		"  %s\n    attempts=%d gate_waiting=%d outcomes[%s] stored_confirmed=%d deadlocks(1213)=%d lock_waits(1205)=%d slowest=%.0fms\n",
		$label,
		count( $results ),
		(int) ( $results[0]['gate_waiting'] ?? 0 ),
		$outcomes,
		$stored,
		$dl,
		$lw,
		$ms ? max( $ms ) : 0
	);
	if ( $dl + $lw > 0 && strpos( $label, 'informational' ) === false ) {
		echo "    -> each deadlock / lock wait was retried by the repository (InnoDB rolled the statement back); the outcomes above are the final ones\n";
	}
	$t->check( "$label: every process started together and reported", ! isset( $by['child failed'] ) && (int) ( $results[0]['gate_waiting'] ?? 0 ) === count( $results ) );
	return $by + [ 'saved' => 0, 'full' => 0, 'duplicate' => 0, 'storage_error' => 0, '_deadlocks' => $dl ];
};

$emails = static fn( string $prefix, int $n ): array => array_map( static fn( $i ) => "{$prefix}{$i}@example.com", range( 1, $n ) );
// SKM_RACE_SLOW holds each seat-taking statement 200 ms, so the competitors'
// critical sections certainly overlap (see the child).
$reg    = static fn( int $event, string $email, string $date = '' ): array => [ 'SKM_RACE_MODE' => 'register', 'SKM_RACE_EVENT' => (string) $event, 'SKM_RACE_EMAIL' => $email, 'SKM_RACE_DATE' => $date, 'SKM_RACE_SLOW' => '1' ];

try {
	$t->section( 'The last seat: capacity 1, 10 distinct people at once' );
	$ev = $fx->event( [ 'rsvp_capacity' => 1 ] );
	$by = $report( 'capacity 1', $race( array_map( static fn( $e ) => $reg( $ev, $e ), $emails( 'last', 10 ) ) ), (int) $repo->count_confirmed( $ev ) );
	$t->check( 'exactly 1 confirmed', $by['saved'] === 1 && $repo->count_confirmed( $ev ) === 1 && count( $fx->rows( $ev ) ) === 1 );
	$t->check( 'the other 9 told "full" (never success, never a storage error)', $by['full'] === 9 );

	$t->section( 'Capacity 3, 12 distinct people at once' );
	$ev = $fx->event( [ 'rsvp_capacity' => 3 ] );
	$by = $report( 'capacity 3', $race( array_map( static fn( $e ) => $reg( $ev, $e ), $emails( 'three', 12 ) ) ), (int) $repo->count_confirmed( $ev ) );
	$t->check( 'exactly 3 confirmed, never more', $by['saved'] === 3 && $repo->count_confirmed( $ev ) === 3 && count( $fx->rows( $ev ) ) === 3 );
	$t->check( 'every accepted result is a stored row (no phantom success)', $by['saved'] + $by['full'] === 12 );

	$t->section( 'Same email from 8 processes at once' );
	foreach ( [ 'unlimited' => 0, 'capacity 5' => 5 ] as $label => $cap ) {
		$ev = $fx->event( [ 'rsvp_capacity' => $cap ] );
		$by = $report( "same email, $label", $race( array_fill( 0, 8, $reg( $ev, 'same@example.com' ) ) ), (int) $repo->count_confirmed( $ev ) );
		$t->check( "$label: one row, one saved, 7 duplicates", count( $fx->rows( $ev ) ) === 1 && $by['saved'] === 1 && $by['duplicate'] === 7 );
	}

	$t->section( 'Re-registration of a canceled row racing new people for one seat' );
	$ev  = $fx->event( [ 'rsvp_capacity' => 1 ] );
	$ada = $repo->register( $ev, '', 'Ada', 'ada@example.com' );
	$repo->cancel( (int) $ada['id'] );
	$specs = array_merge( array_fill( 0, 4, $reg( $ev, 'ada@example.com' ) ), array_map( static fn( $e ) => $reg( $ev, $e ), $emails( 'newcomer', 4 ) ) );
	$by    = $report( 'restore vs new, capacity 1', $race( $specs ), (int) $repo->count_confirmed( $ev ) );
	$ada_rows = array_filter( $fx->rows( $ev ), static fn( $r ) => $r->email === 'ada@example.com' );
	$t->check( 'exactly 1 confirmed', $repo->count_confirmed( $ev ) === 1 && $by['saved'] === 1 );
	$t->check( 'Ada still has exactly one row (restored or left canceled, never duplicated)', count( $ada_rows ) === 1 );

	$t->section( 'Staff cancellation racing 6 new registrations (capacity 1, seat taken)' );
	$ev  = $fx->event( [ 'rsvp_capacity' => 1 ] );
	$bob = $repo->register( $ev, '', 'Bob', 'bob@example.com' );
	$specs   = array_map( static fn( $e ) => $reg( $ev, $e ), $emails( 'hopeful', 6 ) );
	$specs[] = [ 'SKM_RACE_MODE' => 'cancel', 'SKM_RACE_EVENT' => (string) $ev, 'SKM_RACE_ROW' => (string) $bob['id'], 'SKM_RACE_EMAIL' => 'staff' ];
	$res     = $race( $specs );
	$by      = $report( 'cancel vs register', $res, (int) $repo->count_confirmed( $ev ) );
	$t->check( 'the cancellation succeeded', ( $by['canceled'] ?? 0 ) === 1 );
	$t->check( 'never more than capacity, and every "saved" is a stored confirmed row',
		$repo->count_confirmed( $ev ) <= 1 && $by['saved'] === $repo->count_confirmed( $ev ) && $by['saved'] + $by['full'] === 6 );

	$t->section( 'Per-date capacity 1 on two dates, 6 people per date at once' );
	$first = RsvpFixtures::at( '+5 days', '10:00:00' );
	$ev    = $fx->event( [
		'start_at'             => $first,
		'end_at'               => RsvpFixtures::at( '+5 days', '11:00:00' ),
		'recurrence_enabled'   => true,
		'recurrence_frequency' => 'daily',
		'recurrence_interval'  => 1,
		'recurrence_end_mode'  => 'after_count',
		'recurrence_count'     => 2,
		'rsvp_scope'           => 'occurrence',
		'rsvp_capacity'        => 1,
	] );
	$dates = array_column( ( new RsvpEligibility() )->event( $ev )['sessions'], 'date' );
	$specs = [];
	foreach ( $dates as $d ) {
		foreach ( $emails( 'day', 6 ) as $e ) {
			$specs[] = $reg( $ev, $e, $d );
		}
	}
	$by = $report( 'per-date', $race( $specs ), count( array_filter( $fx->rows( $ev ), static fn( $r ) => $r->status === 'confirmed' ) ) );
	$t->check( 'exactly 1 confirmed on each date', count( $dates ) === 2 && $repo->count_confirmed( $ev, $ev . ':' . $dates[0] ) === 1 && $repo->count_confirmed( $ev, $ev . ':' . $dates[1] ) === 1 && $by['saved'] === 2 );

	// ---- Abuse limits (review R01): the per-client and per-address limits
	// must hold when the requests arrive together, through the real form.
	$limits = \SkmEvents\Rsvp\RsvpTable::limits_table_name();
	$uses   = static fn( string $kind, string $who ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$limits} WHERE bucket = %s", $kind . ':' . wp_hash( $who ) ) );
	$submit = static fn( int $event, string $email, string $client ): array => [ 'SKM_RACE_MODE' => 'submit', 'SKM_RACE_EVENT' => (string) $event, 'SKM_RACE_EMAIL' => $email, 'SKM_RACE_CLIENT' => $client ];

	$t->section( 'Per-client limit: one client with 9 of its 10 uses taken, 12 submissions at once' );
	$fx->clear_limits();
	$client = '203.0.113.7';
	for ( $i = 0; $i < 9; $i++ ) {
		$repo->reserve( 'c', $client, 10, 10 * MINUTE_IN_SECONDS );
	}
	$ev  = $fx->event( [], 'publish', 'Client limit race' );
	$res = $race( array_map( static fn( $e ) => $submit( $ev, $e, $client ), $emails( 'client', 12 ) ) );
	$by  = $report( 'per-client limit', $res, count( $fx->rows( $ev ) ) );
	$t->check( 'exactly one more submission allowed; the other 11 told "please wait"', $by['saved'] === 1 && ( $by['invalid/wait'] ?? 0 ) === 11, wp_json_encode( $by ) );
	$t->check( 'the refused submissions stored nothing and mailed nothing', count( $fx->rows( $ev ) ) === 1 && array_sum( array_column( $res, 'mails' ) ) === 1 );
	$t->check( 'no use was lost: the client holds exactly 10, and the next is refused', $uses( 'c', $client ) === 10 && $repo->reserve( 'c', $client, 10, 10 * MINUTE_IN_SECONDS ) === false );

	$t->section( 'Per-address mail limit: one address with 2 of its 3 confirmations used, 12 registrations to 12 events at once' );
	$fx->clear_limits();
	$addr = 'racer-mail@example.com';
	$repo->reserve( 'm', $addr, 3, DAY_IN_SECONDS );
	$repo->reserve( 'm', $addr, 3, DAY_IN_SECONDS );
	$evs      = array_map( static fn( $i ) => $fx->event( [], 'publish', "Mail limit race $i" ), range( 1, 12 ) );
	$res      = $race( array_map( static fn( $e ) => $submit( $e, $addr, '' ), $evs ) );
	$stored   = array_sum( array_map( static fn( $e ) => count( $fx->rows( $e ) ), $evs ) );
	$by       = $report( 'per-address mail limit', $res, $stored );
	$statuses = array_count_values( array_column( $res, 'mail_status' ) );
	$t->check( 'all 12 registrations saved', $by['saved'] === 12 && $stored === 12 );
	$t->check( 'exactly one more confirmation sent; the other 11 recorded "throttled"', array_sum( array_column( $res, 'mails' ) ) === 1 && ( $statuses['sent'] ?? 0 ) === 1 && ( $statuses['throttled'] ?? 0 ) === 11, wp_json_encode( $statuses ) );
	$t->check( 'no use was lost: the address holds exactly 3', $uses( 'm', $addr ) === 3 );

	$t->section( 'Different clients do not hold each other up: 12 clients, 12 submissions at once' );
	$fx->clear_limits();
	$ev = $fx->event( [], 'publish', 'Distinct clients' );
	$by = $report( 'distinct clients', $race( array_map( static fn( $i ) => $submit( $ev, "dc{$i}@example.com", "198.51.100.{$i}" ), range( 1, 12 ) ) ), count( $fx->rows( $ev ) ) );
	$t->check( 'all twelve allowed', $by['saved'] === 12 );
	$fx->clear_limits();

	$t->section( 'DIAGNOSTIC: the bare INSERT ... SELECT without the named lock (capacity 1, 10 overlapping)' );
	$ev  = $fx->event( [ 'rsvp_capacity' => 1 ] );
	$raw = array_map( static fn( $e ) => [ 'SKM_RACE_MODE' => 'raw_slow', 'SKM_RACE_EVENT' => (string) $ev, 'SKM_RACE_EMAIL' => $e, 'SKM_RACE_CAP' => '1' ], $emails( 'raw', 10 ) );
	$by  = $report( 'unlocked statement (informational)', $race( $raw ), (int) $repo->count_confirmed( $ev ) );
	printf( "    -> without the lock: %d saved, %d full, %d failed with an error (deadlocks seen: %d). The shipped code serializes per scope instead.\n",
		$by['saved'], $by['full'], count( $raw ) - $by['saved'] - $by['full'], $by['_deadlocks'] );
} finally {
	$fx->cleanup();
}

$t->done();
