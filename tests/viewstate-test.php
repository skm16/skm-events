<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/viewstate-test.php
require __DIR__ . '/../src/Frontend/ViewState.php';
require __DIR__ . '/../src/Events/Occurrence.php';
require __DIR__ . '/../src/Events/DateRange.php';
require __DIR__ . '/../src/Events/RecurrenceRule.php';
require __DIR__ . '/../src/Events/RecurrenceExpander.php';

use SkmEvents\Events\DateRange;
use SkmEvents\Events\Occurrence;
use SkmEvents\Events\RecurrenceExpander;
use SkmEvents\Events\RecurrenceRule;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\ViewState;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

// Malformed input must be handled, not merely survived: ANY warning, notice or
// deprecation raised while parsing fails the run (checked at the end).
$warnings = [];
set_error_handler( static function ( int $no, string $str, string $file, int $line ) use ( &$warnings ): bool {
	$warnings[] = "$str @ " . basename( $file ) . ":$line";
	return true;
} );

// Pure URL builder for tests: merge state onto a fixed base, http_build_query.
$builder = static function ( string $base, array $args ): string {
	$args = array_filter( $args, static fn( $v ) => $v !== '' && $v !== null );
	return $base . ( $args ? '?' . http_build_query( $args ) : '' );
};

// Fixed clock so rangeLabel/day defaults are deterministic.
$now = new DateTimeImmutable( '2026-06-11 09:00:00', new DateTimeZone( 'America/New_York' ) );

// --- Precedence: URL param overrides att overrides default ---
$s = ViewState::fromRequest(
	[ 'view' => 'month' ],                       // shortcode atts
	[ 'skm_view' => 'week' ],                     // GET
	'http://x/program-events/', $builder, $now
);
check( 'url param overrides att', $s->view() === 'week', $fail );

$s2 = ViewState::fromRequest( [ 'view' => 'month' ], [], 'http://x/', $builder, $now );
check( 'att used when no url param', $s2->view() === 'month', $fail );

$s3 = ViewState::fromRequest( [], [], 'http://x/', $builder, $now );
check( 'default list when nothing set', $s3->view() === 'list', $fail );

// --- Invalid view falls back to list ---
$s4 = ViewState::fromRequest( [], [ 'skm_view' => 'bogus' ], 'http://x/', $builder, $now );
check( 'invalid view falls back to list', $s4->view() === 'list', $fail );

// --- url() preserves state and applies overrides ---
$sm = ViewState::fromRequest(
	[], [ 'skm_view' => 'month', 'skm_month' => '2026-07', 'skm_s' => 'yoga' ],
	'http://x/', $builder, $now
);
$u = $sm->url( [ 'skm_month' => '2026-08' ] );
check( 'url keeps view', str_contains( $u, 'skm_view=month' ), $fail );
check( 'url keeps search', str_contains( $u, 'skm_s=yoga' ), $fail );
check( 'url applies override', str_contains( $u, 'skm_month=2026-08' ), $fail );
check( 'url drops old month value', ! str_contains( $u, 'skm_month=2026-07' ), $fail );

// --- rangeLabel per view ---
$mLabel = ViewState::fromRequest( [], [ 'skm_view' => 'month', 'skm_month' => '2026-06' ], 'http://x/', $builder, $now );
check( 'month rangeLabel', $mLabel->rangeLabel() === 'June 2026', $fail );

$dLabel = ViewState::fromRequest( [], [ 'skm_view' => 'day', 'skm_day' => '2026-06-11' ], 'http://x/', $builder, $now );
check( 'day rangeLabel', $dLabel->rangeLabel() === 'Thursday, June 11, 2026', $fail );

$lLabel = ViewState::fromRequest( [], [ 'skm_view' => 'list' ], 'http://x/', $builder, $now );
check( 'list rangeLabel', $lLabel->rangeLabel() === 'Upcoming', $fail );

// --- malformed date param falls back to current period ---
$bad = ViewState::fromRequest( [], [ 'skm_view' => 'month', 'skm_month' => '99-99' ], 'http://x/', $builder, $now );
check( 'malformed month falls back to current', $bad->cursor() === '2026-06', $fail );

