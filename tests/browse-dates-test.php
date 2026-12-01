<?php
/**
 * Browsing dates (F09, F10, F13.3): strict date handling at the REST route and
 * in the repository, the calendar timezone across every entry point, daylight-
 * saving weeks, events whose own timezone differs from the calendar's, and a
 * term page's fixed constraint.
 *
 * Seeds its own events natively (FieldStore, no ACF) with "BDT" titles, and
 * removes them and restores the timezone setting at the end. While it runs it
 * CHANGES the site's default_timezone setting, so do not drive browser checks
 * against the same database at the same time.
 *
 * Timezone switches take the production path: the setting is saved, EventSync
 * queues a full re-index (Maintenance), and the test runs that queued
 * maintenance job (as WP-Cron would) before asserting. It never re-indexes its
 * own fixtures by hand.
 *
 * "Today" is the real clock, read in the calendar timezone. The two zones used
 * (Pacific/Auckland, America/Los_Angeles) are 20 hours apart, so for 20 hours
 * of every day their "today" differs; the output says whether it did on this
 * run. Every assertion is relative to each zone's own today, so it holds at
 * any hour.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/browse-dates-test.php
 */

require __DIR__ . '/support/wp-test.php';

use SkmEvents\Events\EventRepository;
use SkmEvents\Events\EventSync;
use SkmEvents\Events\Maintenance;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\Calendar;
use SkmEvents\Support\Helpers;

$t = new SkmTest\Checks();
echo 'ACF active: ' . ( function_exists( 'get_field' ) ? 'yes' : 'no' ) . PHP_EOL;

// Any PHP warning/notice raised by the code under test fails the run.
$warnings = [];
set_error_handler( static function ( int $no, string $str, string $file, int $line ) use ( &$warnings ): bool {
	if ( str_contains( $file, 'skm-events' ) ) {
		$warnings[] = "$str @ " . basename( $file ) . ":$line";
	}
	return false;
} );

$made     = [];
$terms    = [];
$saved_tz = FieldStore::has_option( 'default_timezone' ) ? FieldStore::get_option( 'default_timezone' ) : null;

$event = static function ( string $title, array $fields, array $cats = [] ) use ( &$made ): int {
	$id = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => $title ] );
	$made[] = $id;
	foreach ( $fields + [ 'event_status' => 'scheduled' ] as $k => $v ) {
		FieldStore::set( $id, $k, $v );
	}
	if ( $cats ) {
		wp_set_object_terms( $id, $cats, 'skm_event_category' );
	}
	EventSync::after_write( $id );
	return $id;
};
$queued = false;
$set_tz = static function ( string $tz ) use ( &$queued ): void {
	$queued = false;
	if ( Helpers::tz()->getName() === $tz ) {
		return;
	}
	// Floating events (no own timezone) are indexed in the calendar timezone.
	// Saving the setting queues their re-index; run the queued job the way
	// WP-Cron does, in its own batches, until it reports done.
	FieldStore::set_option( 'default_timezone', $tz );
	$queued = Maintenance::reindex_pending();
	for ( $i = 0; $i < 200 && Maintenance::reindex_pending(); $i++ ) {
		do_action( 'skm_events_maintenance' );
	}
};
$rest = static function ( array $params ): WP_REST_Response {
	$req = new WP_REST_Request( 'GET', '/skm-events/v1/events' );
	$req->set_query_params( $params );
	return rest_do_request( $req );
};
$titles = static fn( array $occs ): array => array_map( static fn( $o ) => $o->title, $occs );
$render = static function ( array $atts, array $get, array $opts = [] ): string {
	Calendar::reset();
	$_GET                   = $get;
	$_SERVER['REQUEST_URI'] = '/program-events/';
	$html                   = Calendar::render( $atts, $opts );
	$_GET                   = [];
	return $html;
};
// The HTML of one view element whose text contains $needle (cell, day column, bar).
$label = static function ( string $html ): string {
	return preg_match( '#<h2 class="skm-events__range">([^<]*)</h2>#', $html, $m ) ? html_entity_decode( $m[1] ) : '';
};

