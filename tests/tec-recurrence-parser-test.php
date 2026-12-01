<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/tec-recurrence-parser-test.php
require __DIR__ . '/../src/Events/OrdinalHelper.php';
require __DIR__ . '/../src/Import/TecRecurrenceParser.php';

use SkmEvents\Import\TecRecurrenceParser;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$p = new TecRecurrenceParser();

// --- Empty / no recurrence ---
$r = $p->parse( '', '2021-08-10 18:00:00' );
check( 'empty blob -> not recurring', ( $r['fields']['recurrence_enabled'] ?? '' ) === '0', $fail );

$emptyRules = 'a:3:{s:5:"rules";a:0:{}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $emptyRules, '2021-08-10 18:00:00' );
check( 'empty rules array -> not recurring', $r['fields']['recurrence_enabled'] === '0', $fail );

// --- Weekly, Monday (TEC day 2), ends On date ---
$weekly = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"2";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-25 10:00:00";s:12:"EventEndDate";s:19:"2018-09-25 11:30:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2019-11-30";}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $weekly, '2018-09-25 10:00:00' );
check( 'weekly enabled', $r['fields']['recurrence_enabled'] === '1', $fail );
check( 'weekly frequency', $r['fields']['recurrence_frequency'] === 'weekly', $fail );
// TEC day index 2 = Tuesday (ISO-8601), and the start 2018-09-25 IS a Tuesday.
check( 'weekly day 2 -> tue', $r['fields']['recurrence_weekly_days'] === [ 'tue' ], $fail );
check( 'weekly weekday matches start date weekday', $r['fields']['recurrence_weekly_days'] === [ strtolower( ( new DateTimeImmutable( '2018-09-25 10:00:00' ) )->format( 'D' ) ) ], $fail );
check( 'weekly end on date', $r['fields']['recurrence_end_mode'] === 'on_date' && $r['fields']['recurrence_end_date'] === '2019-11-30', $fail );

