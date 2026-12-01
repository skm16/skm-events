<?php
/**
 * Native field layer (F01, F02, F11): SKM Events reads and writes its fields
 * through WordPress metadata/options, with or without ACF.
 *
 * Seeds RAW legacy rows exactly as ACF-era data is stored on a real site
 * (update_field() wrote Y-m-d dates, the ACF UI writes Ymd; empty relations are
 * 'a:0:{}'; repeaters are count + indexed rows; settings are options_*), then
 * checks native reads, false values, ACF-layout writes, the query index and the
 * cache.
 *
 * Run it twice in a disposable site: once with ACF inactive, once with ACF (free
 * or Pro) active. With ACF active it also compares every value with ACF's own
 * get_field() and the occurrences with the OLD ACF-based read path, proving the
 * native layer reads legacy data exactly as before — without re-saving posts.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/fields-native-test.php
 */

require __DIR__ . '/support/wp-test.php';

use SkmEvents\Events\Cache;
use SkmEvents\Events\DateRange;
use SkmEvents\Events\EventRepository;
use SkmEvents\Events\EventSync;
use SkmEvents\Events\Maintenance;
use SkmEvents\Events\RecurrenceExpander;
use SkmEvents\Events\RecurrenceRule;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;

$t   = new SkmTest\Checks();
$acf = function_exists( 'get_field' );
echo 'ACF active: ' . ( $acf ? 'yes (' . ( defined( 'ACF_VERSION' ) ? ACF_VERSION : '?' ) . ')' : 'no' ) . PHP_EOL;

global $wpdb;
$made = [];
$post = static function ( string $type, string $title, string $status = 'publish' ) use ( &$made ): int {
	$id = (int) wp_insert_post( [ 'post_type' => $type, 'post_status' => $status, 'post_title' => $title ] );
	$made[] = $id;
	return $id;
};
$raw = static function ( int $id, array $rows ): void {
	foreach ( $rows as $k => $v ) {
		add_post_meta( $id, $k, $v ); // bypasses FieldStore: legacy storage as found
	}
};

// ------------------------------------------------------------- legacy fixture
$v1 = $post( 'skm_event_venue', 'Fixture Hall' );
$v2 = $post( 'skm_event_venue', 'Fixture Annex' );
$raw( $v1, [ 'address_1' => '1 Main St', '_address_1' => 'field_skm_v_addr1', 'city' => 'Springfield', '_city' => 'field_skm_v_city',
	// A real site's venue rows point at the ORGANIZER's phone key (ACF resolved
	// the shared name 'phone' to the first group). Must still read.
	'phone' => '555-0100', '_phone' => 'field_skm_o_phone', 'lat' => '40.7128', '_lat' => 'field_skm_v_lat', 'lng' => '', '_lng' => 'field_skm_v_lng' ] );