foreach ( [ 'workshops' => 'BDT Workshops', 'concerts' => 'BDT Concerts' ] as $slug => $name ) {
	$r = wp_insert_term( $name, 'skm_event_category', [ 'slug' => 'bdt-' . $slug ] );
	$terms[ $slug ] = is_wp_error( $r ) ? (int) $r->get_error_data() : (int) $r['term_id'];
}
rest_get_server(); // registers the routes

// ================================================================== F09: REST
$t->section( 'REST /skm-events/v1/events: malformed dates are a 400, valid windows a 200' );
$set_tz( 'America/New_York' );
$event( 'BDT Historic', [ 'start_at' => '2020-03-10 10:00:00', 'end_at' => '2020-03-10 11:00:00' ] );
$event( 'BDT Future', [ 'start_at' => '2027-02-10 10:00:00', 'end_at' => '2027-02-10 11:00:00' ] );
$event( 'BDT Far', [ 'start_at' => '2030-06-01 10:00:00', 'end_at' => '2030-06-01 11:00:00' ] );

foreach ( [
	'from=not-a-date'         => [ 'from' => 'not-a-date' ],
	'from=2026-99-01'         => [ 'from' => '2026-99-01' ],
	'from=2026-02-30'         => [ 'from' => '2026-02-30' ],
	'from=2025-02-29'         => [ 'from' => '2025-02-29' ],
	'from[]=x'                => [ 'from' => [ 'x' ] ],
	'to=2026-13-01'           => [ 'to' => '2026-13-01' ],
	'to[]=2026-01-01'         => [ 'to' => [ '2026-01-01' ] ],
	'from > to'               => [ 'from' => '2026-12-10', 'to' => '2026-12-01' ],
	// The contract is YYYY-MM-DD or YYYYMMDD, nothing in between (review R04).
	'from=2026-1007 (mixed)'  => [ 'from' => '2026-1007' ],
	'from=202610-07 (mixed)'  => [ 'from' => '202610-07' ],
	'from=20260230 (compact)' => [ 'from' => '20260230' ],
	'from=2026/10/07'         => [ 'from' => '2026/10/07' ],
	'from=today'              => [ 'from' => 'today' ],
	'from=2026-10 (partial)'  => [ 'from' => '2026-10' ],
	'compact from > to'       => [ 'from' => '20261210', 'to' => '20261201' ],
] as $label_ => $params ) {
	$res  = $rest( $params );
	$data = $res->get_data();
	$t->check( "400 rest_invalid_param for $label_", $res->get_status() === 400 && ( $data['code'] ?? '' ) === 'rest_invalid_param', $res->get_status() . ' ' . wp_json_encode( $data ) );
}
$ok = $rest( [ 'from' => '2020-01-01', 'to' => '2020-12-31', 'limit' => 100 ] );
$t->check( '200 for a historic window, with its event', $ok->get_status() === 200 && in_array( 'BDT Historic', array_column( $ok->get_data(), 'title' ), true ), (string) $ok->get_status() );
$ok = $rest( [ 'from' => '2027-02-01', 'to' => '2027-02-28', 'limit' => 100 ] );
$t->check( '200 for a future window, with its event', $ok->get_status() === 200 && in_array( 'BDT Future', array_column( $ok->get_data(), 'title' ), true ), (string) $ok->get_status() );
$ok = $rest( [ 'from' => '20270201', 'to' => '20270228', 'limit' => 100 ] );
$t->check( '200 for the compact form YYYYMMDD, same window', $ok->get_status() === 200 && in_array( 'BDT Future', array_column( $ok->get_data(), 'title' ), true ), (string) $ok->get_status() );
$msg = (string) ( $rest( [ 'from' => '2026-1007' ] )->get_data()['data']['params']['from'] ?? '' ); // core nests the parameter's own message
$t->check( 'the 400 message names both accepted forms', str_contains( $msg, 'YYYY-MM-DD' ) && str_contains( $msg, 'YYYYMMDD' ), $msg );
$ok = $rest( [ 'from' => '2028-02-29', 'to' => '2028-02-29' ] );
$t->check( '200 for a leap day', $ok->get_status() === 200 );
$ok = $rest( [ 'from' => '' ] );
$t->check( '200 for an empty from (default window)', $ok->get_status() === 200 );
$ok = $rest( [ 'from' => '2026-01-01', 'to' => '2999-12-31', 'limit' => 100 ] );
$t->check( '200 for a far-future to (clamped to the 5-year ceiling)', $ok->get_status() === 200 && in_array( 'BDT Future', array_column( $ok->get_data(), 'title' ), true ) );
$ok = $rest( [ 'from' => '2040-01-01' ] );
$t->check( '200 and no events for a window starting beyond the ceiling', $ok->get_status() === 200 && $ok->get_data() === [] );
$t->check( 'route documents from/to', str_contains( (string) ( rest_get_server()->get_routes()['/skm-events/v1/events'][0]['args']['to']['description'] ?? '' ), 'five years' ) );