// --- day default is today ---
$dDef = ViewState::fromRequest( [], [ 'skm_view' => 'day' ], 'http://x/', $builder, $now );
check( 'day default is today', $dDef->cursor() === '2026-06-11', $fail );

// --- is() helper ---
check( 'is() true', $dDef->is( 'day' ), $fail );
check( 'is() false', ! $dDef->is( 'month' ), $fail );

// --- week cursor anchors to Monday ---
// 2026-06-11 is a Thursday; the Monday of that week is 2026-06-08.
$wk = ViewState::fromRequest( [], [ 'skm_view' => 'week' ], 'http://x/', $builder, $now );
check( 'week cursor anchors to Monday', $wk->cursor() === '2026-06-08', $fail );

// --- steppedCursor + todayCursor ---
check( 'month next step', $mLabel->steppedCursor( 1 ) === '2026-07', $fail );
check( 'day prev step', $dDef->steppedCursor( -1 ) === '2026-06-10', $fail );
check( 'todayCursor month', $mLabel->todayCursor() === '2026-06', $fail );

// --- switchUrl drops the current view's stale date param ---
// In month view with skm_month=2026-07, switching to week must NOT carry skm_month.
$inMonth = ViewState::fromRequest( [], [ 'skm_view' => 'month', 'skm_month' => '2026-07', 'skm_s' => 'yoga' ], 'http://x/', $builder, $now );
$toWeek  = $inMonth->switchUrl( 'week' );
check( 'switchUrl sets target view', str_contains( $toWeek, 'skm_view=week' ), $fail );
check( 'switchUrl drops stale month param', ! str_contains( $toWeek, 'skm_month' ), $fail );
check( 'switchUrl keeps search', str_contains( $toWeek, 'skm_s=yoga' ), $fail );
// Switching to list drops the date param entirely.
$toList = $inMonth->switchUrl( 'list' );
check( 'switchUrl to list drops month param', ! str_contains( $toList, 'skm_month' ), $fail );
// Switching to the SAME view keeps its own cursor (no-op drop).
$toMonth = $inMonth->switchUrl( 'month' );
check( 'switchUrl to same view keeps its cursor', str_contains( $toMonth, 'skm_month=2026-07' ), $fail );

// ======================================================= F09: strict parsing
$cur = static fn( string $view, array $get ) => ViewState::fromRequest( [], [ 'skm_view' => $view ] + $get, 'http://x/', $builder, $now )->cursor();

foreach ( [ '2026-13', '2026-00', '2026-99', '2026-1', '26-01', '2026-01-01', ' 2026-01', '2026-01x', '' ] as $bad ) {
	check( "invalid month '$bad' -> current month", $cur( 'month', [ 'skm_month' => $bad ] ) === '2026-06', $fail );
}
check( 'valid month kept', $cur( 'month', [ 'skm_month' => '2026-12' ] ) === '2026-12', $fail );

foreach ( [ '2026-02-30', '2025-02-29', '2026-04-31', '2026-13-01', '2026-00-10', 'not-a-date', '2026-6-1', '' ] as $bad ) {
	check( "impossible/garbage day '$bad' -> today", $cur( 'day', [ 'skm_day' => $bad ] ) === '2026-06-11', $fail );
	check( "impossible/garbage week '$bad' -> this week", $cur( 'week', [ 'skm_week' => $bad ] ) === '2026-06-08', $fail );
}
check( 'leap day 2028-02-29 accepted (day)', $cur( 'day', [ 'skm_day' => '2028-02-29' ] ) === '2028-02-29', $fail );
check( 'leap day 2028-02-29 anchors its week (Mon 2028-02-28)', $cur( 'week', [ 'skm_week' => '2028-02-29' ] ) === '2028-02-28', $fail );
check( 'legacy skm_date is read as the day', $cur( 'day', [ 'skm_date' => '2026-07-04' ] ) === '2026-07-04', $fail );