$ev = $post( 'skm_event', 'Legacy weekly' );
$raw( $ev, [
	'start_at' => '2026-11-02 18:00:00', '_start_at' => 'field_skm_start',
	'end_at' => '', '_end_at' => 'field_skm_end',
	'all_day' => '0', '_all_day' => 'field_skm_all_day',
	'timezone' => 'America/Chicago', '_timezone' => 'field_skm_timezone',
	'event_status' => 'scheduled', '_event_status' => 'field_skm_status',
	'featured' => '1', '_featured' => 'field_skm_featured',
	'cost' => '0', '_cost' => 'field_skm_cost',
	'cta_label' => '', '_cta_label' => 'field_skm_cta',
	'recurrence_enabled' => '1', '_recurrence_enabled' => 'field_skm_rec_enabled',
	'recurrence_frequency' => 'weekly', '_recurrence_frequency' => 'field_skm_rec_freq',
	'recurrence_interval' => '1', '_recurrence_interval' => 'field_skm_rec_interval',
	'recurrence_weekly_days' => [ 'mon', 'fri' ], '_recurrence_weekly_days' => 'field_skm_rec_weekdays',
	'recurrence_end_mode' => 'on_date', '_recurrence_end_mode' => 'field_skm_rec_end_mode',
	'recurrence_end_date' => '2026-12-31', '_recurrence_end_date' => 'field_skm_rec_end_date',
	'recurrence_inclusions' => '1', '_recurrence_inclusions' => 'field_skm_rec_inclusions',
	'recurrence_inclusions_0_date' => '2026-11-10', '_recurrence_inclusions_0_date' => 'field_skm_rec_inc_date',
	'recurrence_exclusions' => '1', '_recurrence_exclusions' => 'field_skm_rec_exclusions',
	'recurrence_exclusions_0_date' => '20261106', '_recurrence_exclusions_0_date' => 'field_skm_rec_exc_date',
	'venues' => [ (string) $v1, (string) $v2 ], '_venues' => 'field_skm_venues',
	'organizers' => [], '_organizers' => 'field_skm_organizers',
	'series' => '', '_series' => 'field_skm_series',
	'rsvp_enabled' => '1', '_rsvp_enabled' => 'field_skm_rsvp_enabled',
	'rsvp_capacity' => '25', '_rsvp_capacity' => 'field_skm_rsvp_capacity',
	'rsvp_send_confirmation' => '0', '_rsvp_send_confirmation' => 'field_skm_rsvp_confirm',
	'rsvp_fields' => '2', '_rsvp_fields' => 'field_skm_rsvp_fields',
	'rsvp_fields_0_label' => 'Affiliation', '_rsvp_fields_0_label' => 'field_skm_rsvp_f_label',
	'rsvp_fields_0_type' => 'text', '_rsvp_fields_0_type' => 'field_skm_rsvp_f_type',
	'rsvp_fields_0_choices' => '', '_rsvp_fields_0_choices' => 'field_skm_rsvp_f_choices',
	'rsvp_fields_0_required' => '1', '_rsvp_fields_0_required' => 'field_skm_rsvp_f_required',
	'rsvp_fields_1_label' => 'Dietary', '_rsvp_fields_1_label' => 'field_skm_rsvp_f_label',
	'rsvp_fields_1_type' => 'select', '_rsvp_fields_1_type' => 'field_skm_rsvp_f_type',
	'rsvp_fields_1_choices' => "None\nVegan", '_rsvp_fields_1_choices' => 'field_skm_rsvp_f_choices',
	'rsvp_fields_1_required' => '0', '_rsvp_fields_1_required' => 'field_skm_rsvp_f_required',
	'members_only' => '1', '_members_only' => 'field_theme_members', // a theme's own field
] );
// Settings switched OFF, as an ACF true_false stores them.
$options = [ 'expose_rest_routes' => '0', 'show_past_events' => '0', 'default_cta_label' => '', 'events_per_page' => '500', 'cache_ttl' => '3600' ];
foreach ( $options as $k => $v ) {
	update_option( 'options_' . $k, $v );
	update_option( '_options_' . $k, 'field_skm_opt_x' );
}
wp_cache_flush();