// =========================================================== F09: repository
$t->section( 'EventRepository: invalid input is a controlled default, never an exception' );
$repo = new EventRepository();
$threw = static function ( callable $fn ): string {
	try { $fn(); return ''; } catch ( \Throwable $e ) { return get_class( $e ) . ': ' . $e->getMessage(); }
};
foreach ( [ 'garbage from' => [ 'from' => 'not-a-date' ], 'impossible to' => [ 'to' => '2026-02-30' ], 'array from' => [ 'from' => [ 'x' ] ], 'object to' => [ 'to' => new stdClass() ], 'huge page' => [ 'page' => PHP_INT_MAX ], 'array page' => [ 'page' => [ 2 ] ], 'huge limit, page 3' => [ 'limit' => '99999999999999999999', 'page' => 3 ], 'huge limit, huge page' => [ 'limit' => PHP_INT_MAX, 'page' => PHP_INT_MAX ] ] as $what => $args ) {
	$e = $threw( static fn() => $repo->query( $args ) );
	$t->check( "no exception: $what", $e === '', $e );
}
$t->check( 'garbage from behaves as the default window', $titles( $repo->query( [ 'from' => 'nope', 'limit' => 100 ] )['occurrences'] ) === $titles( $repo->query( [ 'limit' => 100 ] )['occurrences'] ) );
$t->check( 'inverted window (from > to) holds nothing', $repo->query( [ 'from' => '2027-02-28', 'to' => '2027-02-01' ] )['total'] === 0 );
$t->check( 'from beyond the default end: window runs from + horizon', in_array( 'BDT Far', $titles( $repo->query( [ 'from' => '2030-01-01', 'paginate' => false ] )['occurrences'] ), true ) );

