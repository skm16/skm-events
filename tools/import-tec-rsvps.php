<?php
/**
 * Migrate The Events Calendar RSVP attendees into the SKM RSVP table.
 *
 * Source: `tribe_rsvp_attendees` posts (name/email/status in postmeta).
 * Target: wp_skm_event_rsvps, via RsvpRepository::import_historical() — the
 * explicit trusted path for history: same name/email validation as the public
 * form, but no publication, window or capacity check (the source was oversold),
 * rows are whole-event (occurrence_key ''), an existing row for the same
 * (event, email) is kept, and no email is ever sent.
 *
 * Events are matched on `_skm_import_tec_id`, the key the event importer wrote.
 * Titles are NOT used: they collide and change. Slugs are not used either —
 * TEC's slugs ("annualforum2025") differ from the imported post slugs.
 *
 * Rows are written with source='tec-import' and legacy_tec_id=<attendee post>,
 * so a re-run is idempotent and a bad run can be deleted by that column alone.
 *
 * Dry run by default. Set SKM_APPLY=1 to write.
 *
 * Run via: wp eval-file tools/import-tec-rsvps.php
 */

// WP-CLI only. Requested over the web there is no STDERR (writing to it was a
// fatal error that printed the server path), and a data-writing tool must not
// run from a URL, even when something includes it inside WordPress.
if ( PHP_SAPI !== 'cli' || ! defined( 'ABSPATH' ) ) {
	if ( PHP_SAPI === 'cli' ) {
		fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	} else {
		http_response_code( 403 );
		echo "This tool runs only from WP-CLI.\n";
	}
	exit( 1 );
}

global $wpdb;

$apply = getenv( 'SKM_APPLY' ) === '1';
echo $apply ? "APPLYING\n\n" : "DRY RUN (set SKM_APPLY=1 to write)\n\n";

if ( ! class_exists( '\SkmEvents\Rsvp\RsvpTable' ) || ! \SkmEvents\Rsvp\RsvpTable::exists() ) {
	fwrite( STDERR, "The SKM RSVP table is missing. Activate/upgrade the plugin first.\n" );
	exit( 1 );
}

$repo = new \SkmEvents\Rsvp\RsvpRepository();

/** Map a TEC event ID to its imported SKM event, or 0. */
$resolve_event = static function ( int $tec_id ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p
		 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_skm_import_tec_id'
		 WHERE p.post_type = 'skm_event' AND m.meta_value = %d
		 LIMIT 1",
		$tec_id
	) );
};

// Pull every attendee with its meta in one pass rather than N queries per row.
$attendees = $wpdb->get_results(
	"SELECT p.ID, p.post_date,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_full_name' THEN m.meta_value END) AS full_name,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_email'     THEN m.meta_value END) AS email,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_status'    THEN m.meta_value END) AS status,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_event'     THEN m.meta_value END) AS tec_event
	 FROM {$wpdb->posts} p
	 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
	 WHERE p.post_type = 'tribe_rsvp_attendees'
	 GROUP BY p.ID, p.post_date
	 ORDER BY p.ID"
);

printf( "attendees found: %d\n\n", count( $attendees ) );

$event_cache = [];
$stats = [
	'imported'        => 0,
	'duplicate'       => 0,  // same person already on the same event
	'already_present' => 0,  // from a previous run of this script
	'no_event'        => 0,
	'invalid'         => 0,
	'failed'          => 0,
];
$per_event = [];
$unmatched = [];
$seen      = []; // dry-run only: (event|email) pairs this run would have written

