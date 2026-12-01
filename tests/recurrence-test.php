<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/recurrence-test.php
require __DIR__ . '/../src/Events/DateRange.php';
require __DIR__ . '/../src/Events/Occurrence.php';
require __DIR__ . '/../src/Events/RecurrenceRule.php';
require __DIR__ . '/../src/Events/RecurrenceExpander.php';

use SkmEvents\Events\DateRange;
use SkmEvents\Events\RecurrenceRule;
use SkmEvents\Events\RecurrenceExpander;

$tz   = new DateTimeZone( 'America/New_York' );
$fail = 0;

function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

/** Build a rule from a plain fixture array via the reader factory. */
function rule( array $fix ): RecurrenceRule {
	return RecurrenceRule::fromReader( fn( $k, $d ) => $fix[ $k ] ?? $d );
}

/** Return the list of Y-m-d start dates an expansion produced. */
function dates( array $occ ): array {
	return array_map( fn( $o ) => $o->start->format( 'Y-m-d' ), $occ );
}

// Inject a FIXED "now" so the maxMonths horizon is deterministic regardless of
// the machine's clock. Without this, the expander's horizon = real-now + 12mo;
// run the suite before mid-2025 and every July-2026 window would fall outside the
// horizon, yielding zero occurrences and failing every check. The fixed clock is
// comfortably before the fixtures, so the horizon never truncates them.
$now      = new DateTimeImmutable( '2026-06-01 00:00:00', $tz );
$expander = new RecurrenceExpander( 12, $now );

// --- Weekly, every week, Mon+Wed, within July 2026 ---
$window = new DateRange(
	new DateTimeImmutable( '2026-07-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-07-14 23:59:59', $tz )
);
$r = rule( [
	'recurrence_enabled'     => 1,
	'recurrence_frequency'   => 'weekly',
	'recurrence_interval'    => 1,
	'recurrence_weekly_days' => [ 'mon', 'wed' ],
	'recurrence_end_mode'    => 'never',
] );
$occ = $expander->expand(
	101, 'Test', '/e/101', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 11:00:00', $tz ),
	false, $r, $window
);
// Jul 2026: Wed 1, Mon 6, Wed 8, Mon 13 -> 2026-07-01,06,08,13
check( 'weekly mon+wed count', count( $occ ) === 4, $fail );
check( 'weekly mon+wed dates', dates( $occ ) === [ '2026-07-01', '2026-07-06', '2026-07-08', '2026-07-13' ], $fail );

// --- Daily, every 2 days, after_count = 3 ---
$window2 = new DateRange(
	new DateTimeImmutable( '2026-07-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-07-31 23:59:59', $tz )
);
$r2 = rule( [
	'recurrence_enabled'   => 1,
	'recurrence_frequency' => 'daily',
	'recurrence_interval'  => 2,
	'recurrence_end_mode'  => 'after_count',
	'recurrence_count'     => 3,
] );
$occ2 = $expander->expand(
	102, 'D', '/e/102', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 09:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 09:30:00', $tz ),
	false, $r2, $window2
);
check( 'daily interval-2 count=3 capped', dates( $occ2 ) === [ '2026-07-01', '2026-07-03', '2026-07-05' ], $fail );

// --- Weekly with an exclusion ---
$r3 = rule( [
	'recurrence_enabled'     => 1,
	'recurrence_frequency'   => 'weekly',
	'recurrence_interval'    => 1,
	'recurrence_weekly_days' => [ 'mon' ],
	'recurrence_end_mode'    => 'never',
	'recurrence_exclusions'  => [ [ 'date' => '2026-07-06' ] ],
] );
$occ3 = $expander->expand(
	103, 'X', '/e/103', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 11:00:00', $tz ),
	false, $r3, $window
);
// Mondays in window: Jul 6, Jul 13 -> minus Jul 6 = [Jul 13]
check( 'weekly exclusion drops date', dates( $occ3 ) === [ '2026-07-13' ], $fail );

// --- Inclusion adds an off-pattern date ---
$r4 = rule( [
	'recurrence_enabled'     => 1,
	'recurrence_frequency'   => 'weekly',
	'recurrence_interval'    => 1,
	'recurrence_weekly_days' => [ 'mon' ],
	'recurrence_end_mode'    => 'never',
	'recurrence_inclusions'  => [ [ 'date' => '2026-07-09' ] ],
] );
$occ4 = $expander->expand(
	104, 'I', '/e/104', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 11:00:00', $tz ),
	false, $r4, $window
);
check( 'inclusion adds off-pattern date', dates( $occ4 ) === [ '2026-07-06', '2026-07-09', '2026-07-13' ], $fail );