// Corrupt stored recurrence values (written raw, as a bad import might).
$bad = $event( 'BDT Corrupt Rule', [ 'start_at' => '2026-11-03 10:00:00', 'end_at' => '2026-11-03 11:00:00', 'recurrence_enabled' => true, 'recurrence_frequency' => 'weekly', 'recurrence_end_mode' => 'on_date' ] );
update_post_meta( $bad, 'recurrence_end_date', '2026-02-30' );
update_post_meta( $bad, 'recurrence_interval', '99999999999999999999' );
EventSync::reindex( $bad );
$e = $threw( static fn() => $repo->query( [ 'from' => '2026-11-01', 'to' => '2026-11-30', 'paginate' => false ] ) );
$t->check( 'corrupt end date + overflowing interval: no exception', $e === '', $e );
$bad2 = $event( 'BDT Day Zero', [ 'start_at' => '2026-11-05 10:00:00', 'end_at' => '2026-11-05 11:00:00', 'recurrence_enabled' => true, 'recurrence_frequency' => 'monthly', 'recurrence_monthly_mode' => 'day_of_month' ] );
update_post_meta( $bad2, 'recurrence_monthly_day', '0' );
update_post_meta( $bad2, 'recurrence_inclusions', '1' );
update_post_meta( $bad2, 'recurrence_inclusions_0_date', '2026-02-30' );
EventSync::reindex( $bad2 );
$got = $titles( $repo->query( [ 'from' => '2026-11-01', 'to' => '2027-01-31', 'paginate' => false ] )['occurrences'] );
$t->check( 'monthly day 0 and an impossible inclusion are skipped, not rolled into another date', ! in_array( 'BDT Day Zero', $got, true ) );
$huge = $event( 'BDT Huge Interval', [ 'start_at' => '2026-11-04 10:00:00', 'end_at' => '2026-11-04 11:00:00', 'recurrence_enabled' => true, 'recurrence_frequency' => 'weekly', 'recurrence_end_mode' => 'never' ] );
update_post_meta( $huge, 'recurrence_interval', '99999999999999999999' );
EventSync::reindex( $huge );
EventSync::flush();
$got = $titles( $repo->query( [ 'from' => '2026-11-01', 'to' => '2026-11-30', 'paginate' => false ] )['occurrences'] );
$t->check( 'an overflowing interval keeps the event\'s own first date (once)', count( array_keys( $got, 'BDT Huge Interval', true ) ) === 1, implode( ', ', $got ) );
$_GET = [ 'skm_page' => '3' ];
$e    = $threw( static fn() => do_shortcode( '[skm_events limit="99999999999999999999"]' ) );
$_GET = [];
$t->check( 'shortcode limit="99999999999999999999" with ?skm_page=3: no fatal', $e === '', $e );

$t->section( 'Browser cursors: invalid -> the current period, no exception' );
foreach ( [ [ 'skm_view' => 'month', 'skm_month' => '2026-99' ], [ 'skm_view' => 'day', 'skm_day' => '2026-02-30' ], [ 'skm_view' => 'week', 'skm_week' => [ 'x' ] ], [ 'skm_view' => [ 'month' ] ], [ 'skm_view' => 'list', 'skm_page' => '999999999999999999999' ] ] as $get ) {
	$e = $threw( static fn() => $render( [], $get ) );
	$t->check( 'renders: ' . http_build_query( $get ), $e === '', $e );
}
$t->check( 'shortcode from=2026-02-30 is ignored (default window)', $threw( static fn() => do_shortcode( '[skm_events from="2026-02-30" to="nope"]' ) ) === '' );

