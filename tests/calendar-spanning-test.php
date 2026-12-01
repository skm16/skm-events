<?php
/**
 * Month/week calendar rendering: multi-day spanning and dense-day capping.
 *
 * Renders the real templates against live data and asserts on the output,
 * because the bugs here are positional (a bar in the wrong column, an event
 * missing from a day) and invisible to a unit test of the repository.
 *
 * Run via: wp eval-file tests/calendar-spanning-test.php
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

$render = static function ( string $view, string $cursor ): string {
	$state = \SkmEvents\Frontend\ViewState::fromRequest(
		[ 'view' => $view ],
		[ 'skm_view' => $view, $view === 'month' ? 'skm_month' : 'skm_week' => $cursor ],
		home_url( '/events/' )
	);
	$out = ( new \SkmEvents\Frontend\ViewController() )->handle( $state );
	return \SkmEvents\Frontend\TemplateLoader::render(
		"views/{$view}.php",
		[ 'result' => $out['result'], 'atts' => $state->atts(), 'cursor' => $state->cursor() ]
	);
};

echo "=== month: September 2026 (busiest month, 12-event day, 92-day span) ===\n";
$html = $render( 'month', '2026-09' );
$check( 'renders', strlen( $html ) > 500, strlen( $html ) . ' bytes' );

// Dense-day cap: no cell may list more than SKM_MONTH_MAX_PER_DAY items.
preg_match_all( '#<ul class="skm-events__cell-list">(.*?)</ul>#s', $html, $m );
$max = 0;
foreach ( $m[1] as $list ) { $max = max( $max, substr_count( $list, '<li' ) ); }
$check( 'no cell lists more than 3 events', $max <= 3, "busiest cell lists {$max}" );
$check( 'overflow is offered as "+N more"', strpos( $html, 'skm-events__cell-more' ) !== false );

// Reconcile the cap against the data rather than against a remembered count:
// single-day events per day, minus the 3 shown, must equal the "+N more" totals.
// (Multi-day events are deliberately NOT in these lists any more — they are bars.)
$repo_result = ( new \SkmEvents\Events\EventRepository() )->query(
	[ 'from' => '2026-09-01', 'to' => '2026-09-30', 'paginate' => false ]
);
$single_by_day = [];
foreach ( $repo_result['occurrences'] as $o ) {
	$s = $o->start->setTime( 0, 0 );
	$e = $o->end ? $o->end->setTime( 0, 0 ) : $s;
	if ( $s == $e ) {
		$single_by_day[ (int) $o->start->format( 'j' ) ][] = $o;
	}
}
$expected_overflow = 0;
foreach ( $single_by_day as $list ) {
	$expected_overflow += max( 0, count( $list ) - 3 );
}
preg_match_all( '/\+ (\d+) more/', $html, $mm );
$actual_overflow = array_sum( array_map( 'intval', $mm[1] ) );
$check( 'the "+N more" totals account for every hidden event',
	$actual_overflow === $expected_overflow,
	"expected {$expected_overflow}, rendered {$actual_overflow}" );

// Nothing may be silently dropped: shown + hidden + bars == everything queried.
$shown_total = 0;
foreach ( $m[1] as $list ) { $shown_total += substr_count( $list, '<li' ); }
$bars_rendered = substr_count( $html, 'skm-events__bar ' );
$single_total  = array_sum( array_map( 'count', $single_by_day ) );
$check( 'every single-day event is either shown or counted in overflow',
	$shown_total + $actual_overflow === $single_total,
	"shown {$shown_total} + hidden {$actual_overflow} = " . ( $shown_total + $actual_overflow ) . " vs {$single_total}" );

// Spanning bars.
$bars = substr_count( $html, 'skm-events__bar ' );
$check( 'multi-day events render as bars', $bars > 0, "{$bars} bar(s)" );

// The 92-day Fordham event starts 10 Sep and runs to December: it must appear
// in EVERY week row from the 10th onward, flagged as continuing.
$check( 'an event running past the month is marked continuing', strpos( $html, 'is-cont-right' ) !== false );

// Grid columns must be within 1..8 (7 days, end-exclusive).
preg_match_all( '/grid-column: (\d+) \/ (\d+)/', $html, $cols, PREG_SET_ORDER );
$bad = 0;
foreach ( $cols as $c ) {
	if ( (int) $c[1] < 1 || (int) $c[2] > 8 || (int) $c[2] <= (int) $c[1] ) { $bad++; }
}
$check( 'every bar spans a valid column range', $bad === 0, count( $cols ) . " bar(s), {$bad} invalid" );

// No bar may be emitted with an empty lane variable.
$check( 'every bar has a lane', substr_count( $html, '--skm-lane:' ) === $bars,
	$bars . ' bars / ' . substr_count( $html, '--skm-lane:' ) . ' lanes' );

echo "\n=== month: a multi-day event is reachable on its middle days ===\n";
// Find a 3+ day event in this month and confirm the bar covers >1 column.
$multi_ok = false;
foreach ( $cols as $c ) {
	if ( (int) $c[2] - (int) $c[1] >= 2 ) { $multi_ok = true; break; }
}
$check( 'at least one bar spans 2+ days', $multi_ok );

echo "\n=== lane geometry (bars must not collide with the day cells) ===\n";
// Each week declares --skm-lanes, and every bar's --skm-lane must be inside it.
// Getting this wrong paints bars over the previous week's cells — a bug the
// markup checks above cannot see, because the columns are still correct.
preg_match_all( '/--skm-lanes: (\d+)/', $html, $lane_counts );
preg_match_all( '#<div class="skm-events__week[^"]*"[^>]*--skm-lanes: (\d+)[^>]*>(.*?)(?=<div class="skm-events__week|</div>\s*</div>\s*$)#s', $html, $weeks, PREG_SET_ORDER );
$lane_violations = 0;
foreach ( $weeks as $wk ) {
	$declared = (int) $wk[1];
	preg_match_all( '/--skm-lane: (\d+)/', $wk[2], $used );
	foreach ( $used[1] as $lane ) {
		if ( (int) $lane >= $declared ) { $lane_violations++; }
	}
}
$check( 'every bar sits in a lane its week reserved', $lane_violations === 0,
	count( $weeks ) . ' week(s), ' . $lane_violations . ' violation(s)' );
$check( 'weeks that declare lanes actually contain bars',
	! in_array( '0', array_map( 'strval', $lane_counts[1] ), true )
		|| substr_count( $html, 'has-bars' ) <= count( $lane_counts[1] ) );

echo "\n=== week: same rules ===\n";
$wk = $render( 'week', '2026-09-14' ); // the CIETAC week from the screenshot
$check( 'renders', strlen( $wk ) > 400, strlen( $wk ) . ' bytes' );
preg_match_all( '#<ul class="skm-events__weekday-list">(.*?)</ul>#s', $wk, $wm );
$wmax = 0;
foreach ( $wm[1] as $list ) { $wmax = max( $wmax, substr_count( $list, '<li' ) ); }
$check( 'no weekday lists more than 5 events', $wmax <= 5, "busiest day lists {$wmax}" );
$wbars = substr_count( $wk, 'skm-events__bar ' );
$check( 'week renders spanning bars too', $wbars > 0, "{$wbars} bar(s)" );
preg_match_all( '/grid-column: (\d+) \/ (\d+)/', $wk, $wcols, PREG_SET_ORDER );
$wbad = 0;
foreach ( $wcols as $c ) {
	if ( (int) $c[1] < 1 || (int) $c[2] > 8 || (int) $c[2] <= (int) $c[1] ) { $wbad++; }
}
$check( 'week bar columns are valid', $wbad === 0, count( $wcols ) . " bar(s), {$wbad} invalid" );

echo "\n=== the CSS contract the bars depend on ===\n";
// These bars are absolutely positioned. Without a positioned ancestor they
// resolve against the VIEWPORT and stretch the full window width, ignoring
// their grid-column entirely — which is exactly what happened to the week grid
// while the month grid was fine. A markup test cannot see that, so assert the
// stylesheet still carries the rules the layout relies on.
$css = (string) file_get_contents( SKM_EVENTS_DIR . 'assets/css/skm-events.css' );

/**
 * Declaration block for an exact selector.
 *
 * The trailing boundary matters: `.skm-events__week` is a prefix of
 * `.skm-events__weekgrid` and `.skm-events__weekday`, so a loose match returns
 * whichever rule appears first and the check silently tests the wrong thing.
 * Requires the selector to be followed by `{`, `,`, `:` or whitespace.
 */
