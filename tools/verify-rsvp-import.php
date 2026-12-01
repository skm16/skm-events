<?php
/** Independent verification of the RSVP migration. READ-ONLY. Run via: wp eval-file tools/verify-rsvp-import.php */

// WP-CLI only: requested over the web, $wpdb is undefined (a fatal error that
// printed the server path) and the report lists attendee data.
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
$table = $wpdb->prefix . 'skm_event_rsvps';
$fail = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fail ) {
	printf( "  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail ? "  ($detail)" : '' );
	if ( ! $ok ) { $fail++; }
};

// Rebuild the expectation from the SOURCE, not from the importer's output.
$src_total = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='tribe_rsvp_attendees'" );
$src_pairs = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM (
	   SELECT ev.meta_value e, LOWER(TRIM(em.meta_value)) m
	   FROM {$wpdb->posts} p
	   JOIN {$wpdb->postmeta} ev ON ev.post_id=p.ID AND ev.meta_key='_tribe_rsvp_event'
	   JOIN {$wpdb->postmeta} em ON em.post_id=p.ID AND em.meta_key='_tribe_rsvp_email'
	   WHERE p.post_type='tribe_rsvp_attendees'
	   GROUP BY ev.meta_value, LOWER(TRIM(em.meta_value))
	 ) x" );
$src_emails = (int) $wpdb->get_var(
	"SELECT COUNT(DISTINCT LOWER(TRIM(meta_value))) FROM {$wpdb->postmeta}
	 WHERE meta_key='_tribe_rsvp_email'" );

$got_rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source='tec-import'" );
$got_emails = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT email) FROM {$table} WHERE source='tec-import'" );

echo "=== source vs destination ===\n";
printf( "  source attendee rows:        %d\n", $src_total );
printf( "  source unique (event,email): %d\n", $src_pairs );
printf( "  imported rows:               %d\n", $got_rows );
$check( 'every unique (event,email) pair was migrated', $got_rows === $src_pairs,
	"src $src_pairs / got $got_rows" );
$check( 'no distinct person was lost', $got_emails === $src_emails,
	"src $src_emails / got $got_emails" );

echo "\n=== per-event reconciliation ===\n";
$rows = $wpdb->get_results(
	"SELECT ev.meta_value tec_id, COUNT(DISTINCT LOWER(TRIM(em.meta_value))) uniq
	 FROM {$wpdb->posts} p
	 JOIN {$wpdb->postmeta} ev ON ev.post_id=p.ID AND ev.meta_key='_tribe_rsvp_event'
	 JOIN {$wpdb->postmeta} em ON em.post_id=p.ID AND em.meta_key='_tribe_rsvp_email'
	 WHERE p.post_type='tribe_rsvp_attendees'
	 GROUP BY ev.meta_value" );
foreach ( $rows as $r ) {
	$skm = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p
		 JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_skm_import_tec_id'
		 WHERE p.post_type='skm_event' AND m.meta_value=%d LIMIT 1", $r->tec_id ) );
	$n = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$table} WHERE event_id=%d AND source='tec-import'", $skm ) );
	printf( "  TEC #%-6s -> SKM #%-7s unique-src=%-4d stored=%-4d %s\n",
		$r->tec_id, $skm, $r->uniq, $n, $n === (int) $r->uniq ? 'ok' : 'MISMATCH' );
	if ( $n !== (int) $r->uniq ) { $fail++; }
}

echo "\n=== data fidelity ===\n";
$bad_email = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM {$table} WHERE source='tec-import' AND (email='' OR email NOT LIKE '%@%')" );
$check( 'no blank/malformed emails stored', $bad_email === 0 );
$bad_name = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM {$table} WHERE source='tec-import' AND TRIM(full_name)=''" );
$check( 'no blank names stored', $bad_name === 0 );
$no_legacy = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM {$table} WHERE source='tec-import' AND legacy_tec_id=0" );
$check( 'every row keeps its legacy_tec_id provenance', $no_legacy === 0 );
$bad_status = (int) $wpdb->get_var(
	"SELECT COUNT(*) FROM {$table} WHERE source='tec-import' AND status <> 'confirmed'" );
$check( 'all rows confirmed (source had only status=yes)', $bad_status === 0 );

// Dates should be the ORIGINAL registration dates, not today.
$dates = $wpdb->get_row(
	"SELECT MIN(created_at) lo, MAX(created_at) hi FROM {$table} WHERE source='tec-import'" );
printf( "  created_at range: %s .. %s\n", $dates->lo, $dates->hi );
$check( 'historical dates preserved (not stamped today)',
	strpos( (string) $dates->lo, '2025' ) === 0 );

echo "\n=== spot-check one attendee end to end ===\n";
$a = $wpdb->get_row(
	"SELECT p.ID,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_full_name' THEN m.meta_value END) nm,
	        MAX(CASE WHEN m.meta_key='_tribe_rsvp_email' THEN m.meta_value END) em
	 FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID
	 WHERE p.post_type='tribe_rsvp_attendees' GROUP BY p.ID ORDER BY p.ID LIMIT 1" );
$stored = $wpdb->get_row( $wpdb->prepare(
	"SELECT full_name, email, legacy_tec_id FROM {$table} WHERE legacy_tec_id=%d", $a->ID ) );
$mask = static fn( $e ) => preg_replace( '/^(.).*(@.*)$/', '$1***$2', (string) $e );
printf( "  source #%d  %s / %s\n", $a->ID, $a->nm, $mask( $a->em ) );
printf( "  stored     %s / %s\n", $stored->full_name ?? '-', $mask( $stored->email ?? '' ) );
$check( 'name round-trips', ( $stored->full_name ?? '' ) === trim( (string) $a->nm ) );
$check( 'email round-trips', ( $stored->email ?? '' ) === strtolower( trim( (string) $a->em ) ) );

echo "\n" . ( $fail ? "{$fail} CHECK(S) FAILED\n" : "ALL RSVP MIGRATION CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