// --- Monthly nth_weekday: First (day index 2 = Tuesday), ends On ---
$monthly = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:3:{s:8:"same-day";s:2:"no";s:6:"number";s:5:"First";s:3:"day";s:1:"2";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-04 10:00:00";s:12:"EventEndDate";s:19:"2018-09-04 11:30:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2019-05-31";}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $monthly, '2018-09-04 10:00:00' );
check( 'monthly nth_weekday mode', $r['fields']['recurrence_monthly_mode'] === 'nth_weekday', $fail );
check( 'monthly ordinal first (list)', $r['fields']['recurrence_monthly_ordinal'] === [ 'first' ], $fail );
check( 'monthly weekday tue (index 2)', $r['fields']['recurrence_monthly_weekday'] === 'tue', $fail );

// --- Two Monthly rules, same weekday -> merged ordinal list [second, fourth] ---
$twoMonthly = 'a:3:{s:5:"rules";a:2:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:3:{s:8:"same-day";s:2:"no";s:6:"number";s:6:"Second";s:3:"day";s:1:"2";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-10 18:00:00";s:12:"EventEndDate";s:19:"2021-08-10 19:00:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2021-12-14";}i:1;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:3:{s:8:"same-day";s:2:"no";s:6:"number";s:6:"Fourth";s:3:"day";s:1:"2";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-10 18:00:00";s:12:"EventEndDate";s:19:"2021-08-10 19:00:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2021-12-14";}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $twoMonthly, '2021-08-10 18:00:00' );
check( 'two monthly rules merge ordinals', $r['fields']['recurrence_monthly_ordinal'] === [ 'second', 'fourth' ], $fail );

// --- Two Weekly rules -> merged weekday list ---
$twoWeekly = 'a:3:{s:5:"rules";a:2:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"3";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-10 18:00:00";s:12:"EventEndDate";s:19:"2021-08-10 19:00:00";s:8:"end-type";s:5:"Never";s:3:"end";N;}i:1;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"5";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-10 18:00:00";s:12:"EventEndDate";s:19:"2021-08-10 19:00:00";s:8:"end-type";s:5:"Never";s:3:"end";N;}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $twoWeekly, '2021-08-10 18:00:00' );
// day indices 3 and 5 = Wednesday and Friday (ISO-8601).
check( 'two weekly rules merge weekdays (wed, fri)', $r['fields']['recurrence_weekly_days'] === [ 'wed', 'fri' ], $fail );
check( 'two weekly never end', $r['fields']['recurrence_end_mode'] === 'never', $fail );

// --- Date sub-rule routes to inclusion (REAL TEC shape: custom.type=Date, custom.date.date) ---
$dateExtra = 'a:3:{s:5:"rules";a:2:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:3:{s:8:"same-day";s:2:"no";s:6:"number";s:5:"Third";s:3:"day";s:1:"3";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-20 16:00:00";s:12:"EventEndDate";s:19:"2021-08-20 17:00:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2021-12-15";}i:1;a:4:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";i:1;s:4:"type";s:4:"Date";s:4:"date";a:1:{s:4:"date";s:10:"2021-09-10";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-09-10 16:00:00";s:12:"EventEndDate";s:19:"2021-09-10 17:00:00";}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $dateExtra, '2021-08-20 16:00:00' );
check( 'date sub-rule -> inclusion (real shape)', $r['fields']['recurrence_inclusions'] === [ [ 'date' => '2021-09-10' ] ], $fail );
check( 'date sub-rule does not become a recurrence rule', $r['fields']['recurrence_frequency'] === 'monthly', $fail );

// --- Top-level exclusion (REAL TEC shape): excluded day is custom.date.date, NOT EventStartDate ---
$weeklyExcl = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"2";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-04 10:00:00";s:12:"EventEndDate";s:19:"2018-09-04 11:30:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2019-11-30";}}s:10:"exclusions";a:1:{i:0;a:4:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";i:1;s:4:"type";s:4:"Date";s:4:"date";a:1:{s:4:"date";s:10:"2019-01-01";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-04 10:00:00";s:12:"EventEndDate";s:19:"2018-09-04 11:30:00";}}s:11:"description";N;}';
$r = $p->parse( $weeklyExcl, '2018-09-04 10:00:00' );
check( 'exclusion reads custom.date.date (2019-01-01)', $r['fields']['recurrence_exclusions'] === [ [ 'date' => '2019-01-01' ] ], $fail );
check( 'exclusion is NOT the event start date', ( $r['fields']['recurrence_exclusions'][0]['date'] ?? '' ) !== '2018-09-04', $fail );

// --- Unknown ordinal Fifth degrades to last + warning ---
$fifth = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:3:{s:8:"same-day";s:2:"no";s:6:"number";s:5:"Fifth";s:3:"day";s:1:"2";}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2021-08-30 10:00:00";s:12:"EventEndDate";s:19:"2021-08-30 11:00:00";s:8:"end-type";s:5:"Never";s:3:"end";N;}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $fifth, '2021-08-30 10:00:00' );
check( 'fifth ordinal -> last', $r['fields']['recurrence_monthly_ordinal'] === [ 'last' ], $fail );
check( 'fifth ordinal warns', count( $r['warnings'] ) >= 1, $fail );

// --- Daily with exclusion at top level ---
$dailyExcl = 'a:3:{s:5:"rules";a:1:{i:0;a:7:{s:4:"type";s:6:"Custom";s:6:"custom";a:3:{s:8:"interval";s:1:"1";s:4:"type";s:5:"Daily";s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2020-01-01 09:00:00";s:12:"EventEndDate";s:19:"2020-01-01 10:00:00";s:8:"end-type";s:5:"After";s:3:"end";N;s:9:"end-count";i:5;}}s:10:"exclusions";a:1:{i:0;a:2:{s:4:"type";s:4:"Date";s:14:"EventStartDate";s:19:"2020-01-03 09:00:00";}}s:11:"description";N;}';
$r = $p->parse( $dailyExcl, '2020-01-01 09:00:00' );
check( 'daily frequency', $r['fields']['recurrence_frequency'] === 'daily', $fail );
check( 'daily after_count', $r['fields']['recurrence_end_mode'] === 'after_count' && $r['fields']['recurrence_count'] === 5, $fail );
check( 'top-level exclusion mapped', $r['fields']['recurrence_exclusions'] === [ [ 'date' => '2020-01-03' ] ], $fail );

// --- Monthly day_of_month with EMPTY row start falls back to the rule's own start ---
$domNoStart = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:3:{s:8:"interval";s:1:"1";s:4:"type";s:7:"Monthly";s:5:"month";a:1:{s:8:"same-day";s:3:"yes";}}s:14:"EventStartDate";s:19:"2020-05-15 09:00:00";s:12:"EventEndDate";s:19:"2020-05-15 10:00:00";s:8:"end-type";s:5:"Never";s:3:"end";N;}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$r = $p->parse( $domNoStart, '' ); // empty row start -> must use rule EventStartDate (the 15th), NOT "now"
check( 'day_of_month falls back to rule start (15th), not today', ( $r['fields']['recurrence_monthly_day'] ?? null ) === 15, $fail );

// --- Double-serialized blob (WP All Export wraps the array as a string) ---
$inner  = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"2";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-25 10:00:00";s:12:"EventEndDate";s:19:"2018-09-25 11:30:00";s:8:"end-type";s:5:"Never";s:3:"end";N;}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$doubled = serialize( $inner ); // s:NNN:"...";
$r = $p->parse( $doubled, '2018-09-25 10:00:00' );
check( 'double-serialized blob unwraps', $r['fields']['recurrence_enabled'] === '1' && $r['fields']['recurrence_weekly_days'] === [ 'tue' ], $fail );

// --- Ground-truth invariant: a single-day weekly rule must recur on the SAME
//     weekday as its own start date. This is the check that catches an off-by-one
//     in the WEEKDAY map. Build one rule per weekday from a known-weekday start. ---
$isoStart = [
	'mon' => '2026-07-06 09:00:00', // Monday
	'tue' => '2026-07-07 09:00:00',
	'wed' => '2026-07-08 09:00:00',
	'thu' => '2026-07-09 09:00:00',
	'fri' => '2026-07-10 09:00:00',
	'sat' => '2026-07-11 09:00:00',
	'sun' => '2026-07-12 09:00:00', // Sunday
];
$tecIndexForIso = [ 'mon' => '1', 'tue' => '2', 'wed' => '3', 'thu' => '4', 'fri' => '5', 'sat' => '6', 'sun' => '7' ];
foreach ( $isoStart as $wd => $start ) {
	$idx  = $tecIndexForIso[ $wd ];
	$blob = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"' . $idx . '";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"' . $start . '";s:12:"EventEndDate";s:19:"' . $start . '";s:8:"end-type";s:5:"Never";s:3:"end";N;}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
	$res  = $p->parse( $blob, $start );
	$parsed   = $res['fields']['recurrence_weekly_days'] ?? [];
	$realWd   = strtolower( ( new DateTimeImmutable( $start ) )->format( 'D' ) );
	check( "weekly TEC index $idx -> $wd (matches start weekday $realWd)", $parsed === [ $wd ] && $parsed === [ $realWd ], $fail );
}

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
