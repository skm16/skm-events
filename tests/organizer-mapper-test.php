<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/organizer-mapper-test.php
require __DIR__ . '/../src/Import/OrganizerMapper.php';

use SkmEvents\Import\OrganizerMapper;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$m = new OrganizerMapper();

$base = [
	'ID' => '994', 'Title' => 'Lakeside Family Services', 'Status' => 'publish',
	'_OrganizerPhone' => '(555) 010-0200', '_OrganizerWebsite' => 'https://x.org',
	'_OrganizerEmail' => 'info@x.org',
];

$r = $m->map( $base );
check( 'tec id', $r['tec_id'] === 994, $fail );
check( 'importable', $r['importable'] === true, $fail );
check( 'title', $r['post']['post_title'] === 'Lakeside Family Services', $fail );
check( 'phone', $r['fields']['phone'] === '(555) 010-0200', $fail );
check( 'website', $r['fields']['website'] === 'https://x.org', $fail );
check( 'email', $r['fields']['email'] === 'info@x.org', $fail );

// --- Empty optionals omitted ---
$noEmail = array_merge( $base, [ '_OrganizerEmail' => '' ] );
check( 'empty email omitted', ! isset( $m->map( $noEmail )['fields']['email'] ), $fail );

// --- Blank title -> placeholder + warning ---
$blank = array_merge( $base, [ 'ID' => '271', 'Title' => '' ] );
$rb = $m->map( $blank );
check( 'blank title placeholder', $rb['post']['post_title'] === 'Organizer 271 (imported)', $fail );
check( 'blank title warns', count( $rb['warnings'] ) >= 1, $fail );

// --- Draft not importable ---
$draft = array_merge( $base, [ 'Status' => 'draft' ] );
// Drafts migrate and keep their status (previously skipped, losing real records).
$rd = $m->map( $draft );
check( 'draft is importable', $rd['importable'] === true, $fail );
check( 'draft stays a draft', ( $rd['post']['post_status'] ?? '' ) === 'draft', $fail );
$rt = $m->map( array_merge( $draft, [ 'Status' => 'trash' ] ) );
check( 'trashed not importable', $rt['importable'] === false, $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