// ---------------------------------------------------------------- reads (F01)
$t->section( 'Legacy rows read natively' );
$t->check( 'start_at', Helpers::get_field( 'start_at', $ev, '' ) === '2026-11-02 18:00:00' );
$t->check( 'blank end_at is missing -> default', Helpers::get_field( 'end_at', $ev, 'DEF' ) === 'DEF' );
$t->check( "all_day '0' -> false", Helpers::get_field( 'all_day', $ev, 1 ) === false );
$t->check( "featured '1' -> true", Helpers::get_field( 'featured', $ev, 0 ) === true );
$t->check( "text '0' stays '0' (cost)", Helpers::get_field( 'cost', $ev, 'x' ) === '0' );
$t->check( "text '' stays '' (cta_label)", Helpers::get_field( 'cta_label', $ev, 'x' ) === '' );
$t->check( 'checkbox -> list', Helpers::get_field( 'recurrence_weekly_days', $ev, [] ) === [ 'mon', 'fri' ] );
$t->check( 'date Y-m-d', Helpers::get_field( 'recurrence_end_date', $ev, '' ) === '2026-12-31' );
$t->check( 'repeater with Y-m-d row', Helpers::get_field( 'recurrence_inclusions', $ev, [] ) === [ [ 'date' => '2026-11-10' ] ] );
$t->check( 'repeater with Ymd row normalizes', Helpers::get_field( 'recurrence_exclusions', $ev, [] ) === [ [ 'date' => '2026-11-06' ] ] );
$t->check( 'relation -> int list', Helpers::get_field( 'venues', $ev, [] ) === [ $v1, $v2 ] );
$t->check( "'a:0:{}' relation -> [] (present, empty)", Helpers::get_field( 'organizers', $ev, 'DEF' ) === [] );
$t->check( "blank single relation -> default", Helpers::get_field( 'series', $ev, 0 ) === 0 );
$t->check( 'rsvp_enabled', Helpers::get_field( 'rsvp_enabled', $ev, 0 ) === true );
$t->check( 'rsvp_capacity', (int) Helpers::get_field( 'rsvp_capacity', $ev, 0 ) === 25 );
$q = Helpers::get_field( 'rsvp_fields', $ev, [] );
$t->check( 'question repeater rows', is_array( $q ) && count( $q ) === 2
	&& $q[0] === [ 'label' => 'Affiliation', 'type' => 'text', 'choices' => '', 'required' => true ]
	&& $q[1] === [ 'label' => 'Dietary', 'type' => 'select', 'choices' => "None\nVegan", 'required' => false ], wp_json_encode( $q ) );
$t->check( 'unknown (theme) field read raw', Helpers::get_field( 'members_only', $ev, '' ) === '1' );
$t->check( 'venue text', Helpers::get_field( 'city', $v1, '' ) === 'Springfield' );
$t->check( 'venue phone despite foreign reference key', Helpers::get_field( 'phone', $v1, '' ) === '555-0100' );
$t->check( 'venue number', Helpers::get_field( 'lat', $v1, null ) === '40.7128' );
$t->check( 'venue blank number -> default', Helpers::get_field( 'lng', $v1, null ) === null );

// ------------------------------------------------------------- false (F02)
$t->section( 'Stored false/0 settings stay off (F02)' );
$t->check( "send_confirmation '0' with default 1 -> false", Helpers::get_field( 'rsvp_send_confirmation', $ev, 1 ) === false );
$t->check( "expose_rest_routes '0' with default 1 -> false", Helpers::get_option( 'expose_rest_routes', 1 ) === false );
$t->check( 'show_past_events off', Helpers::get_option( 'show_past_events', 1 ) === false );
$t->check( 'blank CTA label falls back (blank_default)', Helpers::get_option( 'default_cta_label', 'Learn more' ) === 'Learn more' );
$t->check( 'missing option -> documented default', Helpers::get_option( 'recurrence_max_months', 12 ) === 12 );
$t->check( 'events_per_page clamped to 100', Helpers::int_option( 'events_per_page', 10, 1, 100 ) === 100 );
$GLOBALS['wp_rest_server'] = null;
$routes = rest_get_server()->get_routes();
$t->check( 'routes off -> skm-events/v1 list/single/preview absent', ! isset( $routes['/skm-events/v1/events'] ) && ! isset( $routes['/skm-events/v1/events/(?P<id>\d+)'] ) && ! isset( $routes['/skm-events/v1/preview/(?P<id>\d+)'] ) );
update_option( 'options_expose_rest_routes', '1' );
$GLOBALS['wp_rest_server'] = null;
$routes = rest_get_server()->get_routes();
$t->check( 'routes on -> present again', isset( $routes['/skm-events/v1/events'] ) && isset( $routes['/skm-events/v1/preview/(?P<id>\d+)'] ) );
delete_option( 'options_expose_rest_routes' );
$GLOBALS['wp_rest_server'] = null;
$t->check( 'routes setting never saved -> default on', isset( rest_get_server()->get_routes()['/skm-events/v1/events'] ) );
$GLOBALS['wp_rest_server'] = null;