// Arrays and objects in every param: controlled defaults, never a warning.
$arr = ViewState::fromRequest( [], [
	'skm_view' => [ 'month' ], 'skm_month' => [ '2026-07' ], 'skm_s' => [ 'x' ], 'skm_page' => [ 3 ],
	'skm_cat' => [ [ 'nested' ], 'ok' ], 'skm_tag' => new stdClass(), 'skm_org' => [ new stdClass() ],
], 'http://x/', $builder, $now );
check( 'array view -> list', $arr->view() === 'list', $fail );
check( 'array search -> empty', $arr->search() === '', $fail );
check( 'array page -> 1', $arr->page() === 1, $fail );
check( 'nested facet values dropped, scalar kept', ( $arr->atts()['category'] ?? '' ) === 'ok', $fail );
check( 'object facet ignored', ! isset( $arr->atts()['tag'] ) && ! isset( $arr->atts()['organizer'] ), $fail );
check( 'array month -> current', $cur( 'month', [ 'skm_month' => [ '2026-07' ] ] ) === '2026-06', $fail );
check( 'object day -> today', $cur( 'day', [ 'skm_day' => new stdClass() ] ) === '2026-06-11', $fail );
check( 'array week -> this week', $cur( 'week', [ 'skm_week' => [ '2026-07-01' ] ] ) === '2026-06-08', $fail );
check( 'huge page number is an int', ViewState::fromRequest( [], [ 'skm_page' => '99999999999999999999999' ], 'http://x/', $builder, $now )->page() > 1, $fail );

// The shared strict parsers themselves.
check( 'month(): 2026-12 ok', ViewState::month( '2026-12' ) === '2026-12', $fail );
check( 'month(): array rejected', ViewState::month( [ '2026-12' ] ) === '', $fail );
check( 'month(): int rejected', ViewState::month( 202612 ) === '', $fail );
check( 'date(): 2028-02-29 ok', FieldStore::date( '2028-02-29' ) === '2028-02-29', $fail );
check( 'date(): 2025-02-29 rejected', FieldStore::date( '2025-02-29' ) === '', $fail );
check( 'date(): object rejected', FieldStore::date( new stdClass() ) === '', $fail );

// Far future: a valid but distant cursor is honored up to the last supported
// year, 9998 (the repository clamps the query window); stepping past it yields
// a cursor the next request rejects, which is the current period again —
// controlled, never an exception. Year 9999 itself: see "years the calendar
// supports" below.
$far = ViewState::fromRequest( [], [ 'skm_view' => 'month', 'skm_month' => '9998-12' ], 'http://x/', $builder, $now );
check( 'far-future month honored', $far->cursor() === '9998-12' && $far->rangeLabel() === 'December 9998', $fail );
check( 'stepping past 9998 is rejected on the next request', $cur( 'month', [ 'skm_month' => $far->steppedCursor( 1 ) ] ) === '2026-06', $fail );
check( 'far-future period is ordered', $far->period() === [ '9998-12-01', '9998-12-31' ], $fail );

// ======================================================= F10: injected timezone
// 13:30 UTC on June 11 is already June 12 in Auckland but still June 11 in LA.
$utc = new DateTimeImmutable( '2026-06-11 13:30:00', new DateTimeZone( 'UTC' ) );
$akl = new DateTimeZone( 'Pacific/Auckland' );
$lax = new DateTimeZone( 'America/Los_Angeles' );
$in  = static fn( DateTimeZone $tz, string $view, array $get = [] ) => ViewState::fromRequest( [], [ 'skm_view' => $view ] + $get, 'http://x/', $builder, $utc, $tz );
check( 'Auckland: today is June 12', $in( $akl, 'day' )->cursor() === '2026-06-12', $fail );
check( 'Los Angeles: today is June 11', $in( $lax, 'day' )->cursor() === '2026-06-11', $fail );
check( 'Auckland: Today link targets June 12', $in( $akl, 'day', [ 'skm_day' => '2026-01-01' ] )->todayCursor() === '2026-06-12', $fail );
check( 'Auckland: label for today', $in( $akl, 'day' )->rangeLabel() === 'Friday, June 12, 2026', $fail );
check( 'state carries its timezone', $in( $akl, 'day' )->tz()->getName() === 'Pacific/Auckland', $fail );
// Fixed UTC offsets (WordPress "UTC+5:30" setting) work the same way.
check( 'fixed offset +05:30: today', $in( new DateTimeZone( '+05:30' ), 'day' )->cursor() === '2026-06-11', $fail );

