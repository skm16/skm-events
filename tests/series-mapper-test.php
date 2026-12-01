<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/series-mapper-test.php
require __DIR__ . '/../src/Import/SeriesMapper.php';

use SkmEvents\Import\SeriesMapper;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$m = new SeriesMapper();

// --- Active series with content ---
$base = [
	'ID' => '4351', 'Title' => 'Lakeside Caregiver Virtual Support Group',
	'Status' => 'publish', 'Content' => 'Weekly support for caregivers.',
];
$r = $m->map( $base );
check( 'tec id', $r['tec_id'] === 4351, $fail );
check( 'importable', $r['importable'] === true, $fail );
check( 'title', $r['post']['post_title'] === 'Lakeside Caregiver Virtual Support Group', $fail );
check( 'description', $r['fields']['series_description'] === 'Weekly support for caregivers.', $fail );
check( 'status active', $r['fields']['series_status'] === 'active', $fail );

// --- Empty content omits description but still sets status ---
$noContent = array_merge( $base, [ 'ID' => '4408', 'Content' => '' ] );
$rn = $m->map( $noContent );
check( 'empty content omits description', ! isset( $rn['fields']['series_description'] ), $fail );
check( 'status still present', $rn['fields']['series_status'] === 'active', $fail );

// --- SUSPENDED in title -> canceled (case-insensitive) ---
$susp = array_merge( $base, [ 'ID' => '4319', 'Title' => 'Ossining Caregiver Support Group - SUSPENDED' ] );
check( 'suspended -> canceled', $m->map( $susp )['fields']['series_status'] === 'canceled', $fail );
$suspLower = array_merge( $base, [ 'ID' => '4320', 'Title' => 'something suspended here' ] );
check( 'lowercase suspended -> canceled', $m->map( $suspLower )['fields']['series_status'] === 'canceled', $fail );

// --- CLOSED in title -> canceled ---
$closed = array_merge( $base, [ 'ID' => '4573', 'Title' => 'CLOSED' ] );
check( 'closed -> canceled', $m->map( $closed )['fields']['series_status'] === 'canceled', $fail );

// --- Blank title -> placeholder + warning ---
$blank = array_merge( $base, [ 'ID' => '9999', 'Title' => '' ] );
$rb = $m->map( $blank );
check( 'blank title placeholder', $rb['post']['post_title'] === 'Series 9999 (imported)', $fail );
check( 'blank title warns', count( $rb['warnings'] ) >= 1, $fail );

// --- Non-publish not importable ---
$draft = array_merge( $base, [ 'Status' => 'draft' ] );
// Drafts migrate and keep their status (previously skipped, losing real records).
$rd = $m->map( $draft );
check( 'draft is importable', $rd['importable'] === true, $fail );
check( 'draft stays a draft', ( $rd['post']['post_status'] ?? '' ) === 'draft', $fail );
$rt = $m->map( array_merge( $draft, [ 'Status' => 'trash' ] ) );
check( 'trashed not importable', $rt['importable'] === false, $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