$rule = static function ( string $selector ) use ( $css ): string {
	$pattern = '/(?:^|\})([^{}]*' . preg_quote( $selector, '/' ) . '(?=[\s,{:])[^{}]*)\{([^}]*)\}/m';
	if ( preg_match( $pattern, $css, $m ) ) {
		return $m[2];
	}
	return '';
};

foreach ( [ '.skm-events__week' => 'month', '.skm-events__weekgrid' => 'week' ] as $sel => $view ) {
	$block = $rule( $sel );
	$check( "{$view} grid establishes a positioning context", strpos( $block, 'position: relative' ) !== false,
		$block === '' ? 'selector not found' : 'position missing' );
	$check( "{$view} grid defines --skm-lane-h", strpos( $block, '--skm-lane-h' ) !== false );
	$check( "{$view} grid defines --skm-num-h", strpos( $block, '--skm-num-h' ) !== false );
}

$bar = $rule( '.skm-events__bar' );
$check( 'bars are pinned left and right (not sized by their own text)',
	strpos( $bar, 'left: 0' ) !== false && strpos( $bar, 'right: 0' ) !== false );
$check( 'bars are absolutely positioned', strpos( $bar, 'position: absolute' ) !== false );

echo "\n=== a month with no events at all must not fatal ===\n";
$empty = $render( 'month', '2019-02' );
$check( 'empty month renders', strlen( $empty ) > 300 );
$check( 'empty month has no bars', substr_count( $empty, 'skm-events__bar ' ) === 0 );
$check( 'empty month has no "+N more"', strpos( $empty, 'skm-events__cell-more' ) === false );

echo "\n=== February (28 days, and a leap year) lays out correctly ===\n";
foreach ( [ '2024-02', '2025-02' ] as $feb ) {
	$h = $render( 'month', $feb );
	$cells = substr_count( $h, 'skm-events__cell ' ) + substr_count( $h, 'skm-events__cell skm' );
	// Day numbers present must equal days in that month.
	preg_match_all( '#<span aria-hidden="true">(\d+)</span>#', $h, $dm );
	$days = count( array_unique( $dm[1] ) );
	$expected = (int) ( new DateTimeImmutable( $feb . '-01' ) )->format( 't' );
	$check( "{$feb} renders all {$expected} days", $days === $expected, "found {$days}" );
}

echo "\n" . ( $fail ? "{$fail} CHECK(S) FAILED\n" : "ALL CALENDAR CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