// Placement: a timed occurrence lands on the calendar day of its instant; an
// all-day one keeps its own date.
$occ = static fn( string $start, string $end, string $tz, bool $allDay ) => new Occurrence(
	1, new DateTimeImmutable( $start, new DateTimeZone( $tz ) ), new DateTimeImmutable( $end, new DateTimeZone( $tz ) ),
	$allDay, $tz, 'T', 'http://x/e/', 'scheduled'
);
$nzTalk = $occ( '2026-11-10 09:00', '2026-11-10 10:00', 'Pacific/Auckland', false );
$laCal  = $in( $lax, 'day', [ 'skm_day' => '2026-11-09' ] );
[ $ps ] = $laCal->place( $nzTalk );
check( 'NZ 9am talk placed on LA calendar Nov 9 12:00', $ps->format( 'Y-m-d H:i' ) === '2026-11-09 12:00', $fail );
check( 'NZ talk touches LA Nov 9', $laCal->touches( $nzTalk, '2026-11-09', '2026-11-09' ), $fail );
check( 'NZ talk does not touch LA Nov 10', ! $laCal->touches( $nzTalk, '2026-11-10', '2026-11-10' ), $fail );
check( 'zoneNote: NZDT beside an Auckland time on an LA calendar', ViewState::zoneNote( $nzTalk->start, $lax ) === 'NZDT', $fail );
check( 'zoneNote: nothing when the zones agree', ViewState::zoneNote( $nzTalk->start, $akl ) === '', $fail );
$nzAllDay = $occ( '2026-11-12 00:00', '2026-11-12 23:59', 'Pacific/Auckland', true );
check( 'all-day NZ event stays on Nov 12 in LA', $laCal->touches( $nzAllDay, '2026-11-12', '2026-11-12' ) && ! $laCal->touches( $nzAllDay, '2026-11-11', '2026-11-11' ), $fail );

// DST: periods are whole calendar days, never 7 x 86400 seconds.
check( 'US DST week (ends Sun Nov 1) is Mon-Sun', $in( $lax, 'week', [ 'skm_week' => '2026-10-28' ] )->period() === [ '2026-10-26', '2026-11-01' ], $fail );
check( 'NZ DST week (starts Sun Sep 27) is Mon-Sun', $in( $akl, 'week', [ 'skm_week' => '2026-09-27' ] )->period() === [ '2026-09-21', '2026-09-27' ], $fail );
check( 'US DST: next week after Oct 26 is Nov 2', $in( $lax, 'week', [ 'skm_week' => '2026-10-26' ] )->steppedCursor( 1 ) === '2026-11-02', $fail );
check( 'NZ DST: day after Sep 26 is Sep 27', $in( $akl, 'day', [ 'skm_day' => '2026-09-26' ] )->steppedCursor( 1 ) === '2026-09-27', $fail );
$overnight = $occ( '2026-10-31 22:00', '2026-11-01 03:00', 'America/Los_Angeles', false );
check( 'overnight across US DST end touches Oct 31 and Nov 1', $laCal->touches( $overnight, '2026-10-31', '2026-10-31' ) && $laCal->touches( $overnight, '2026-11-01', '2026-11-01' ), $fail );