// ======================================================== F10: calendar timezone
$today = [];
foreach ( [ 'Pacific/Auckland', 'America/Los_Angeles' ] as $zone ) {
	$t->section( "Calendar timezone $zone: Today agrees across archive, shortcode, toolbar and REST" );
	$tz  = new DateTimeZone( $zone );
	$now = new DateTimeImmutable( 'now', $tz );
	$d   = static fn( string $rel ) => $now->modify( $rel )->format( 'Y-m-d' );
	$today[ $zone ] = $d( 'today' );

	// Created BEFORE the switch, so they are indexed in the previous zone and
	// only the queued re-index can put them right.
	$ids = [
		$event( "BDT $zone before", [ 'start_at' => $d( 'yesterday' ) . ' 23:00:00', 'end_at' => $d( 'yesterday' ) . ' 23:30:00' ] ),
		$event( "BDT $zone early", [ 'start_at' => $d( 'today' ) . ' 00:30:00', 'end_at' => $d( 'today' ) . ' 01:00:00' ] ),
		$event( "BDT $zone late", [ 'start_at' => $d( 'today' ) . ' 23:30:00', 'end_at' => $d( 'today' ) . ' 23:50:00' ] ),
		$event( "BDT $zone after", [ 'start_at' => $d( 'tomorrow' ) . ' 00:10:00', 'end_at' => $d( 'tomorrow' ) . ' 00:40:00' ] ),
	];
	$set_tz( $zone );
	$t->check( 'Helpers::tz() is the plugin setting', Helpers::tz()->getName() === $zone );
	$t->check( 'saving the setting queued a re-index, and the maintenance job finished it', $queued && ! Maintenance::reindex_pending() );
	$want_label = $now->format( 'l, F j, Y' );

	$archive = $render( [], [ 'skm_view' => 'day' ] );
	$short   = ( static function () { Calendar::reset(); $_SERVER['REQUEST_URI'] = '/one/'; return do_shortcode( '[skm_events view="day"]' ); } )();
	foreach ( [ 'archive' => $archive, 'shortcode' => $short ] as $where => $html ) {
		$t->check( "$where: day label is today in $zone ($want_label)", $label( $html ) === $want_label, $label( $html ) );
		$t->check( "$where: 00:30 and 23:30 today are shown", str_contains( $html, "BDT $zone early" ) && str_contains( $html, "BDT $zone late" ) );
		$t->check( "$where: 23:00 yesterday and 00:10 tomorrow are not", ! str_contains( $html, "BDT $zone before" ) && ! str_contains( $html, "BDT $zone after" ) );
	}
	$month = $render( [], [ 'skm_view' => 'month', 'skm_month' => '2020-01' ] );
	$t->check( 'toolbar Today link targets this month in the zone', str_contains( $month, 'skm_month=' . $now->format( 'Y-m' ) ) );
	$dayv = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2020-01-01' ] );
	$t->check( 'toolbar Today link targets today in the zone', (bool) preg_match( '#datenav-today"[^>]*href="[^"]*skm_day=' . $today[ $zone ] . '#', $dayv ) );

	$api = array_column( $rest( [ 'limit' => 100 ] )->get_data(), 'title' );
	$t->check( 'REST default window starts today in the zone', in_array( "BDT $zone early", $api, true ) && in_array( "BDT $zone late", $api, true ) && ! in_array( "BDT $zone before", $api, true ) );
	$api = array_column( $rest( [ 'from' => $today[ $zone ], 'to' => $today[ $zone ], 'limit' => 100 ] )->get_data(), 'title' );
	$t->check( 'REST from=to=today: exactly the two of today', in_array( "BDT $zone early", $api, true ) && in_array( "BDT $zone late", $api, true ) && ! in_array( "BDT $zone before", $api, true ) && ! in_array( "BDT $zone after", $api, true ), implode( ', ', $api ) );
	$list = $render( [ 'view' => 'list', 'search' => "BDT $zone" ], [] );
	$t->check( 'list view (default window) starts today', str_contains( $list, "BDT $zone early" ) && str_contains( $list, "BDT $zone late" ) && ! str_contains( $list, "BDT $zone before" ) );

	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
echo PHP_EOL . sprintf( "  (today: Auckland %s, Los Angeles %s — %s this run)\n", $today['Pacific/Auckland'], $today['America/Los_Angeles'], $today['Pacific/Auckland'] === $today['America/Los_Angeles'] ? 'the same date' : 'different dates' );

// ============================================================== F10: DST weeks
$bar = static function ( string $html, string $title ): string {
	return preg_match( '#<a class="skm-events__bar[^"]*"[^>]*title="' . preg_quote( $title, '#' ) . '"[^>]*style="grid-column: (\d+) / (\d+);#s', $html, $m ) ? "$m[1]/$m[2]" : '';
};
$column = static function ( string $html, string $title ): int {
	// Which weekday column (1-7) lists $title.
	$parts = preg_split( '#<div class="skm-events__weekday" style="grid-column:#', $html );
	foreach ( array_slice( $parts, 1 ) as $part ) {
		if ( str_contains( strstr( $part, '<a class="skm-events__bar', true ) ?: $part, '>' . $title . '<' ) ) {
			return (int) $part;
		}
	}
	return 0;
};

$t->section( 'US daylight-saving week (DST ends Sun 2026-11-01), calendar America/Los_Angeles' );
$set_tz( 'America/Los_Angeles' );
$event( 'BDT US Overnight', [ 'start_at' => '2026-10-31 22:00:00', 'end_at' => '2026-11-01 03:00:00' ] );
$event( 'BDT US Long Weekend', [ 'start_at' => '2026-10-30 00:00:00', 'end_at' => '2026-11-02 00:00:00', 'all_day' => true ] );
$event( 'BDT US Sunday', [ 'start_at' => '2026-10-25 09:00:00', 'end_at' => '2026-10-25 10:00:00', 'recurrence_enabled' => true, 'recurrence_frequency' => 'weekly', 'recurrence_weekly_days' => [ 'sun' ], 'recurrence_end_mode' => 'on_date', 'recurrence_end_date' => '2026-11-15' ] );
$wk = $render( [], [ 'skm_view' => 'week', 'skm_week' => '2026-10-28' ] );
$t->check( 'week label is Oct 26 – Nov 1', $label( $wk ) === 'Oct 26 – Nov 1, 2026', $label( $wk ) );
$t->check( 'overnight Sat->Sun bar spans columns 6-7', $bar( $wk, 'BDT US Overnight' ) === '6/8', $bar( $wk, 'BDT US Overnight' ) );
$t->check( 'all-day Fri->Mon bar spans Fri-Sun in this week', $bar( $wk, 'BDT US Long Weekend' ) === '5/8', $bar( $wk, 'BDT US Long Weekend' ) );
$t->check( 'weekly 9 am lands in the Sunday column', $column( $wk, 'BDT US Sunday' ) === 7, (string) $column( $wk, 'BDT US Sunday' ) );
$wk2 = $render( [], [ 'skm_view' => 'week', 'skm_week' => '2026-11-02' ] );
$t->check( 'next week: the long weekend continues on Monday only', $bar( $wk2, 'BDT US Long Weekend' ) === '1/2', $bar( $wk2, 'BDT US Long Weekend' ) );
$day = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2026-11-01' ] );
$t->check( 'Nov 1 day view: the weekly event is still at 9:00 am (wall clock kept across DST)', (bool) preg_match( '#daygroup-time">\s*9:00 am\s*</h3>\s*<ul[^>]*>\s*<li[^>]*>\s*<a[^>]*>BDT US Sunday#', $day ) );
$t->check( 'Nov 1 day view lists the overnight event (it runs into Nov 1)', str_contains( $day, 'BDT US Overnight' ) );

$t->section( 'NZ daylight-saving week (DST starts Sun 2026-09-27), calendar Pacific/Auckland' );
$set_tz( 'Pacific/Auckland' );
$event( 'BDT NZ Span', [ 'start_at' => '2026-09-26 12:00:00', 'end_at' => '2026-09-28 12:00:00' ] );
$event( 'BDT NZ Sunday', [ 'start_at' => '2026-09-27 09:00:00', 'end_at' => '2026-09-27 10:00:00' ] );
$wk = $render( [], [ 'skm_view' => 'week', 'skm_week' => '2026-09-21' ] );
$t->check( 'Sat->Mon bar spans Sat-Sun in the DST week', $bar( $wk, 'BDT NZ Span' ) === '6/8', $bar( $wk, 'BDT NZ Span' ) );
$t->check( 'Sunday 9 am lands in the Sunday column', $column( $wk, 'BDT NZ Sunday' ) === 7, (string) $column( $wk, 'BDT NZ Sunday' ) );
$mo = $render( [], [ 'skm_view' => 'month', 'skm_month' => '2026-09' ] );
$t->check( 'month view: Sunday 9 am listed in the cell of the 27th', (bool) preg_match( '#skm_day=2026-09-27"[^>]*>.*?</a>\s*<ul class="skm-events__cell-list">.*?BDT NZ Sunday#s', $mo ) );

// ===================================================== F10: event's own timezone
$t->section( 'An event in another timezone lands on the right calendar day (calendar America/Los_Angeles)' );
$set_tz( 'America/Los_Angeles' );
$event( 'BDT Auckland Talk', [ 'start_at' => '2026-11-10 09:00:00', 'end_at' => '2026-11-10 10:00:00', 'timezone' => 'Pacific/Auckland' ] );
$event( 'BDT Auckland Fair', [ 'start_at' => '2026-11-12 00:00:00', 'end_at' => '2026-11-12 23:59:00', 'all_day' => true, 'timezone' => 'Pacific/Auckland' ] );
$event( 'BDT Auckland Fete', [ 'start_at' => '2026-11-12 00:00:00', 'all_day' => true, 'timezone' => 'Pacific/Auckland' ] );
$d9  = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2026-11-09' ] );
$d10 = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2026-11-10' ] );
$t->check( 'Auckland 9 am Nov 10 is on the LA calendar Nov 9 at 12:00 pm', (bool) preg_match( '#daygroup-time">\s*12:00 pm\s*</h3>.*?BDT Auckland Talk#s', $d9 ) );
$t->check( 'day view shows its local time with the zone', str_contains( $d9, 'Local time: Nov 10, 9:00 am NZDT' ) );
$t->check( 'and it is not on Nov 10', ! str_contains( $d10, 'BDT Auckland Talk' ) );
$nov = $render( [], [ 'skm_view' => 'month', 'skm_month' => '2026-11' ] );
$t->check( 'month view: in the cell of the 9th', (bool) preg_match( '#skm_day=2026-11-09"[^>]*>(?:(?!skm_day=).)*?BDT Auckland Talk#s', $nov ) );
$d11 = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2026-11-11' ] );
$d12 = $render( [], [ 'skm_view' => 'day', 'skm_day' => '2026-11-12' ] );
$t->check( 'all-day Auckland Nov 12 keeps its date (Nov 12, not Nov 11)', str_contains( $d12, 'BDT Auckland Fair' ) && ! str_contains( $d11, 'BDT Auckland Fair' ) );
$t->check( 'all-day with no end time also shows on Nov 12 only', str_contains( $d12, 'BDT Auckland Fete' ) && ! str_contains( $d11, 'BDT Auckland Fete' ) );
$map = $render( [ 'view' => 'map', 'from' => '2026-11-01', 'to' => '2026-11-30', 'search' => 'BDT Auckland Talk' ], [] );
$t->check( 'map view: the calendar date (Nov 9) plus its local time and zone', str_contains( $map, 'Nov 9, 2026' ) && str_contains( $map, 'Local time: Nov 10, 9:00 am NZDT' ), preg_replace( '/\s+/', ' ', wp_strip_all_tags( $map ) ) );
$sum = $render( [ 'view' => 'summary', 'from' => '2026-11-01', 'to' => '2026-11-30', 'search' => 'BDT Auckland' ], [] );
$t->check( 'summary view: the calendar date (Nov 9) plus its local time and zone', (bool) preg_match( '#summary-date[^>]*>\s*Nov 9\s*</time>\s*<span class="skm-events__summary-title">BDT Auckland Talk#', $sum ) && str_contains( $sum, 'Local time: Nov 10, 9:00 am NZDT' ), preg_replace( '/\s+/', ' ', wp_strip_all_tags( $sum ) ) );
$t->check( 'summary view: an all-day Auckland date has no local-time note', (bool) preg_match( '#Nov 12\s*</time>\s*<span class="skm-events__summary-title">BDT Auckland Fair\s*</span>#', $sum ) );

// ================================================= F13.3: fixed term constraint
$t->section( 'A term page keeps its own term: a URL facet cannot replace it' );
$event( 'BDT Fixed Workshop', [ 'start_at' => '2026-12-08 10:00:00', 'end_at' => '2026-12-08 11:00:00' ], [ $terms['workshops'] ] );
$event( 'BDT Fixed Concert', [ 'start_at' => '2026-12-09 10:00:00', 'end_at' => '2026-12-09 11:00:00' ], [ $terms['concerts'] ] );
$html = $render( [], [ 'skm_view' => 'month', 'skm_month' => '2026-12', 'skm_cat' => 'bdt-concerts' ], [ 'fixed' => [ 'category' => 'bdt-workshops' ], 'base_url' => '/event-category/bdt-workshops/' ] );
$t->check( 'shows the term\'s events', str_contains( $html, 'BDT Fixed Workshop' ) );
$t->check( 'ignores ?skm_cat for another term', ! str_contains( $html, 'BDT Fixed Concert' ) );
$t->check( 'does not offer the fixed facet', ! str_contains( $html, 'name="skm_cat[]"' ) );
$t->check( 'links never carry the stale facet', ! str_contains( $html, 'skm_cat=' ) );

// ===================================== F16: the page's own calendar is instance 1
$t->section( 'Archive: the template\'s calendar owns skm_* even when an embed renders first' );
$main = static function ( array $query ): void {
	$GLOBALS['wp_query']     = new WP_Query( $query );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
};
$root = static fn( string $html ): string => preg_match( '#<div class="skm-events-root"[^>]*data-skm-instance="(\d+)" data-skm-prefix="([a-z0-9]+)"#', $html, $m ) ? "$m[1]/$m[2]" : '';
$main( [ 'post_type' => 'skm_event' ] );
$t->check( 'main query is the event archive', \SkmEvents\Frontend\Pages::current() === 'archive' );
$GLOBALS['template']    = SKM_EVENTS_DIR . 'templates/page-classic.php';
$_GET                   = [ 'skm_view' => 'month', 'skm_month' => '2026-12' ];
$_SERVER['REQUEST_URI'] = '/program-events/?skm_view=month&skm_month=2026-12';
Calendar::reset();
$widget  = do_shortcode( '[skm_events view="summary"]' ); // e.g. a header widget, rendered first
$archive = Calendar::render();
$t->check( 'header embed rendered first is instance 2 (skm2) and stays a summary', $root( $widget ) === '2/skm2' && str_contains( $widget, 'skm-events--summary' ), $root( $widget ) );
$t->check( 'the archive calendar is instance 1 (skm) and follows ?skm_view=month&skm_month', $root( $archive ) === '1/skm' && $label( $archive ) === 'December 2026', $root( $archive ) . ' ' . $label( $archive ) );
// A theme's own SKM template (not the plugin's wrapper) places calendars itself: render order.
$GLOBALS['template'] = get_stylesheet_directory() . '/archive-skm_event.php';
Calendar::reset();
$t->check( 'under a theme\'s own template the first embed is instance 1', $root( do_shortcode( '[skm_events view="month"]' ) ) === '1/skm' );
// Any other page: calendars are numbered in render order.
$main( [ 'post_type' => 'page', 'posts_per_page' => 1 ] );
$GLOBALS['template'] = SKM_EVENTS_DIR . 'templates/page-classic.php';
Calendar::reset();
$first  = $root( do_shortcode( '[skm_events]' ) );
$second = $root( do_shortcode( '[skm_events]' ) );
$t->check( 'on an ordinary page embeds are numbered in render order', $first === '1/skm' && $second === '2/skm2', "$first $second" );
$_GET = [];
unset( $GLOBALS['template'] );
$main( [] );

// ================================================================== cleanup
foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $terms as $id ) {
	wp_delete_term( $id, 'skm_event_category' );
}
$saved_tz === null ? FieldStore::delete_option( 'default_timezone' ) : FieldStore::set_option( 'default_timezone', $saved_tz );
EventSync::flush();

restore_error_handler();
$t->check( 'no PHP warnings/notices from the plugin', $warnings === [], implode( ' | ', array_slice( $warnings, 0, 5 ) ) );
$t->done();