// ------------------------------------------------------- native writes (F01)
$t->section( 'Native writes use the ACF storage layout' );
$nv = $post( 'skm_event', 'Native one-off' );
add_post_meta( $nv, '_cost', 'field_theme_cost' ); // an existing foreign reference
FieldStore::set( $nv, 'start_at', '2026-11-15T09:30' );
FieldStore::set( $nv, 'end_at', '2026-11-15 11:00' );
FieldStore::set( $nv, 'all_day', false );
FieldStore::set( $nv, 'recurrence_end_date', '2026-12-01' );
FieldStore::set( $nv, 'venues', [ $v1 ] );
FieldStore::set( $nv, 'organizers', [] );
FieldStore::set( $nv, 'series', '' );
FieldStore::set( $nv, 'cost', 'Free \\ Members' );
FieldStore::set( $nv, 'rsvp_fields', [
	[ 'label' => 'One', 'type' => 'text', 'choices' => '', 'required' => true ],
	[ 'label' => 'Two', 'type' => 'select', 'choices' => "A\nB", 'required' => false ],
	[ 'label' => 'Three', 'type' => 'email', 'choices' => '', 'required' => false ],
] );
$m = static fn( string $k ) => get_post_meta( $nv, $k, true );
$t->check( 'datetime-local stored as Y-m-d H:i:s', $m( 'start_at' ) === '2026-11-15 09:30:00' );
$t->check( 'true_false stored as 0', $m( 'all_day' ) === '0' );
$t->check( 'date stored as Ymd (ACF format)', $m( 'recurrence_end_date' ) === '20261201' );
$t->check( 'relation stored as string list', $m( 'venues' ) === [ (string) $v1 ] );
$t->check( 'empty relation stored as empty array', $m( 'organizers' ) === [] && metadata_exists( 'post', $nv, 'organizers' ) );
$t->check( 'reference row written', $m( '_start_at' ) === 'field_skm_start' && $m( '_venues' ) === 'field_skm_venues' );
$t->check( 'existing foreign reference row kept', $m( '_cost' ) === 'field_theme_cost' );
$t->check( 'backslash survives', Helpers::get_field( 'cost', $nv, '' ) === 'Free \\ Members' );
$t->check( 'repeater count + rows + refs', $m( 'rsvp_fields' ) === '3' && $m( 'rsvp_fields_2_label' ) === 'Three'
	&& $m( '_rsvp_fields_1_type' ) === 'field_skm_rsvp_f_type' && $m( 'rsvp_fields_0_required' ) === '1' );
FieldStore::set( $nv, 'rsvp_fields', [ [ 'label' => 'Only', 'type' => 'text', 'choices' => '', 'required' => false ] ] );
$t->check( 'shrinking a repeater deletes the dropped rows', $m( 'rsvp_fields' ) === '1' && ! metadata_exists( 'post', $nv, 'rsvp_fields_1_label' )
	&& ! metadata_exists( 'post', $nv, 'rsvp_fields_2_label' ) && ! metadata_exists( 'post', $nv, '_rsvp_fields_2_label' ) );
FieldStore::delete( $nv, 'rsvp_fields' );
$t->check( 'delete removes value, reference and rows', ! metadata_exists( 'post', $nv, 'rsvp_fields' ) && ! metadata_exists( 'post', $nv, '_rsvp_fields' ) && ! metadata_exists( 'post', $nv, 'rsvp_fields_0_label' ) );
FieldStore::set_option( 'show_past_events', false );
$t->check( 'option written as options_* 0', get_option( 'options_show_past_events' ) === '0' && Helpers::get_option( 'show_past_events', 1 ) === false );