// ================================================ F16: state across links/forms
$st = ViewState::fromRequest( [], [ 'skm_view' => 'month', 'skm_month' => '2026-09', 'skm_s' => 'yoga', 'skm_cat' => [ 'a', 'b' ], 'skm_page' => '2' ], 'http://x/p/?page_id=5&skm2_view=week&skm2_week=2026-07-06', $builder, $now );
$f  = static function ( array $pairs ): array { $o = []; foreach ( $pairs as [ $n, $v ] ) { $o[ $n ] = $v; } return $o; };
$search = $f( $st->hiddenFields( [ $st->param( 's' ) => null, $st->param( 'page' ) => null ] ) );
check( 'search form keeps view + month', ( $search['skm_view'] ?? '' ) === 'month' && ( $search['skm_month'] ?? '' ) === '2026-09', $fail );
check( 'search form keeps facets', ( $search['skm_cat'] ?? '' ) === 'a,b', $fail );
check( 'search form resets page and leaves s to the input', ! isset( $search['skm_page'] ) && ! isset( $search['skm_s'] ), $fail );
check( 'search form keeps other params (page_id, calendar 2)', ( $search['page_id'] ?? '' ) === '5' && ( $search['skm2_week'] ?? '' ) === '2026-07-06', $fail );
$filter = $f( $st->hiddenFields( [ 'skm_cat' => null, 'skm_tag' => null, 'skm_org' => null, 'skm_page' => null ] ) );
check( 'filter form keeps view, month and search', ( $filter['skm_view'] ?? '' ) === 'month' && ( $filter['skm_month'] ?? '' ) === '2026-09' && ( $filter['skm_s'] ?? '' ) === 'yoga', $fail );
check( 'filter form leaves facets to the checkboxes, resets page', ! isset( $filter['skm_cat'] ) && ! isset( $filter['skm_page'] ), $fail );
check( 'form action drops the query', $st->formAction() === 'http://x/p/', $fail );
check( 'prev link keeps facets + search, other calendar', str_contains( $st->url( [ 'skm_month' => '2026-08' ] ), 'skm_cat=a%2Cb' ) && str_contains( $st->url(), 'skm2_week=2026-07-06' ), $fail );
check( 'pageUrl(3) sets the page; pageUrl(1) drops it', str_contains( $st->pageUrl( 3 ), 'skm_page=3' ) && ! str_contains( $st->pageUrl( 1 ), 'skm_page' ), $fail );
check( 'dayUrl switches to day and drops month/page', str_contains( $st->dayUrl( '2026-09-15' ), 'skm_day=2026-09-15' ) && str_contains( $st->dayUrl( '2026-09-15' ), 'skm_view=day' ) && ! str_contains( $st->dayUrl( '2026-09-15' ), 'skm_month' ) && ! str_contains( $st->dayUrl( '2026-09-15' ), 'skm_page' ), $fail );
// Switching view keeps the visitor in the period they picked.
check( 'switch month(Sep 2026) -> week opens the week of Sep 1', str_contains( $st->switchUrl( 'week' ), 'skm_week=2026-08-31' ), $fail );
check( 'switch month(Sep 2026) -> day opens Sep 1', str_contains( $st->switchUrl( 'day' ), 'skm_day=2026-09-01' ), $fail );
check( 'switch from the current month -> day opens today', str_contains( $mLabel->switchUrl( 'day' ), 'skm_day=2026-06-11' ), $fail );
check( 'switch resets page', ! str_contains( $st->switchUrl( 'week' ), 'skm_page' ), $fail );

// Second calendar on the page: its own params only.
$two = ViewState::fromRequest( [ 'view' => 'list' ], [ 'skm_view' => 'month', 'skm2_view' => 'week', 'skm2_week' => '2026-07-08', 'skm_cat' => 'x' ], 'http://x/', $builder, $now, null, 'skm2' );
check( 'instance 2 reads skm2_view', $two->view() === 'week' && $two->cursor() === '2026-07-06', $fail );
check( 'instance 2 ignores instance 1 facets', ! isset( $two->atts()['category'] ), $fail );
check( 'instance 2 builds skm2_ links', str_contains( $two->url(), 'skm2_view=week' ) && ! str_contains( $two->url(), 'skm_view' ), $fail );
check( 'instance 2 param names', $two->param( 'month' ) === 'skm2_month' && in_array( 'skm2_page', ViewState::paramNames( 'skm2' ), true ), $fail );
check( 'a bad prefix falls back to skm', ViewState::fromRequest( [], [], 'http://x/', $builder, $now, null, 'evil"x' )->prefix() === 'skm', $fail );

// ================================================ F13.3: fixed constraints
$tax = ViewState::fromRequest( [], [ 'skm_cat' => 'other', 'skm_tag' => 't1' ], 'http://x/', $builder, $now, null, 'skm', [ 'category' => 'yoga' ] );
check( 'URL facet cannot replace the fixed category', $tax->atts()['category'] === 'yoga', $fail );
check( 'free facets still apply beside a fixed one', ( $tax->atts()['tag'] ?? '' ) === 't1', $fail );
check( 'fixed constraint is not URL state', ! str_contains( $tax->url(), 'skm_cat' ) && $tax->isFixed( 'category' ) && ! $tax->isFixed( 'tag' ), $fail );