foreach ( $attendees as $a ) {
	$tec_event = (int) $a->tec_event;
	$email     = strtolower( trim( (string) $a->email ) );
	$name      = trim( (string) $a->full_name );

	if ( $email === '' || ! is_email( $email ) || $name === '' ) {
		$stats['invalid']++;
		continue;
	}

	if ( ! array_key_exists( $tec_event, $event_cache ) ) {
		$event_cache[ $tec_event ] = $resolve_event( $tec_event );
	}
	$event_id = $event_cache[ $tec_event ];

	if ( $event_id === 0 ) {
		$stats['no_event']++;
		$unmatched[ $tec_event ] = ( $unmatched[ $tec_event ] ?? 0 ) + 1;
		continue;
	}

	$label = sprintf( '#%d %s', $event_id, substr( (string) get_the_title( $event_id ), 0, 44 ) );
	$per_event[ $label ] = $per_event[ $label ] ?? [ 'in' => 0, 'ok' => 0, 'dupe' => 0 ];
	$per_event[ $label ]['in']++;

	if ( ! $apply ) {
		// Predict the outcome without writing. find() only sees what is
		// already stored, so it must be combined with what THIS run would
		// write — the source holds 8 repeat sign-ups (one person registered
		// five times), and the unique key collapses them. Checking the table
		// alone would predict 285 and the real run would write 273.
		$seen_key = $event_id . '|' . $email;
		try {
			$present = $repo->find( $event_id, '', $email ) !== null;
		} catch ( \RuntimeException $e ) {
			$stats['failed']++;
			printf( "  FAILED lookup for attendee #%d: %s\n", $a->ID, $e->getMessage() );
			continue;
		}
		if ( isset( $seen[ $seen_key ] ) || $present ) {
			$stats['already_present']++;
			$per_event[ $label ]['dupe']++;
		} else {
			$seen[ $seen_key ] = true;
			$stats['imported']++;
			$per_event[ $label ]['ok']++;
		}
		continue;
	}

	// Historical rows: the event is long past and some were oversold at source,
	// so the trusted import path applies neither the window nor capacity.
	$result = $repo->import_historical(
		$event_id,
		$name,
		$email,
		[
			'status'        => 'confirmed',
			'source'        => 'tec-import',
			'legacy_tec_id' => (int) $a->ID,
			'created_at'    => (string) $a->post_date,
			'wp_user_id'    => 0,
		]
	);

	if ( $result['result'] === \SkmEvents\Rsvp\RsvpRepository::SAVED ) {
		$stats['imported']++;
		$per_event[ $label ]['ok']++;
		continue;
	}

	if ( $result['result'] === \SkmEvents\Rsvp\RsvpRepository::DUPLICATE ) {
		$stats['duplicate']++;
		$per_event[ $label ]['dupe']++;
		continue;
	}

	$stats['failed']++;
	printf( "  FAILED attendee #%d: %s\n", $a->ID, $result['result'] );
}

echo "per event:\n";
foreach ( $per_event as $label => $c ) {
	printf( "  %-52s in=%-4d written=%-4d collapsed=%d\n", $label, $c['in'], $c['ok'], $c['dupe'] );
}

echo "\ntotals:\n";
foreach ( $stats as $k => $v ) {
	printf( "  %-16s %d\n", $k, $v );
}

if ( $unmatched ) {
	echo "\nunmatched TEC events (no _skm_import_tec_id match):\n";
	foreach ( $unmatched as $tec_id => $n ) {
		printf( "  TEC #%-8s %d attendee(s)  %s\n", $tec_id, $n, get_the_title( (int) $tec_id ) );
	}
}

// Read the table back. The script's own counters describe what it believed it
// did; only a re-read shows what is actually stored.
$table = \SkmEvents\Rsvp\RsvpTable::table_name();
echo "\nverification (read back from the table):\n";
printf( "  rows with source='tec-import': %d\n",
	(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'tec-import'" ) );
printf( "  distinct emails:               %d\n",
	(int) $wpdb->get_var( "SELECT COUNT(DISTINCT email) FROM {$table} WHERE source = 'tec-import'" ) );
printf( "  total rows in table:           %d\n",
	(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );

// The table holds rows from THIS run plus any earlier one, so the stored count
// is compared against the source's unique (event,email) pairs — not against
// this run's insert count, which is 0 on an idempotent re-run.
$expected = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM (
	   SELECT ev.meta_value e, LOWER(TRIM(em.meta_value)) m
	   FROM {$wpdb->posts} p
	   JOIN {$wpdb->postmeta} ev ON ev.post_id = p.ID AND ev.meta_key = '_tribe_rsvp_event'
	   JOIN {$wpdb->postmeta} em ON em.post_id = p.ID AND em.meta_key = '_tribe_rsvp_email'
	   WHERE p.post_type = 'tribe_rsvp_attendees'
	   GROUP BY ev.meta_value, LOWER(TRIM(em.meta_value))
	 ) x"
);
$actual = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'tec-import'" );
if ( $apply && $actual !== $expected ) {
	printf( "\nMISMATCH: source has %d unique (event,email) pairs, table holds %d\n", $expected, $actual );
	exit( 1 );
}
if ( $apply ) {
	printf( "  reconciled against source:     %d unique pairs = %d stored\n", $expected, $actual );
}

echo "\n" . ( $apply ? "done\n" : "dry run only — no rows written\n" );