// ------------------------------------------------------------ index sync
$t->section( 'Index rows follow field writes, whoever writes them' );
EventSync::flush(); // what shutdown does for writes made outside a post save
$t->check( 'native writes indexed at flush', (int) get_post_meta( $nv, '_skm_start_ts', true ) === ( new DateTimeImmutable( '2026-11-15 09:30:00', Helpers::tz() ) )->getTimestamp() );
$t->check( 'relation mirrored', array_map( 'intval', get_post_meta( $nv, '_skm_venue_id', false ) ) === [ $v1 ] );
$t->check( 'even raw legacy-style meta writes were indexed', EventSync::is_indexed( $ev ) );
// Simulate an event that predates indexing: no _skm_* rows at all.
foreach ( [ '_skm_start_ts', '_skm_end_ts', '_skm_all_day', '_skm_recurring', '_skm_recurrence_until_ts', '_skm_venue_id', '_skm_organizer_id' ] as $k ) {
	delete_post_meta( $ev, $k );
}
EventSync::flush();
$t->check( 'deleting index rows does not re-trigger indexing', ! EventSync::is_indexed( $ev ) );
$t->check( 'maintenance finds it', in_array( $ev, Maintenance::unindexed( 1000 ), true ) );
Maintenance::backfill( 1000 );
$t->check( 'back-fill indexes it without touching fields', EventSync::is_indexed( $ev ) && get_post_meta( $ev, '_skm_recurring', true ) === '1'
	&& get_post_meta( $ev, 'start_at', true ) === '2026-11-02 18:00:00' && get_post_meta( $ev, 'recurrence_exclusions_0_date', true ) === '20261106' );
update_post_meta( $nv, 'start_at', '2026-11-16 09:30:00' ); // e.g. `wp post meta update`
EventSync::flush();
$t->check( 'a raw meta update re-indexes', (int) get_post_meta( $nv, '_skm_start_ts', true ) === ( new DateTimeImmutable( '2026-11-16 09:30:00', Helpers::tz() ) )->getTimestamp() );

// ---------------------------------------------------------------- occurrences
$t->section( 'Occurrences from legacy rows' );
$repo = new EventRepository();
$keys = static function ( int $id ) use ( $repo ): array {
	return array_map( static fn( $o ) => $o->start->format( 'Y-m-d H:i T' ), $repo->query( [ 'post_id' => $id, 'from' => '2026-11-01', 'to' => '2026-11-30', 'paginate' => false ] )['occurrences'] );
};
$occ = $keys( $ev );
$t->check( 'recurring event expands', count( $occ ) > 4, implode( ', ', $occ ) );
$t->check( 'inclusion date present', (bool) array_filter( $occ, static fn( $k ) => str_starts_with( $k, '2026-11-10' ) ) );
$t->check( 'exclusion date absent', ! array_filter( $occ, static fn( $k ) => str_starts_with( $k, '2026-11-06' ) ) );
$t->check( 'event timezone honoured (CST)', str_contains( $occ[0] ?? '', 'CST' ), $occ[0] ?? '' );

// ------------------------------------------------------------------ cache (F11)
$t->section( 'Cache (F11)' );
$transients = static function () use ( $wpdb ): int {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_skm\\_ev\\_%'" );
};
update_option( 'options_cache_ttl', '0' );
$before = $transients();
$repo->query( [ 'from' => '2026-11-01', 'to' => '2026-11-30' ] );
$repo->query( [ 'from' => '2026-11-01', 'to' => '2026-11-30' ] );
$t->check( 'TTL 0: no cache rows written', $transients() === $before );
$t->check( 'TTL 0: reads bypassed', Cache::get( Cache::key( [ 'x' => 1 ] ) ) === null && ! Cache::enabled() );
update_option( 'options_cache_ttl', '3600' );
$args  = [ 'from' => '2026-11-01', 'to' => '2026-11-30', 'paginate' => false ];
$ids   = static fn() => array_unique( array_map( static fn( $o ) => $o->post_id, $repo->query( $args )['occurrences'] ) );
$warm  = $ids();
$t->check( 'TTL > 0: result cached', $transients() > $before && in_array( $nv, $warm, true ) );
// Quick Edit to draft goes through wp_update_post() -> transition_post_status.
wp_update_post( [ 'ID' => $nv, 'post_status' => 'draft' ] );
$t->check( 'draft after warm cache: gone from public results', ! in_array( $nv, $ids(), true ) );
wp_update_post( [ 'ID' => $nv, 'post_status' => 'publish' ] );
$t->check( 'republished: back', in_array( $nv, $ids(), true ) );
wp_update_post( [ 'ID' => $nv, 'post_status' => 'private' ] );
$t->check( 'private: gone', ! in_array( $nv, $ids(), true ) );
wp_update_post( [ 'ID' => $nv, 'post_status' => 'publish' ] );
$cat = wp_insert_term( 'Fixture Cat ' . wp_generate_password( 4, false ), 'skm_event_category' );
$warm = $repo->query( $args + [ 'category' => get_term( $cat['term_id'] )->slug ] )['total'];
wp_set_object_terms( $nv, [ (int) $cat['term_id'] ], 'skm_event_category' );
$t->check( 'term assignment invalidates', $repo->query( $args + [ 'category' => get_term( $cat['term_id'] )->slug ] )['total'] === $warm + 1 );
$gen = Cache::key( [] );
update_option( 'options_events_per_page', '7' );
$t->check( 'setting change starts a new generation', Cache::key( [] ) !== $gen );
$gen = Cache::key( [] );
update_post_meta( $nv, 'end_at', '2026-11-16 12:00:00' );
EventSync::flush();
$t->check( 'meta change starts a new generation (at flush)', Cache::key( [] ) !== $gen );
// A never-expiring row as the old cache_ttl=0 code left behind.
add_option( '_transient_skm_ev_1_legacy_fixture', [ 'x' ], '', 'yes' );
$t->check( 'maintenance finds never-expiring rows', in_array( '_transient_skm_ev_1_legacy_fixture', Maintenance::stale_cache_rows( 1000 ), true ) );
Maintenance::purge_cache_rows( 1000 );
$t->check( '...and removes only those', get_option( '_transient_skm_ev_1_legacy_fixture' ) === false && $transients() > 0 );
wp_delete_term( (int) $cat['term_id'], 'skm_event_category' );

