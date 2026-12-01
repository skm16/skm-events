<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/venue-mapper-test.php
require __DIR__ . '/../src/Import/VenueMapper.php';

use SkmEvents\Import\VenueMapper;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$m = new VenueMapper();

$base = [
	'ID' => '407', 'Title' => 'Riverside Community Hall', 'Status' => 'publish',
	'_VenueAddress' => '100 Main Street, Suite 200', '_VenueCity' => 'Springfield',
	'_VenueState' => 'NY', '_VenueZip' => '12345', '_VenueCountry' => '',
	'_VenuePhone' => '(555) 010-0100', '_VenueURL' => 'https://x.org',
	'_VenueLat' => '40.9', '_VenueLng' => '-73.8',
];

$r = $m->map( $base );
check( 'tec id', $r['tec_id'] === 407, $fail );
check( 'importable', $r['importable'] === true, $fail );
check( 'title', $r['post']['post_title'] === 'Riverside Community Hall', $fail );
check( 'address_1', $r['fields']['address_1'] === '100 Main Street, Suite 200', $fail );
check( 'city', $r['fields']['city'] === 'Springfield', $fail );
check( 'state', $r['fields']['state'] === 'NY', $fail );
check( 'postal_code', $r['fields']['postal_code'] === '12345', $fail );
check( 'phone', $r['fields']['phone'] === '(555) 010-0100', $fail );
check( 'website', $r['fields']['website'] === 'https://x.org', $fail );
check( 'lat', $r['fields']['lat'] === '40.9', $fail );
check( 'lng', $r['fields']['lng'] === '-73.8', $fail );

// --- Empty optionals are omitted (not written as '') ---
check( 'empty country omitted', ! isset( $r['fields']['country'] ), $fail );

// --- Blank title -> placeholder + warning (venue 2322 case) ---
$blank = array_merge( $base, [ 'ID' => '2322', 'Title' => '' ] );
$rb = $m->map( $blank );
check( 'blank title placeholder', $rb['post']['post_title'] === 'Venue 2322 (imported)', $fail );
check( 'blank title warns', count( $rb['warnings'] ) >= 1, $fail );

// --- Draft venue not importable ---
$draft = array_merge( $base, [ 'Status' => 'draft' ] );
// Drafts migrate and keep their status (previously skipped, losing real records).
$rd = $m->map( $draft );
check( 'draft is importable', $rd['importable'] === true, $fail );
check( 'draft stays a draft', ( $rd['post']['post_status'] ?? '' ) === 'draft', $fail );
$rt = $m->map( array_merge( $draft, [ 'Status' => 'trash' ] ) );
check( 'trashed not importable', $rt['importable'] === false, $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
