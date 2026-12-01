<?php
/**
 * Multi-day events must show their end date wherever a reader could otherwise
 * mistake them for single-day.
 *
 * The bug this guards: every view compared `$end > $start`, which is true for
 * ANY event with a duration. So an event running 8:30 pm to 5:00 am the next
 * morning printed "Sep 2 · 8:30 pm–5:00 am" — one evening, ending before it
 * began — and a week-long all-day conference showed only its first day while
 * the calendar drew it as a seven-day bar.
 *
 * Run via: wp eval-file tests/multiday-display-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

$fail = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fail ) {
	printf( "  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail !== '' ? "  ({$detail})" : '' );
	if ( ! $ok ) { $fail++; }
};

$repo = new \SkmEvents\Events\EventRepository();
$win  = [ 'from' => '2026-09-01', 'to' => '2026-09-30', 'paginate' => false ];
$all  = $repo->query( $win )['occurrences'];

$spans = static function ( $o ): bool {
	return $o->end instanceof \DateTimeInterface
		&& $o->end->setTime( 0, 0 ) > $o->start->setTime( 0, 0 );
};

$multi  = array_values( array_filter( $all, $spans ) );
$single = array_values( array_filter( $all, static fn( $o ) => ! $spans( $o ) ) );

printf( "September 2026: %d multi-day, %d single-day\n\n", count( $multi ), count( $single ) );
$check( 'the fixture month actually contains multi-day events', count( $multi ) > 0 );
$check( 'the fixture month actually contains single-day events', count( $single ) > 0 );

echo "\n=== event-meta partial (list, photo, day cards) ===\n";
$render_meta = static function ( $occ ): string {
	return \SkmEvents\Frontend\TemplateLoader::render(
		'partials/event-meta.php',
		[ 'occurrence' => $occ ]
	);
};

$missing_end = [];
foreach ( $multi as $o ) {
	$html = $render_meta( $o );
	// The end date's day number must appear somewhere in the output.
	$needle = $o->end->format( 'M j' );
	if ( strpos( $html, $needle ) === false ) {
		$missing_end[] = $needle . ' / ' . substr( $o->title, 0, 40 );
	}
}
$check( 'every multi-day event shows its end date', $missing_end === [],
	$missing_end ? count( $missing_end ) . ' missing, e.g. ' . $missing_end[0] : 'all ' . count( $multi ) );

// The inverse matters just as much: a one-day event must not sprout a range.
$spurious = 0;
foreach ( $single as $o ) {
	$html = $render_meta( $o );
	// A date range is rendered with a spaced en dash between two dates.
	if ( preg_match( '/\d{1,2},? \d{4}\s+–\s+\w/u', $html ) ) { $spurious++; }
}
$check( 'single-day events do NOT show a date range', $spurious === 0, "{$spurious} of " . count( $single ) );

echo "\n=== the specific case that read as going backwards ===\n";
// An event crossing midnight: times alone are nonsense without their dates.
$overnight = null;
foreach ( $multi as $o ) {
	if ( ! $o->all_day ) { $overnight = $o; break; }
}
if ( $overnight ) {
	$html = $render_meta( $overnight );
	printf( "  %s -> %s\n", $overnight->start->format( 'M j g:ia' ), $overnight->end->format( 'M j g:ia' ) );
	printf( "  renders: %s\n", trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ) );
	$check( 'a timed overnight event names both dates',
		strpos( $html, $overnight->start->format( 'M j' ) ) !== false
		&& strpos( $html, $overnight->end->format( 'M j' ) ) !== false );
} else {
	echo "  (none in this window — skipped)\n";
}

echo "\n=== summary view keeps a compact range ===\n";
$sum = \SkmEvents\Frontend\TemplateLoader::render(
	'views/summary.php',
	[ 'result' => $repo->query( $win + [ 'limit' => 50 ] ), 'atts' => [], 'cursor' => '' ]
);
$check( 'summary renders', strlen( $sum ) > 200, strlen( $sum ) . ' bytes' );
// "Sep 15–21" — same month collapses to just the day number.
$check( 'summary uses a compact same-month range', (bool) preg_match( '/[A-Z][a-z]{2} \d{1,2}–\d{1,2}/u', $sum ),
	'expected e.g. "Sep 15–21"' );

echo "\n=== single event page ===\n";
$post_id = $multi[0]->post_id;
$check( 'a multi-day event exists to check', $post_id > 0 );

echo "\n" . ( $fail ? "{$fail} CHECK(S) FAILED\n" : "ALL MULTI-DAY DISPLAY CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