// ------------------------------------------------- review regressions (1.9)
$t->section( 'Foundation review regressions' );
FieldStore::set_option( 'show_past_events', true );
$t->check( "setting reference row is ACF's _options_{name}", get_option( '_options_show_past_events' ) !== false && get_option( 'options__show_past_events' ) === false );
FieldStore::delete_option( 'show_past_events' );
$t->check( 'delete_option removes value and reference', get_option( 'options_show_past_events' ) === false && get_option( '_options_show_past_events' ) === false );

$odd = $post( 'skm_event', 'Odd stored values' );
$raw( $odd, [ 'start_at' => '2026/11/02 18:00', 'recurrence_end_date' => '2026-12-31 00:00:00', 'featured' => 'no', 'rsvp_capacity' => ' 12 ' ] );
$t->check( 'non-canonical stored datetime still reads (lenient read)', Helpers::get_field( 'start_at', $odd, '' ) === '2026-11-02 18:00:00' );
$t->check( 'non-canonical stored date still reads', Helpers::get_field( 'recurrence_end_date', $odd, '' ) === '2026-12-31' );
$t->check( "true_false reads like ACF (any non-empty but '0' is on)", Helpers::get_field( 'featured', $odd, false ) === true );
$t->check( 'number read as stored (trimmed)', Helpers::get_field( 'rsvp_capacity', $odd, 0 ) === '12' );
FieldStore::set( $odd, 'recurrence_count', 'abc' );
$t->check( 'non-numeric number is stored as given, not dropped', get_post_meta( $odd, 'recurrence_count', true ) === 'abc' );
$t->check( 'words are never read as dates', FieldStore::format( [ 'type' => 'date_time_picker' ], 'tomorrow' ) === null && FieldStore::format( [ 'type' => 'date_picker' ], '1793556000' ) === null );

// An auto-draft ("Add New") must not empty the calendar cache.
EventSync::flush(); // settle bumps owed by the writes above
$gen   = Cache::key( [] );
$draft = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft' ] );
$made[] = $draft;
EventSync::flush();
$t->check( 'auto-draft does not bump the cache generation', Cache::key( [] ) === $gen && ! EventSync::is_indexed( $draft ) );

// Writers inside a transaction hold the bump until it ends.
$gen = Cache::key( [] );
EventSync::hold();
update_post_meta( $nv, 'end_at', '2026-11-16 13:00:00' );
EventSync::after_write( $nv );
$held_same = Cache::key( [] ) === $gen;
EventSync::release();
$t->check( 'hold() defers the bump; release() pays it', $held_same && Cache::key( [] ) !== $gen );

