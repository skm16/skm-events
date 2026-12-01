<?php
/**
 * One competitor in tests/rsvp-concurrency-test.php. Not a test on its own:
 * the parent launches many of these as separate PHP processes (separate
 * database connections) and holds a MySQL named lock as a starting gate.
 *
 * Everything that does not compete (loading WordPress, autoloading classes,
 * reading the event's settings) happens BEFORE the gate, so the competing
 * statements start together. The result is printed as one "RACE {json}" line.
 *
 * Input (environment): SKM_RACE_GATE, SKM_RACE_MODE (register | cancel | submit | raw),
 * SKM_RACE_EVENT, SKM_RACE_DATE, SKM_RACE_EMAIL, SKM_RACE_ROW, SKM_RACE_CAP, SKM_RACE_CLIENT.
 */

require __DIR__ . '/support/wp-test.php'; // disposable-database tripwire

use SkmEvents\Rsvp\RsvpEligibility;
use SkmEvents\Rsvp\RsvpRepository;
use SkmEvents\Rsvp\RsvpTable;

global $wpdb, $EZSQL_ERROR;

$gate  = (string) getenv( 'SKM_RACE_GATE' );
$mode  = (string) getenv( 'SKM_RACE_MODE' );
$event = (int) getenv( 'SKM_RACE_EVENT' );
$date  = (string) getenv( 'SKM_RACE_DATE' );
$email = (string) getenv( 'SKM_RACE_EMAIL' );

$repo = new RsvpRepository();
( new RsvpEligibility() )->event( $event ); // warm caches outside the race
$repo->capacity( $event );
$table = RsvpTable::table_name();

// SKM_RACE_SLOW: hold every seat-taking statement (the capacity-bounded
// INSERT and the restore UPDATE) for 200 ms inside its seat count, so the
// competitors' critical sections are certain to overlap. The repository's
// own code path is unchanged; only the SQL it sends is slowed.
if ( getenv( 'SKM_RACE_SLOW' ) ) {
	add_filter( 'query', static function ( $sql ) use ( $table ) {
		return preg_match( '/^\s*(INSERT INTO|UPDATE) ' . preg_quote( $table, '/' ) . '\b/', (string) $sql )
			? str_replace( 'SELECT COUNT(*) ', 'SELECT COUNT(*) + SLEEP(0.2) ', (string) $sql )
			: $sql;
	} );
}

// 'submit' mode drives the public form (nonce, size and abuse limits, mail),
// with outgoing mail captured, not sent. Built before the gate.
$mails = 0;
if ( $mode === 'submit' ) {
	add_filter( 'pre_wp_mail', static function () use ( &$mails ) {
		$mails++;
		return true;
	}, 1 );
	$form = new \SkmEvents\Rsvp\RsvpForm( $repo );
	$post = [
		'skm_rsvp_action' => 'skm_rsvp',
		'skm_rsvp_event'  => (string) $event,
		'skm_rsvp_name'   => 'Racer',
		'skm_rsvp_email'  => $email,
		'skm_rsvp_date'   => $date,
		'_skm_rsvp_nonce' => wp_create_nonce( 'skm_rsvp_submit_' . $event ),
	];
	new \SkmEvents\Rsvp\RsvpMailer(); // autoload outside the race
}

// The gate: blocks until the parent releases it; then each child passes
// straight through (GET_LOCK + immediate RELEASE_LOCK), microseconds apart.
$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 120)', $gate ) );
$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $gate ) );
$EZSQL_ERROR = [];
$t0          = microtime( true );

$out = [ 'mode' => $mode, 'email' => $email ];
switch ( $mode ) {
	case 'register':
		$r             = $repo->register( $event, $date, 'Racer', $email );
		$out['result'] = $r['result'];
		$out['reason'] = $r['reason'] ?? '';
		break;

	case 'cancel':
		$out['result'] = $repo->cancel( (int) getenv( 'SKM_RACE_ROW' ) );
		break;

	case 'submit':
		$o             = $form->submit( $post, (string) getenv( 'SKM_RACE_CLIENT' ) );
		$out['result'] = $o['code'] === RsvpRepository::SAVED ? 'saved' : $o['code'] . ( $o['reason'] !== '' ? '/' . $o['reason'] : '' );
		$out['mails']  = $mails;
		$out['mail_status'] = $o['id'] > 0 ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT mail_status FROM {$table} WHERE id = %d", $o['id'] ) ) : '';
		break;

	case 'raw':
	case 'raw_slow':
		// DIAGNOSTIC ONLY: the bare capacity-bounded INSERT ... SELECT, with no
		// named lock, to record how this server behaves without serialization.
		// raw_slow holds the count for 200 ms (SLEEP inside the subquery) so
		// the competing statements are certain to overlap.
		$cap   = (int) getenv( 'SKM_RACE_CAP' );
		$sleep = $mode === 'raw_slow' ? ' + SLEEP(0.2)' : '';
		$wpdb->hide_errors();
		$n = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (event_id, occurrence_key, full_name, email, status, fields, created_at)
			 SELECT %d, '', 'Raw', %s, 'confirmed', '[]', NOW() FROM DUAL
			 WHERE ( SELECT COUNT(*){$sleep} FROM {$table} WHERE event_id = %d AND occurrence_key = '' AND status = 'confirmed' ) < %d",
			$event,
			$email,
			$event,
			$cap
		) );
		$out['result'] = $n === false ? 'error ' . mysqli_errno( $wpdb->dbh ) : ( $n === 1 ? 'saved' : 'full' );
		break;
}

$out['ms']        = (int) round( ( microtime( true ) - $t0 ) * 1000 );
$out['deadlocks'] = 0;
$out['lockwaits'] = 0;
foreach ( (array) $EZSQL_ERROR as $e ) {
	$out['deadlocks'] += strpos( (string) $e['error_str'], 'Deadlock' ) !== false ? 1 : 0;
	$out['lockwaits'] += strpos( (string) $e['error_str'], 'Lock wait timeout' ) !== false ? 1 : 0;
}
echo 'RACE ' . wp_json_encode( $out ) . PHP_EOL;