// ================================================ F09: ranges and stored rules
// The REST route answers from > to with a 400 and the repository with an empty
// result (both WordPress-backed: tests/browse-dates-test.php). Underneath, an
// inverted window reaching the expander must simply hold nothing.
$nyc  = new DateTimeZone( 'America/New_York' );
$rule = static fn( array $f ) => RecurrenceRule::fromReader( static fn( string $k, $d ) => $f[ $k ] ?? $d );
$exp  = static fn( RecurrenceRule $r, string $from, string $to ) => ( new RecurrenceExpander( 12, $now ) )->expand(
	1, 'T', 'http://x/e/', 'scheduled', $nyc,
	new DateTimeImmutable( '2026-01-05 10:00', $nyc ), new DateTimeImmutable( '2026-01-05 11:00', $nyc ), false,
	$r, new DateRange( new DateTimeImmutable( $from . ' 00:00', $nyc ), new DateTimeImmutable( $to . ' 23:59:59', $nyc ) )
);
$weekly = $rule( [ 'recurrence_enabled' => 1, 'recurrence_frequency' => 'weekly', 'recurrence_weekly_days' => [ 'mon' ] ] );
check( 'inverted window (from > to): no occurrences', $exp( $weekly, '2026-02-28', '2026-02-01' ) === [], $fail );
check( 'inverted window, one-off event: no occurrences', $exp( $rule( [] ), '2026-01-31', '2026-01-01' ) === [], $fail );
check( 'same window the right way round: 4 Mondays', count( $exp( $weekly, '2026-02-01', '2026-02-28' ) ) === 4, $fail );
// A corrupt, unrepresentable interval is capped, so the event keeps its first date.
foreach ( [ 'daily', 'weekly', 'monthly', 'yearly' ] as $freq ) {
	$huge = $rule( [ 'recurrence_enabled' => 1, 'recurrence_frequency' => $freq, 'recurrence_interval' => '99999999999999999999', 'recurrence_weekly_days' => [ 'mon' ] ] );
	$got  = $exp( $huge, '2026-01-01', '2026-03-31' );
	check( "huge $freq interval: capped, first date kept", $huge->interval === RecurrenceRule::MAX_INTERVAL && count( $got ) === 1 && $got[0]->start->format( 'Y-m-d' ) === '2026-01-05', $fail );
}

// ================================================ F09: years the calendar supports
// A cursor outside years 1000–9998 falls back to the current period: the week
// of 9999-12-28 reaches into year 10000, which PHP formats but cannot parse
// back (the week view died with HTTP 500). Stepping off the last supported
// period yields a cursor the next request treats the same way.
foreach ( [ 'week' => [ '9999-12-27', '9999-12-28', '9999-12-31', '99991231', '0999-06-01' ], 'day' => [ '9999-12-31', '0999-01-01' ], 'month' => [ '9999-12', '0999-01' ] ] as $v => $values ) {
	foreach ( $values as $value ) {
		$st = ViewState::fromRequest( [], [ 'skm_view' => $v, 'skm_' . $v => $value ], 'http://x/', $builder, $now );
		check( "out-of-range $v cursor $value shows the current period", $st->cursor() === $st->todayCursor(), $fail );
	}
}
$edge = ViewState::fromRequest( [], [ 'skm_view' => 'week', 'skm_week' => '9998-12-31' ], 'http://x/', $builder, $now );
check( 'last supported week is kept, labelled and steps without throwing', $edge->cursor() === '9998-12-28' && $edge->rangeLabel() === 'Dec 28 – Jan 3, 9999' && $edge->period()[1] === '9999-01-03' && $edge->steppedCursor( 1 ) === '9999-01-04', $fail );
$stepped = ViewState::fromRequest( [], [ 'skm_view' => 'week', 'skm_week' => $edge->steppedCursor( 1 ) ], 'http://x/', $builder, $now );
check( 'stepping past the last supported week lands on the current week', $stepped->cursor() === $stepped->todayCursor(), $fail );
$first = ViewState::fromRequest( [], [ 'skm_view' => 'day', 'skm_day' => '1000-01-01' ], 'http://x/', $builder, $now );
check( 'first supported day is kept', $first->cursor() === '1000-01-01' && $first->steppedCursor( -1 ) === '0999-12-31', $fail );

restore_error_handler();
check( 'no PHP warnings/notices raised', $warnings === [], $fail );
foreach ( $warnings as $w ) { echo '  ' . $w . PHP_EOL; }

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