// Changing the site timezone re-indexes events that rely on it (no re-save needed).
$tzEv = $post( 'skm_event', 'Relies on site timezone' );
FieldStore::set( $tzEv, 'start_at', '2026-11-30 22:00:00' );
EventSync::flush();
$before = (int) get_post_meta( $tzEv, '_skm_start_ts', true );
$oldTz  = get_option( 'timezone_string' );
$oldOff = get_option( 'gmt_offset' );
update_option( 'timezone_string', '' );
update_option( 'gmt_offset', 0 );
$t->check( 'timezone change requests a full re-index', Maintenance::reindex_pending() );
while ( Maintenance::reindex_pending() ) {
	( new Maintenance() )->run_cron();
}
$after = (int) get_post_meta( $tzEv, '_skm_start_ts', true );
$t->check( 'index rebuilt in the new site timezone', $after === ( new DateTimeImmutable( '2026-11-30 22:00:00', new DateTimeZone( '+00:00' ) ) )->getTimestamp() && $after !== $before );
$t->check( 'event still found in its month', in_array( $tzEv, array_map( static fn( $o ) => $o->post_id, $repo->query( [ 'from' => '2026-11-01', 'to' => '2026-11-30', 'paginate' => false ] )['occurrences'] ), true ) );
update_option( 'timezone_string', $oldTz );
update_option( 'gmt_offset', $oldOff );
while ( Maintenance::reindex_pending() ) {
	( new Maintenance() )->run_cron();
}
$t->check( 'a finished re-index records the zone it was built in', Maintenance::indexed_tz() === Helpers::tz()->getName() );
// Saving a settings form whose timezone did not change must not re-index everything.
update_option( 'options_default_timezone', '' );
$t->check( 'unchanged effective timezone: no re-index requested', ! Maintenance::reindex_pending() );
delete_option( 'options_default_timezone' );

// Pending work is scheduled for WP-Cron without a wp-admin visit.
wp_clear_scheduled_hook( 'skm_events_maintenance' );
delete_option( 'skm_events_maintenance_done' );
( new Maintenance() )->maybe_schedule();
$t->check( 'pending maintenance is scheduled on init (WP-Cron alone finishes it)', (bool) wp_next_scheduled( 'skm_events_maintenance' ) );
while ( (string) get_option( 'skm_events_maintenance_done' ) !== Maintenance::VERSION ) {
	( new Maintenance() )->run_cron();
}

// A free-text search is never cached: anonymous visitors cannot write a row per term.
$rows = static function () use ( $wpdb ): int {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_skm\\_ev\\_%'" );
};
$before = $rows();
$repo->query( [ 'search' => 'unique-term-' . wp_generate_password( 8, false ) ] );
$t->check( 'search queries are not cached', $rows() === $before && Cache::key( [ 'search' => 'x' ] ) === '' );