// --- Monthly nth_weekday: 2nd Tuesday ---
$window3 = new DateRange(
	new DateTimeImmutable( '2026-07-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-09-30 23:59:59', $tz )
);
$r5 = rule( [
	'recurrence_enabled'         => 1,
	'recurrence_frequency'       => 'monthly',
	'recurrence_interval'        => 1,
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_ordinal' => 'second',
	'recurrence_monthly_weekday' => 'tue',
	'recurrence_end_mode'        => 'never',
] );
$occ5 = $expander->expand(
	105, 'M', '/e/105', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 18:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 19:00:00', $tz ),
	false, $r5, $window3
);
// 2nd Tue: Jul 14, Aug 11, Sep 8
check( 'monthly 2nd Tuesday', dates( $occ5 ) === [ '2026-07-14', '2026-08-11', '2026-09-08' ], $fail );

// --- Multi-ordinal monthly: rule exposes an ordinal LIST ---
$rMulti = rule( [
	'recurrence_enabled'         => 1,
	'recurrence_frequency'       => 'monthly',
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_ordinal' => [ 'second', 'fourth' ],
	'recurrence_monthly_weekday' => 'mon',
	'recurrence_end_mode'        => 'never',
] );
check( 'rule exposes ordinal list', $rMulti->monthlyOrdinals === [ 'second', 'fourth' ], $fail );

// --- Legacy single-string ordinal still reads as a one-element list ---
$rLegacy = rule( [
	'recurrence_enabled'         => 1,
	'recurrence_frequency'       => 'monthly',
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_ordinal' => 'second',
	'recurrence_monthly_weekday' => 'tue',
	'recurrence_end_mode'        => 'never',
] );
check( 'legacy scalar ordinal coerces to list', $rLegacy->monthlyOrdinals === [ 'second' ], $fail );

// --- Monthly nth_weekday, 2nd AND 4th Monday over 3 months ---
$rMulti2 = rule( [
	'recurrence_enabled'         => 1,
	'recurrence_frequency'       => 'monthly',
	'recurrence_interval'        => 1,
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_ordinal' => [ 'second', 'fourth' ],
	'recurrence_monthly_weekday' => 'mon',
	'recurrence_end_mode'        => 'never',
] );
$occMulti2 = $expander->expand(
	117, 'M2', '/e/117', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 18:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 19:00:00', $tz ),
	false, $rMulti2, $window3
);
// 2nd & 4th Mondays: Jul 13 & 27, Aug 10 & 24, Sep 14 & 28
check(
	'monthly 2nd+4th Monday',
	dates( $occMulti2 ) === [ '2026-07-13', '2026-07-27', '2026-08-10', '2026-08-24', '2026-09-14', '2026-09-28' ],
	$fail
);

// --- last Wednesday each month ---
$rLast = rule( [
	'recurrence_enabled'         => 1,
	'recurrence_frequency'       => 'monthly',
	'recurrence_interval'        => 1,
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_ordinal' => [ 'last' ],
	'recurrence_monthly_weekday' => 'wed',
	'recurrence_end_mode'        => 'never',
] );
$occLast = $expander->expand(
	118, 'L', '/e/118', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-01 18:00:00', $tz ),
	new DateTimeImmutable( '2026-07-01 19:00:00', $tz ),
	false, $rLast, $window3
);
// last Wed: Jul 29, Aug 26, Sep 30
check( 'monthly last Wednesday', dates( $occLast ) === [ '2026-07-29', '2026-08-26', '2026-09-30' ], $fail );

// --- Monthly day_of_month with NO explicit day: must use the EVENT's day ---
// Regression guard for the fallback bug where an unset monthly day collapsed
// every occurrence to the 1st (it read the cursor day, always 01, instead of
// the event's start day). Event starts on the 15th -> must recur on the 15th.
$r5b = rule( [
	'recurrence_enabled'      => 1,
	'recurrence_frequency'    => 'monthly',
	'recurrence_interval'     => 1,
	'recurrence_monthly_mode' => 'day_of_month',
	// recurrence_monthly_day intentionally omitted -> fallback to start day.
	'recurrence_end_mode'     => 'never',
] );
$occ5b = $expander->expand(
	115, 'DoM', '/e/115', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-15 09:00:00', $tz ),
	new DateTimeImmutable( '2026-07-15 10:00:00', $tz ),
	false, $r5b, $window3
);
check( 'monthly day_of_month falls back to event day (15th, not 1st)', dates( $occ5b ) === [ '2026-07-15', '2026-08-15', '2026-09-15' ], $fail );