// ---------------------------------------------------- with ACF: parity checks
if ( $acf ) {
	// Repeaters are an ACF Pro feature. Under ACF Free, get_field() returns a
	// repeater's raw row count, so the pre-1.9 plugin silently ignored
	// inclusion/exclusion dates and RSVP questions there; the native layer
	// reads them regardless. Parity is only meaningful where ACF can read.
	$repeaters = (bool) acf_get_field_type( 'repeater' );
	echo 'ACF repeater support: ' . ( $repeaters ? 'yes' : 'no (ACF Free)' ) . PHP_EOL;
	$t->section( 'ACF active: native reads match ACF get_field()' );
	$norm = static function ( $v ) {
		if ( is_array( $v ) ) {
			return array_map( static fn( $x ) => is_array( $x ) ? $x : ( is_numeric( $x ) ? (int) $x : $x ), $v );
		}
		return $v;
	};
	$compare = [ 'start_at', 'all_day', 'featured', 'cost', 'timezone', 'event_status', 'recurrence_weekly_days', 'recurrence_end_date',
		'venues', 'rsvp_enabled', 'rsvp_capacity', 'rsvp_send_confirmation' ];
	if ( $repeaters ) {
		$compare = array_merge( $compare, [ 'recurrence_inclusions', 'recurrence_exclusions' ] );
	}
	foreach ( $compare as $f ) {
		$native = FieldStore::get( $ev, $f, null );
		$viaAcf = get_field( $f, $ev );
		$same   = $norm( $native ) == $norm( $viaAcf ); // phpcs:ignore -- loose: ACF returns '1'/1 for some types
		$t->check( "get_field('$f') matches", $same, 'native=' . wp_json_encode( $native ) . ' acf=' . wp_json_encode( $viaAcf ) );
	}
	if ( $repeaters ) {
		$acfQ = (array) get_field( 'rsvp_fields', $ev );
		$t->check( 'question repeater matches ACF', count( $acfQ ) === 2 && $acfQ[1]['label'] === 'Dietary' && (bool) $acfQ[0]['required'] === true );
	}
	$t->check( 'ACF reads a NATIVELY written row', get_field( 'start_at', $nv ) === '2026-11-16 09:30:00' && get_field( 'recurrence_end_date', $nv ) === '2026-12-01' );
	$visible = acf_get_field_groups( [ 'post_type' => 'skm_event' ] );
	$t->check( 'no ACF editor shown on events (no duplicate editors)', ! array_filter( $visible, static fn( $g ) => str_starts_with( (string) $g['key'], 'group_skm' ) ) );

	$t->section( 'ACF active: occurrences equal the OLD ACF-based read path' );
	// The pre-1.9 Helpers: ACF get_field(), with null/false/'' treated as missing.
	$old = static function ( string $f, int $id, $d ) {
		$v = get_field( $f, $id );
		return ( $v === null || $v === false || $v === '' ) ? $d : $v;
	};
	$window = new DateRange( new DateTimeImmutable( '2026-11-01 00:00:00', Helpers::tz() ), new DateTimeImmutable( '2026-11-30 23:59:59', Helpers::tz() ) );
	$expand = static function ( callable $read ) use ( $ev, $window ): array {
		$tz    = Helpers::tz( (string) $read( 'timezone', $ev, '' ) );
		$start = Helpers::parse( (string) $read( 'start_at', $ev, '' ), $tz );
		$end   = Helpers::parse( (string) $read( 'end_at', $ev, '' ), $tz ) ?? $start;
		$rule  = RecurrenceRule::fromReader( static fn( string $f, $d ) => $read( $f, $ev, $d ) );
		$occ   = ( new RecurrenceExpander( 12 ) )->expand( $ev, 'x', 'x', 'scheduled', $tz, $start, $end, (bool) $read( 'all_day', $ev, 0 ), $rule, $window );
		return array_map( static fn( $o ) => $o->start->format( 'c' ), $occ );
	};
	$a = $expand( $old );
	$b = $expand( static fn( string $f, int $id, $d ) => Helpers::get_field( $f, $id, $d ) );
	if ( $repeaters ) {
		$t->check( 'identical occurrence lists', $a === $b && $a !== [], wp_json_encode( [ 'old' => $a, 'native' => $b ] ) );
	} else {
		$has = static fn( array $l, string $d ) => (bool) array_filter( $l, static fn( $k ) => str_starts_with( $k, $d ) );
		$t->check( 'old ACF Free path ignored inclusion/exclusion dates (pre-existing defect)', ! $has( $a, '2026-11-10' ) && $has( $a, '2026-11-06' ) );
		$t->check( 'native path applies them', $has( $b, '2026-11-10' ) && ! $has( $b, '2026-11-06' ) );
		$t->check( 'otherwise the same dates', array_values( array_diff( $a, [ '2026-11-06T18:00:00-06:00' ] ) ) === array_values( array_diff( $b, [ '2026-11-10T18:00:00-06:00' ] ) ) );
	}
}

// --------------------------------------------------------------------- cleanup
foreach ( array_keys( $options ) as $k ) {
	delete_option( 'options_' . $k );
	delete_option( '_options_' . $k );
}
foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
$t->done();