// --- Explicit future window beyond the horizon must NOT be truncated ---
// Regression guard for the horizon bug. now=2026-06-01, maxMonths=12 ->
// horizon=2027-06-01. A window the caller explicitly requested for July 2027
// starts BEYOND that horizon; the old code clamped hardEnd to the horizon and
// returned zero. The window is the authoritative bound, so all four Mondays appear.
$window4 = new DateRange(
	new DateTimeImmutable( '2027-07-01 00:00:00', $tz ),
	new DateTimeImmutable( '2027-07-31 23:59:59', $tz )
);
$r7 = rule( [
	'recurrence_enabled'     => 1,
	'recurrence_frequency'   => 'weekly',
	'recurrence_interval'    => 1,
	'recurrence_weekly_days' => [ 'mon' ],
	'recurrence_end_mode'    => 'never',
] );
$occ7 = $expander->expand(
	116, 'Far', '/e/116', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-06 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-06 11:00:00', $tz ),
	false, $r7, $window4
);
check( 'explicit future window is not truncated by horizon', dates( $occ7 ) === [ '2027-07-05', '2027-07-12', '2027-07-19', '2027-07-26' ], $fail );

// --- Non-recurring event still yields one occurrence if in window ---
$r6 = rule( [ 'recurrence_enabled' => 0, 'recurrence_frequency' => 'none' ] );
$occ6 = $expander->expand(
	106, 'One', '/e/106', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-20 12:00:00', $tz ),
	new DateTimeImmutable( '2026-07-20 13:00:00', $tz ),
	false, $r6, $window2
);
check( 'non-recurring single occurrence', dates( $occ6 ) === [ '2026-07-20' ], $fail );

// --- Non-recurring event WITH inclusion dates (TEC "irregular schedule") ---
// No repeating rule, just a hand-picked date list. All in-window inclusions must
// appear, plus the base start; out-of-window ones are filtered by the window.
$rIrregular = rule( [
	'recurrence_enabled'    => 0,
	'recurrence_frequency'  => 'none',
	'recurrence_inclusions' => [
		[ 'date' => '2026-07-14' ],
		[ 'date' => '2026-07-16' ],
		[ 'date' => '2026-08-06' ], // outside the July window -> excluded here
	],
] );
$occIrr = $expander->expand(
	107, 'Irregular', '/e/107', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-02 10:00:00', $tz ), // base start also in July
	new DateTimeImmutable( '2026-07-02 11:00:00', $tz ),
	false, $rIrregular, $window // July 1-14 window
);
// Window is Jul 1-14: base Jul 2 + inclusion Jul 14 (Jul 16 and Aug 6 are past window end)
check( 'irregular: base + in-window inclusions', dates( $occIrr ) === [ '2026-07-02', '2026-07-14' ], $fail );

// Same event, an AUGUST window: only the Aug 6 inclusion should appear (base is July).
$winAug = new DateRange(
	new DateTimeImmutable( '2026-08-01 00:00:00', $tz ),
	new DateTimeImmutable( '2026-08-31 23:59:59', $tz )
);
$occAug = $expander->expand(
	107, 'Irregular', '/e/107', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-02 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-02 11:00:00', $tz ),
	false, $rIrregular, $winAug
);
check( 'irregular: August inclusion appears in August window', dates( $occAug ) === [ '2026-08-06' ], $fail );

// --- Non-recurring with an exclusion that drops the base start ---
$rExclBase = rule( [
	'recurrence_enabled'    => 0,
	'recurrence_frequency'  => 'none',
	'recurrence_inclusions' => [ [ 'date' => '2026-07-10' ] ],
	'recurrence_exclusions' => [ '2026-07-02' ], // drop the base start
] );
$occExcl = $expander->expand(
	108, 'ExclBase', '/e/108', 'scheduled', $tz,
	new DateTimeImmutable( '2026-07-02 10:00:00', $tz ),
	new DateTimeImmutable( '2026-07-02 11:00:00', $tz ),
	false, $rExclBase, $window
);
check( 'irregular: exclusion can drop the base start', dates( $occExcl ) === [ '2026-07-10' ], $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
