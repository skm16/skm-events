<?php
/**
 * Native editors (F01 items 4–5, F12, F17): the save handlers behind the event,
 * venue, organizer and series meta boxes, Events → Settings, and the category
 * colour form — driven with simulated POST data shaped exactly as the forms
 * submit it (slashed, skm_fields[...] + skm_rendered[] + nonce).
 *
 * Covers every field type including repeaters (grow, shrink, reorder, no-JS
 * remove/blank rows), validation failures keeping old values, fields not drawn
 * being left alone, legacy values preserved, nonce/capability refusal, false
 * settings, range errors, the hidden maps key, colour add/change/clear,
 * default venue/organizer applying to new events only (and only when still
 * published), relations limited to posts the user may read, and the events
 * list's columns (times in the event's own timezone) and category filter.
 *
 * Run in a disposable site, with ACF inactive and again with ACF active:
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/admin-editor-test.php
 */

require __DIR__ . '/support/wp-test.php';

use SkmEvents\Admin\Columns;
use SkmEvents\Admin\EventEditor;
use SkmEvents\Admin\FieldUi;
use SkmEvents\Admin\SettingsPage;
use SkmEvents\Admin\TermColors;
use SkmEvents\Events\EventSync;
use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;

$t   = new SkmTest\Checks();
$acf = function_exists( 'get_field' );
echo 'ACF active: ' . ( $acf ? 'yes' : 'no' ) . PHP_EOL;

wp_set_current_user( 1 );
$editor = new EventEditor();

// Every setting this test touches (value + reference row), restored at the end.
$saved_opts = [];
foreach ( array_keys( Fields::fields( 'settings' ) ) as $n ) {
	foreach ( [ 'options_' . $n, '_options_' . $n ] as $o ) {
		$saved_opts[ $o ] = get_option( $o, null );
	}
}
$made   = [];
$terms  = [];

$post = static function ( string $type, string $title, string $status = 'publish' ) use ( &$made ): int {
	$id     = (int) wp_insert_post( [ 'post_type' => $type, 'post_status' => $status, 'post_title' => $title ] );
	$made[] = $id;
	return $id;
};

/** Submit the meta box for $id; returns the flashed errors (field => message). */
$submit = static function ( int $id, array $fields, ?array $rendered = null, ?string $nonce = null ) use ( $editor ): array {
	$_POST = wp_slash( [
		'skm_fields_nonce'  => $nonce ?? wp_create_nonce( 'skm_fields_nonce_' . $id ),
		FieldUi::RENDERED   => $rendered ?? array_keys( $fields ),
		FieldUi::INPUT      => $fields,
	] );
	$editor->save( $id, get_post( $id ) );
	$_POST = [];
	return array_column( FieldUi::take( 'post_' . $id ), 'message', 'field' );
};
$render = static function ( int $id ) use ( $editor ): string {
	ob_start();
	$editor->render( get_post( $id ) );
	return (string) ob_get_clean();
};
/**
 * What a browser without JS submits for rendered form HTML: inputs outside the
 * <template>, checked boxes only, a select's selected (else first) option,
 * textarea text. Later same-name inputs win, as in PHP.
 */
$serialize = static function ( string $html ): array {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
	libxml_clear_errors();
	$pairs = [];
	foreach ( ( new DOMXPath( $doc ) )->query( '//input[@name] | //select[@name] | //textarea[@name]' ) as $el ) {
		for ( $p = $el->parentNode; $p; $p = $p->parentNode ) {
			if ( $p->nodeName === 'template' ) {
				continue 2;
			}
		}
		$value = null;
		if ( $el->nodeName === 'input' ) {
			$type = strtolower( $el->getAttribute( 'type' ) ?: 'text' );
			if ( ( $type === 'checkbox' && ! $el->hasAttribute( 'checked' ) ) || in_array( $type, [ 'button', 'submit' ], true ) ) {
				continue;
			}
			$value = $el->getAttribute( 'value' );
		} elseif ( $el->nodeName === 'textarea' ) {
			$value = str_replace( "\n", "\r\n", $el->textContent ); // browsers submit CRLF
		} else {
			foreach ( $el->getElementsByTagName( 'option' ) as $o ) {
				if ( $value === null || $o->hasAttribute( 'selected' ) ) {
					$value = $o->getAttribute( 'value' );
				}
				if ( $o->hasAttribute( 'selected' ) ) {
					break;
				}
			}
		}
		$pairs[] = rawurlencode( $el->getAttribute( 'name' ) ) . '=' . rawurlencode( (string) $value );
	}
	parse_str( implode( '&', $pairs ), $out );
	return $out;
};
/** Open the post's box and save it untouched; returns the flashed errors. */
$roundtrip = static function ( int $id ) use ( $editor, $render, $serialize ): array {
	$_POST = wp_slash( $serialize( $render( $id ) ) );
	$editor->save( $id, get_post( $id ) );
	$_POST = [];
	return array_column( FieldUi::take( 'post_' . $id ), 'message', 'field' );
};
/** Field meta (not the _skm_* query index, which EventSync owns). */
$fieldmeta = static fn( int $id ): array => array_filter( get_post_meta( $id ), static fn( $k ) => strpos( (string) $k, '_skm_' ) !== 0, ARRAY_FILTER_USE_KEY );
$get = static fn( int $id, string $name ) => FieldStore::get( $id, $name, null );
$raw = static fn( int $id, string $name ) => get_post_meta( $id, $name, true );

$v1  = $post( 'skm_event_venue', 'Test Hall' );
$v2  = $post( 'skm_event_venue', 'Test Annex' );
$o1  = $post( 'skm_event_organizer', 'Test Org' );
$s1  = $post( 'skm_event_series', 'Test Series' );
$pg  = $post( 'page', 'Test Calendar Page' );
$png = wp_upload_dir()['path'] . '/skm-admin-test.png';
wp_mkdir_p( dirname( $png ) );
file_put_contents( $png, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) );
$img    = (int) wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'Logo', 'post_status' => 'inherit' ], $png );
$made[] = $img;

// ------------------------------------------------------------------ every type
$t->section( 'Event: every field type saves in the ACF layout' );
$ev   = $post( 'skm_event', 'Editor test event', 'draft' );
$full = [
	'start_at'                   => '2026-11-02T18:00',
	'end_at'                     => '2026-11-02T20:30',
	'all_day'                    => '0',
	'timezone'                   => 'America/Chicago',
	'recurrence_enabled'         => '1',
	'recurrence_frequency'       => 'weekly',
	'recurrence_interval'        => '2',
	'recurrence_weekly_days'     => [ 'mon', 'wed' ],
	'recurrence_monthly_mode'    => 'nth_weekday',
	'recurrence_monthly_day'     => '',
	'recurrence_monthly_ordinal' => [ 'second', 'last' ],
	'recurrence_monthly_weekday' => 'tue',
	'recurrence_end_mode'        => 'on_date',
	'recurrence_end_date'        => '2026-12-31',
	'recurrence_count'           => '',
	'recurrence_inclusions'      => [ [ 'date' => '2026-11-20' ], [ 'date' => '' ], [ 'date' => '' ] ], // + 2 no-JS spare rows
	'recurrence_exclusions'      => [ [ 'date' => '2026-11-16' ] ],
	'event_status'               => 'postponed',
	'event_status_message'       => 'New date soon',
	'featured'                   => '1',
	'event_website'              => 'example.org/event',
	'cost'                       => "O'Brien \"quoted\" \\ back",
	'registration_url'           => '',
	'cta_label'                  => '',
	'custom_notes'               => "Line 1\nLine 2 <b>bold</b>",
	'venues'                     => [ (string) $v1, (string) $v2 ],
	'organizers'                 => [ (string) $o1 ],
	'series'                     => (string) $s1,
	'virtual_mode'               => 'hybrid',
	'virtual_provider'           => 'zoom',
	'public_video_url'           => 'https://youtube.com/live/x',
	'private_join_url'           => 'https://zoom.us/j/1',
	'join_url_visibility'        => 'logged_in_only',
	'dial_in_details'            => '+1 555 0100',
	'virtual_notes'              => 'Bring headphones',
	'rsvp_enabled'               => '1',
	'rsvp_scope'                 => 'occurrence',
	'rsvp_capacity'              => '25',
	'rsvp_opens_at'              => '2026-10-01T09:00',
	'rsvp_closes_at'             => '',
	'rsvp_send_confirmation'     => '0',
	'rsvp_full_message'          => 'Sorry, full',
	'rsvp_fields'                => [
		[ 'label' => 'Affiliation', 'type' => 'text', 'choices' => '', 'required' => '1' ],
		[ 'label' => 'Diet', 'type' => 'select', 'choices' => "None\nVegan", 'required' => '0' ],
	],
];
$errors = $submit( $ev, $full );
$t->check( 'no errors', $errors === [], wp_json_encode( $errors ) );
$t->check( 'datetime-local -> Y-m-d H:i:s', $raw( $ev, 'start_at' ) === '2026-11-02 18:00:00' && $get( $ev, 'end_at' ) === '2026-11-02 20:30:00' );
$t->check( "true_false off -> '0' (false)", $raw( $ev, 'all_day' ) === '0' && $get( $ev, 'all_day' ) === false );
$t->check( "true_false on -> '1'", $raw( $ev, 'featured' ) === '1' && $get( $ev, 'featured' ) === true );
$t->check( 'select', $get( $ev, 'timezone' ) === 'America/Chicago' && $get( $ev, 'event_status' ) === 'postponed' );
$t->check( 'number', $raw( $ev, 'recurrence_interval' ) === '2' && $raw( $ev, 'rsvp_capacity' ) === '25' );
$t->check( 'checkbox lists', $get( $ev, 'recurrence_weekly_days' ) === [ 'mon', 'wed' ] && $get( $ev, 'recurrence_monthly_ordinal' ) === [ 'second', 'last' ] );
$t->check( 'date stored Ymd (ACF layout)', $raw( $ev, 'recurrence_end_date' ) === '20261231' && $get( $ev, 'recurrence_end_date' ) === '2026-12-31' );
$t->check( 'repeater: blank no-JS rows dropped, count + rows + refs', $raw( $ev, 'recurrence_inclusions' ) === '1' && $raw( $ev, 'recurrence_inclusions_0_date' ) === '20261120' && $raw( $ev, '_recurrence_inclusions_0_date' ) === 'field_skm_rec_inc_date' && $raw( $ev, '_recurrence_inclusions' ) === 'field_skm_rec_inclusions' );
$t->check( 'exclusions', $get( $ev, 'recurrence_exclusions' ) === [ [ 'date' => '2026-11-16' ] ] );
$t->check( 'url sanitized', $get( $ev, 'event_website' ) === 'http://example.org/event' );
$t->check( 'text keeps quotes and backslashes (slashing round-trip)', $get( $ev, 'cost' ) === "O'Brien \"quoted\" \\ back", var_export( $get( $ev, 'cost' ), true ) );
$t->check( 'blank text stored as present empty', metadata_exists( 'post', $ev, 'cta_label' ) && $get( $ev, 'cta_label' ) === '' );
$t->check( 'HTML notes textarea keeps links/formatting for staff (unfiltered_html)', $get( $ev, 'custom_notes' ) === "Line 1\nLine 2 <b>bold</b>", (string) $get( $ev, 'custom_notes' ) );
$submit( $ev, [ 'rsvp_full_message' => "Sorry, <b>full</b>\nTry later" ] );
$t->check( 'plain textarea (shown as text) still sanitized: tags stripped, newline kept', $get( $ev, 'rsvp_full_message' ) === "Sorry, full\nTry later" );
$t->check( 'multi relations', $get( $ev, 'venues' ) === [ $v1, $v2 ] && $get( $ev, 'organizers' ) === [ $o1 ] && $raw( $ev, 'venues' ) === [ (string) $v1, (string) $v2 ] );
$t->check( 'single relation', $get( $ev, 'series' ) === $s1 && $raw( $ev, 'series' ) === (string) $s1 );
$t->check( 'virtual fields', $get( $ev, 'virtual_mode' ) === 'hybrid' && $get( $ev, 'private_join_url' ) === 'https://zoom.us/j/1' && $get( $ev, 'virtual_notes' ) === 'Bring headphones' );
$t->check( 'RSVP settings', $get( $ev, 'rsvp_enabled' ) === true && $get( $ev, 'rsvp_scope' ) === 'occurrence' && $get( $ev, 'rsvp_send_confirmation' ) === false && $get( $ev, 'rsvp_opens_at' ) === '2026-10-01 09:00:00' && $get( $ev, 'rsvp_closes_at' ) === null );
$q = $get( $ev, 'rsvp_fields' );
$t->check( 'question repeater', is_array( $q ) && count( $q ) === 2 && $q[0]['label'] === 'Affiliation' && $q[0]['required'] === true && $q[1]['choices'] === "None\nVegan" && $q[1]['required'] === false && $raw( $ev, 'rsvp_fields_1_type' ) === 'select' );
EventSync::flush();
$t->check( 'EventSync indexed the native write (start ts, venue rows)', (int) get_post_meta( $ev, '_skm_start_ts', true ) === ( new DateTimeImmutable( '2026-11-02 18:00:00', new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp() && array_map( 'intval', get_post_meta( $ev, '_skm_venue_id', false ) ) === [ $v1, $v2 ] );
if ( $acf ) {
	$t->check( 'ACF get_field() reads the same values', get_field( 'start_at', $ev ) === '2026-11-02 18:00:00' && get_field( 'recurrence_weekly_days', $ev ) === [ 'mon', 'wed' ] && (bool) get_field( 'rsvp_send_confirmation', $ev ) === false && get_field( 'venues', $ev ) === [ $v1, $v2 ] );
	// ACF Free has no repeater type (get_field() returns the row count there).
	if ( function_exists( 'acf_get_field_type' ) && acf_get_field_type( 'repeater' ) ) {
		$acf_q = get_field( 'rsvp_fields', $ev );
		$t->check( 'ACF Pro reads the repeater rows', is_array( $acf_q ) && $acf_q[1]['choices'] === "None\nVegan" && get_field( 'recurrence_inclusions', $ev ) === [ [ 'date' => '2026-11-20' ] ], wp_json_encode( [ $acf_q, get_field( 'recurrence_inclusions', $ev ) ] ) );
	}
}

// ------------------------------------------------------------------ repeaters
$t->section( 'Repeaters: grow, reorder, shrink, no-JS remove' );
$dates = static fn( array $d ) => array_map( static fn( $x ) => [ 'date' => $x ], $d );
$submit( $ev, [ 'recurrence_inclusions' => $dates( [ '2026-11-20', '2026-11-27', '2026-12-04' ] ) ] );
$t->check( 'grow to 3', $get( $ev, 'recurrence_inclusions' ) === $dates( [ '2026-11-20', '2026-11-27', '2026-12-04' ] ) );
$submit( $ev, [ 'recurrence_inclusions' => [ 2 => [ 'date' => '2026-12-04' ], 0 => [ 'date' => '2026-11-20' ], 1 => [ 'date' => '2026-11-27' ] ] ] );
$t->check( 'reorder follows submitted order', $get( $ev, 'recurrence_inclusions' ) === $dates( [ '2026-12-04', '2026-11-20', '2026-11-27' ] ) );
$submit( $ev, [ 'recurrence_inclusions' => [ [ 'date' => '2026-12-04', '_remove' => '1' ], [ 'date' => '2026-11-20' ], [ 'date' => '2026-11-27', '_remove' => '1' ] ] ] );
$t->check( 'no-JS Remove checkbox drops rows; shrink deletes stale rows', $get( $ev, 'recurrence_inclusions' ) === $dates( [ '2026-11-20' ] ) && ! metadata_exists( 'post', $ev, 'recurrence_inclusions_1_date' ) && ! metadata_exists( 'post', $ev, '_recurrence_inclusions_2_date' ) );
$submit( $ev, [ 'rsvp_fields' => [ 1 => $full['rsvp_fields'][1], 0 => $full['rsvp_fields'][0] ] ] );
$q = $get( $ev, 'rsvp_fields' );
$t->check( 'question rows reorder with their sub-values', $q[0]['label'] === 'Diet' && $q[0]['required'] === false && $q[1]['label'] === 'Affiliation' && $q[1]['required'] === true );
$submit( $ev, [ 'recurrence_exclusions' => [] ] );
$t->check( 'emptied repeater -> 0 rows', $raw( $ev, 'recurrence_exclusions' ) === '0' && $get( $ev, 'recurrence_exclusions' ) === [] );

// ----------------------------------------------------------------- validation
$t->section( 'Validation: invalid fields keep their old value; the rest save' );
$errors = $submit( $ev, [ 'end_at' => '2026-11-02T17:00', 'cost' => 'Free' ] );
$t->check( 'end before start refused', isset( $errors['end_at'] ) && $get( $ev, 'end_at' ) === '2026-11-02 20:30:00' );
$t->check( '...while a valid field in the same save is written', $get( $ev, 'cost' ) === 'Free' );
$errors = $submit( $ev, [ 'start_at' => '' ] );
$t->check( 'event needs a start', isset( $errors['start_at'] ) && $get( $ev, 'start_at' ) === '2026-11-02 18:00:00' );
$errors = $submit( $ev, [ 'start_at' => 'tomorrow' ] );
$t->check( 'malformed date-time refused', isset( $errors['start_at'] ) && $get( $ev, 'start_at' ) === '2026-11-02 18:00:00' );
$errors = $submit( $ev, [ 'recurrence_end_date' => '2026-02-30' ] );
$t->check( 'impossible date refused', isset( $errors['recurrence_end_date'] ) && $get( $ev, 'recurrence_end_date' ) === '2026-12-31' );
$errors = $submit( $ev, [ 'recurrence_end_date' => '2026-10-01' ] );
$t->check( 'recurrence end date before start refused', isset( $errors['recurrence_end_date'] ) && $get( $ev, 'recurrence_end_date' ) === '2026-12-31' );
$errors = $submit( $ev, [ 'recurrence_interval' => '0', 'recurrence_count' => '0' ] );
$t->check( 'interval >= 1 and count >= 1', isset( $errors['recurrence_interval'], $errors['recurrence_count'] ) && $raw( $ev, 'recurrence_interval' ) === '2' );
$errors = $submit( $ev, [ 'rsvp_capacity' => '-1' ] );
$t->check( 'capacity below min refused', isset( $errors['rsvp_capacity'] ) && $raw( $ev, 'rsvp_capacity' ) === '25' );
$errors = $submit( $ev, [ 'rsvp_capacity' => '2.5' ] );
$t->check( 'non-whole number refused', isset( $errors['rsvp_capacity'] ) );
$errors = $submit( $ev, [ 'event_status' => 'bogus' ] );
$t->check( 'unknown select choice refused', isset( $errors['event_status'] ) && $get( $ev, 'event_status' ) === 'postponed' );
$errors = $submit( $ev, [ 'venues' => [ (string) $v1, (string) $o1 ] ] );
$t->check( 'relation to the wrong post type refused', isset( $errors['venues'] ) && $get( $ev, 'venues' ) === [ $v1, $v2 ] );
$errors = $submit( $ev, [ 'rsvp_fields' => [ [ 'label' => '', 'type' => 'select', 'choices' => "A\nB", 'required' => '1' ] ] ] );
$t->check( 'question without a label: whole repeater kept', isset( $errors['rsvp_fields'] ) && count( (array) $get( $ev, 'rsvp_fields' ) ) === 2 && strpos( $errors['rsvp_fields'], 'row 1' ) !== false );
$errors = $submit( $ev, [ 'all_day' => '1', 'end_at' => '2026-11-02T09:00' ] );
$t->check( 'all-day: earlier clock time on the same day is fine', $errors === [] && $get( $ev, 'end_at' ) === '2026-11-02 09:00:00', wp_json_encode( $errors ) );
$submit( $ev, [ 'all_day' => '0', 'end_at' => '2026-11-02T20:30' ] );
$t->check( 'errors are flashed only until shown', FieldUi::take( 'post_' . $ev ) === [] );

// ------------------------------------------------------------- not rendered
$t->section( 'Fields the form did not draw are untouched' );
$before = get_post_meta( $ev );
$submit( $ev, [ 'cost' => '$5', 'featured' => '0', 'venues' => [] ], [ 'cost' ] );
$after = get_post_meta( $ev );
unset( $before['cost'], $after['cost'] );
$t->check( 'only the drawn field changed', $get( $ev, 'cost' ) === '$5' && $before === $after );
$t->check( 'posted-but-not-drawn values ignored', $get( $ev, 'featured' ) === true && $get( $ev, 'venues' ) === [ $v1, $v2 ] );

// -------------------------------------------------------------------- legacy
$t->section( 'Legacy stored values are preserved unless the editor changes them' );
update_post_meta( $ev, 'timezone', 'UTC+8' );
$html = $render( $ev );
$t->check( 'legacy select shown as (current value)', strpos( $html, '<option value="UTC+8" selected>UTC+8 (current value)</option>' ) !== false );
$errors = $submit( $ev, [ 'timezone' => 'UTC+8' ] );
$t->check( 'unchanged legacy select kept, no error', $errors === [] && $raw( $ev, 'timezone' ) === 'UTC+8' );
$errors = $submit( $ev, [ 'timezone' => 'UTC+9' ] );
$t->check( 'a new unknown value is still refused', isset( $errors['timezone'] ) && $raw( $ev, 'timezone' ) === 'UTC+8' );
$submit( $ev, [ 'timezone' => 'Europe/Paris' ] );
$t->check( 'picking another value replaces it', $raw( $ev, 'timezone' ) === 'Europe/Paris' );
update_post_meta( $ev, 'recurrence_weekly_days', [ 'mon', 'MO' ] );
$errors = $submit( $ev, [ 'recurrence_weekly_days' => [ 'mon', 'MO', 'fri' ] ] );
$t->check( 'legacy checkbox item kept alongside a new one', $errors === [] && $get( $ev, 'recurrence_weekly_days' ) === [ 'mon', 'MO', 'fri' ] );
update_post_meta( $ev, 'recurrence_count', 'lots' );
$t->check( 'unreadable number shown raw with a note', strpos( $render( $ev ), 'value="lots"' ) !== false && strpos( $render( $ev ), 'skm-f-recurrence_count-note' ) !== false );
$errors = $submit( $ev, [ 'recurrence_count' => 'lots' ] );
$t->check( 'unreadable number left as is', $errors === [] && $raw( $ev, 'recurrence_count' ) === 'lots' );
$submit( $ev, [ 'recurrence_count' => '' ] );
update_post_meta( $v2, 'lat', '40,7128' ); // an import's decimal comma, read back as stored
$vhtml = $render( $v2 );
$t->check( 'non-numeric stored number shown raw (not blanked by a number input)', strpos( $vhtml, 'type="text" class="regular-text" id="skm-f-lat" name="skm_fields[lat]" value="40,7128"' ) !== false && strpos( $vhtml, 'skm-f-lat-note' ) !== false );
$errors = $submit( $v2, [ 'lat' => '40,7128', 'city' => 'Annex City' ] );
$t->check( '...and kept on save while other fields save', $errors === [] && $raw( $v2, 'lat' ) === '40,7128' && $get( $v2, 'city' ) === 'Annex City' );
update_post_meta( $ev, 'venues', [ (string) $v1, '999999' ] );
$t->check( 'deleted venue still listed', strpos( $render( $ev ), '#999999 (no longer exists)' ) !== false );
$errors = $submit( $ev, [ 'venues' => [ (string) $v1, '999999' ] ] );
$t->check( 'relation to a deleted post kept when unchanged', $errors === [] && $raw( $ev, 'venues' ) === [ (string) $v1, '999999' ] );
$errors = $submit( $ev, [ 'venues' => [ (string) $v1, '888888' ] ] );
$t->check( '...but a new missing id is refused', isset( $errors['venues'] ) );
$submit( $ev, [ 'venues' => [ (string) $v1, (string) $v2 ] ] );

// ----------------------------------------------------------------- round trip
$t->section( 'Opening and saving an event untouched changes no stored value' );
$rt     = $post( 'skm_event', 'Round trip' );
$legacy = [
	'start_at'                      => '2026-11-02 18:00:00',
	'end_at'                        => '2026-11-02 20:00:00',
	'timezone'                      => 'UTC+8',
	'custom_notes'                  => 'Parking: see <a href="https://example.org/map">the map</a>. <strong>Fish & chips</strong>',
	'dial_in_details'               => "Call <a href=\"tel:+15550100\">+1 555 0100</a>\nPIN 1234",
	'private_join_url'              => 'zoommtg://zoom.us/join?confno=123456789&pwd=abc',
	'public_video_url'              => 'msteams:/l/meetup-join/19%3ameeting',
	'cost'                          => '$25 <em>members free</em> (50%AB off)',
	'rsvp_enabled'                  => '1',
	'rsvp_capacity'                 => '-1',
	'recurrence_enabled'            => '1',
	'recurrence_frequency'          => 'weekly',
	'recurrence_exclusions'         => '2',
	'recurrence_exclusions_0_date'  => '20261027',
	'recurrence_exclusions_1_date'  => '20261340',
	'rsvp_fields'                   => '2',
	'rsvp_fields_0_label'           => 'Company',
	'rsvp_fields_0_type'            => 'dropdown_legacy',
	'rsvp_fields_0_choices'         => '',
	'rsvp_fields_0_required'        => '1',
	'rsvp_fields_1_label'           => 'Name <i>(full)</i>',
	'rsvp_fields_1_type'            => 'text',
	'rsvp_fields_1_choices'         => '',
	'rsvp_fields_1_required'        => '0',
];
foreach ( $legacy as $k => $v ) {
	update_post_meta( $rt, $k, wp_slash( $v ) );
}
$html = $render( $rt );
$t->check( 'unreadable repeater sub-date shown raw with a note', strpos( $html, 'name="skm_fields[recurrence_exclusions][1][date]" value="20261340"' ) !== false && strpos( $html, 'skm-f-recurrence_exclusions-1-date-note' ) !== false );
$t->check( 'out-of-range stored number shown raw, without the min the browser would enforce', strpos( $html, 'type="text" class="regular-text" id="skm-f-rsvp_capacity" name="skm_fields[rsvp_capacity]" value="-1"' ) !== false );
$t->check( 'no-JS remove checkbox names its row', strpos( $html, 'name="skm_fields[rsvp_fields][1][_remove]" value="1"> Remove row 2</label>' ) !== false );
$before = $fieldmeta( $rt );
$errors = $roundtrip( $rt );
$after  = $fieldmeta( $rt );
$t->check( 'no errors on an untouched save (legacy question type, impossible date, -1 capacity)', $errors === [], wp_json_encode( $errors ) );
$changed = [];
foreach ( $before as $k => $v ) {
	if ( ( $after[ $k ] ?? null ) !== $v ) {
		$changed[ $k ] = [ $v, $after[ $k ] ?? null ];
	}
}
$t->check( 'every stored value is exactly as before (HTML notes, app links, tags in text, sub-values)', $changed === [], wp_json_encode( $changed ) );
$errors = $roundtrip( $rt );
$t->check( '...and stays so on a second save', $errors === [] && $fieldmeta( $rt ) === $after );

$t->section( 'Repeaters with a legacy sub-value can still be edited' );
$q_legacy = [ 'label' => 'Company', 'type' => 'dropdown_legacy', 'choices' => '', 'required' => '1' ];
$q_name   = [ 'label' => 'Name <i>(full)</i>', 'type' => 'text', 'choices' => '', 'required' => '0' ];
$errors   = $submit( $rt, [ 'rsvp_fields' => [ $q_name, $q_legacy, [ 'label' => 'Email', 'type' => 'email', 'choices' => '', 'required' => '1' ] ] ] );
$t->check( 'question added and rows reordered beside a legacy type', $errors === [] && $raw( $rt, 'rsvp_fields' ) === '3' && $raw( $rt, 'rsvp_fields_1_type' ) === 'dropdown_legacy' && $raw( $rt, 'rsvp_fields_0_label' ) === 'Name <i>(full)</i>' && $raw( $rt, 'rsvp_fields_2_type' ) === 'email', wp_json_encode( $errors ) );
$errors = $submit( $rt, [ 'rsvp_fields' => [ $q_name, [ 'label' => 'Other', 'type' => 'bogus', 'choices' => '', 'required' => '0' ] ] ] );
$t->check( 'a NEW unknown sub-value is still refused (whole repeater kept)', isset( $errors['rsvp_fields'] ) && $raw( $rt, 'rsvp_fields' ) === '3' );
$errors = $submit( $rt, [ 'rsvp_fields' => [ [ 'label' => 'Name <i>(changed)</i>', 'type' => 'text', 'choices' => '', 'required' => '0' ] ] ] );
$t->check( 'an edited sub-value is cleaned as usual', $errors === [] && $raw( $rt, 'rsvp_fields_0_label' ) === 'Name (changed)' && $raw( $rt, 'rsvp_fields' ) === '1' );

$t->section( 'Changed values: URLs, HTML notes' );
$errors = $submit( $rt, [ 'private_join_url' => 'zoommtg://zoom.us/join?confno=1' ] );
$t->check( 'a new address esc_url_raw() refuses is reported, not saved blank', isset( $errors['private_join_url'] ) && strpos( $errors['private_join_url'], 'not a valid web address' ) !== false && $raw( $rt, 'private_join_url' ) === $legacy['private_join_url'] );
$errors = $submit( $rt, [ 'private_join_url' => 'https://zoom.us/j/2?pwd=a%20b' ] );
$t->check( 'a valid address is saved (percent-encoding kept)', $errors === [] && $raw( $rt, 'private_join_url' ) === 'https://zoom.us/j/2?pwd=a%20b' );
$author = (int) wp_insert_user( [ 'user_login' => 'skm_author_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'author' ] );
wp_set_current_user( $author );
$own    = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'draft', 'post_title' => 'Author event', 'post_author' => $author ] );
$made[] = $own;
$errors = $submit( $own, [ 'start_at' => '2026-12-01T10:00', 'custom_notes' => 'See <a href="https://x.org/">x</a><script>alert(1)</script>' ] );
wp_set_current_user( 1 );
$t->check( 'without unfiltered_html, HTML notes go through wp_kses_post (link kept, script dropped)', $errors === [] && $get( $own, 'custom_notes' ) === 'See <a href="https://x.org/">x</a>alert(1)', (string) $get( $own, 'custom_notes' ) );

$t->section( 'Cross-field rules keep the dates consistent' );
$cx = $post( 'skm_event', 'Cross check' );
$submit( $cx, [ 'start_at' => '2026-11-02T18:00', 'end_at' => '2026-11-02T20:00' ] );
$errors = $submit( $cx, [ 'start_at' => '2026-11-05T18:00', 'end_at' => '2026-11-02T20:00', 'cost' => 'Moved' ] );
$t->check( 'start moved past the end: neither saved, error on End, other fields saved', isset( $errors['end_at'] ) && $raw( $cx, 'start_at' ) === '2026-11-02 18:00:00' && $raw( $cx, 'end_at' ) === '2026-11-02 20:00:00' && $get( $cx, 'cost' ) === 'Moved', wp_json_encode( $errors ) );
$errors = $submit( $cx, [ 'start_at' => '2026-11-05T18:00', 'end_at' => '2026-11-05T20:00' ] );
$t->check( 'start and end moved together: saved', $errors === [] && $raw( $cx, 'start_at' ) === '2026-11-05 18:00:00' && $raw( $cx, 'end_at' ) === '2026-11-05 20:00:00' );
$submit( $cx, [ 'recurrence_enabled' => '1', 'recurrence_frequency' => 'weekly', 'recurrence_weekly_days' => [ 'thu' ], 'recurrence_end_mode' => 'on_date', 'recurrence_end_date' => '2026-12-31' ] );
$errors = $submit( $cx, [ 'start_at' => '2027-01-04T18:00', 'end_at' => '2027-01-04T20:00', 'recurrence_end_date' => '2026-12-31' ] );
$t->check( 'series postponed past its end date: dates unchanged, error on the end date', isset( $errors['recurrence_end_date'] ) && $raw( $cx, 'start_at' ) === '2026-11-05 18:00:00' && $raw( $cx, 'end_at' ) === '2026-11-05 20:00:00' && $raw( $cx, 'recurrence_end_date' ) === '20261231', wp_json_encode( $errors ) );
$errors = $submit( $cx, [ 'start_at' => '2027-01-04T18:00', 'end_at' => '2027-01-04T20:00', 'recurrence_end_date' => '2027-03-31' ] );
$t->check( '...and saved when the end date moves with it', $errors === [] && $raw( $cx, 'start_at' ) === '2027-01-04 18:00:00' && $raw( $cx, 'recurrence_end_date' ) === '20270331' );

// ------------------------------------------------------------------- refusal
$t->section( 'Only this form, by someone allowed to edit, saves fields' );
$snapshot = get_post_meta( $ev );
$submit( $ev, [ 'cost' => 'HACKED' ], null, 'bad-nonce' );
$t->check( 'bad nonce: nothing written', get_post_meta( $ev ) === $snapshot );
$submit( $ev, [ 'cost' => 'HACKED' ], null, wp_create_nonce( 'skm_fields_nonce_' . $v1 ) );
$t->check( "another post's nonce: nothing written", get_post_meta( $ev ) === $snapshot );
$tick   = wp_nonce_tick( 'skm_fields_nonce_' . $ev ) - 2; // a box opened a day ago
$stale  = substr( wp_hash( $tick . '|skm_fields_nonce_' . $ev . '|' . get_current_user_id() . '|' . wp_get_session_token(), 'nonce' ), -12, 10 );
$errors = $submit( $ev, [ 'cost' => 'LATE' ], null, $stale );
$t->check( 'expired nonce: nothing written, and the editor is told', get_post_meta( $ev ) === $snapshot && isset( $errors[''] ) && strpos( $errors[''], 'expired' ) !== false );
$beat = $editor->heartbeat( [], [ 'skm_events_nonces' => (string) $ev ] );
$t->check( 'heartbeat hands out fresh box and notice nonces', isset( $beat['skm_events_nonces']['fields'] ) && wp_verify_nonce( $beat['skm_events_nonces']['fields'], 'skm_fields_nonce_' . $ev ) === 1 && wp_verify_nonce( $beat['skm_events_nonces']['notices'], 'skm_events_editor_notices' ) === 1 );
$_POST = wp_slash( [ FieldUi::RENDERED => [ 'cost' ], FieldUi::INPUT => [ 'cost' => 'HACKED' ] ] ); // Quick Edit / REST / import shape: no nonce
wp_update_post( [ 'ID' => $ev, 'post_title' => 'Editor test event (renamed)' ] );
$_POST = [];
$t->check( 'a post save without the nonce (Quick Edit, REST, import) leaves fields alone', $get( $ev, 'cost' ) === '$5' );
$sub = (int) wp_insert_user( [ 'user_login' => 'skm_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
wp_set_current_user( $sub );
$submit( $ev, [ 'cost' => 'HACKED' ] ); // a valid nonce for this user
$beat = $editor->heartbeat( [], [ 'skm_events_nonces' => (string) $ev ] );
wp_set_current_user( 1 );
$t->check( 'no edit_post capability: nothing written', $get( $ev, 'cost' ) === '$5' );
$t->check( '...and no nonces from the heartbeat', ! isset( $beat['skm_events_nonces'] ) );
$_POST = wp_slash( [ 'skm_fields_nonce' => wp_create_nonce( 'skm_fields_nonce_' . $ev ), FieldUi::RENDERED => [ 'cost' ], FieldUi::INPUT => [ 'cost' => 'REV' ] ] );
$rev = wp_save_post_revision( $ev );
$editor->save( $ev, get_post( (int) $rev ) ?: new WP_Post( (object) [ 'post_type' => 'revision' ] ) );
$_POST = [];
$t->check( 'revisions ignored', $get( $ev, 'cost' ) === '$5' );

// ------------------------------------------------- venue / organizer / series
$t->section( 'Venue, organizer and series fields' );
$errors = $submit( $v1, [
	'address_1' => '1 Main St', 'address_2' => 'Suite 2', 'city' => 'Springfield', 'state' => 'IL', 'postal_code' => '62701', 'country' => 'USA',
	'lat' => '40.7128', 'lng' => '-74.0060', 'phone' => '555-0100', 'email' => 'hall@example.org', 'website' => 'https://hall.example.org',
	'accessibility_notes' => 'Step-free entrance', 'parking_notes' => 'Lot B',
] );
$t->check( 'venue saves every field', $errors === [] && $get( $v1, 'city' ) === 'Springfield' && $get( $v1, 'lat' ) === '40.7128' && $get( $v1, 'lng' ) === '-74.0060' && $get( $v1, 'email' ) === 'hall@example.org' && $get( $v1, 'parking_notes' ) === 'Lot B', wp_json_encode( $errors ) );
$errors = $submit( $v1, [ 'lat' => '95', 'email' => 'not-an-email' ] );
$t->check( 'venue: latitude range and email validated', isset( $errors['lat'], $errors['email'] ) && $get( $v1, 'lat' ) === '40.7128' && $get( $v1, 'email' ) === 'hall@example.org' );
$errors = $submit( $o1, [ 'contact_name' => 'Pat', 'email' => 'pat@example.org', 'phone' => '555', 'website' => 'https://org.example', 'logo' => (string) $img, 'description' => '<p>Hi <strong>there</strong><script>alert(1)</script></p>' ] );
$logo = $get( $o1, 'logo' );
$t->check( 'organizer saves, logo stored as attachment ID', $errors === [] && $raw( $o1, 'logo' ) === (string) $img && is_array( $logo ) && (int) $logo['ID'] === $img, wp_json_encode( $errors ) );
$t->check( 'wysiwyg kept safe HTML, dropped script', $get( $o1, 'description' ) === '<p>Hi <strong>there</strong>alert(1)</p>', (string) $get( $o1, 'description' ) );
$errors = $submit( $o1, [ 'logo' => (string) $v1 ] );
$t->check( 'logo must be an image attachment', isset( $errors['logo'] ) && $raw( $o1, 'logo' ) === (string) $img );
$submit( $o1, [ 'logo' => '' ] );
$t->check( 'logo removed', $get( $o1, 'logo' ) === null );
$submit( $o1, [ 'logo' => (string) $img ] );
$errors = $submit( $s1, [ 'series_description' => '<p>Weekly talks</p>', 'series_status' => 'completed', 'series_date_summary' => 'Tuesdays, Sept–Dec', 'series_organizer' => (string) $o1, 'series_venue' => (string) $v2 ] );
$t->check( 'series saves every field', $errors === [] && $get( $s1, 'series_status' ) === 'completed' && $get( $s1, 'series_organizer' ) === $o1 && $get( $s1, 'series_venue' ) === $v2 && $get( $s1, 'series_date_summary' ) === 'Tuesdays, Sept–Dec' );
$submit( $s1, [ 'series_venue' => '' ] );
$t->check( 'single relation cleared', $get( $s1, 'series_venue' ) === null );
if ( $acf ) {
	$acf_logo = get_field( 'logo', $o1 );
	$t->check( 'ACF reads venue/organizer/series values', get_field( 'city', $v1 ) === 'Springfield' && is_array( $acf_logo ) && (int) $acf_logo['ID'] === $img && get_field( 'series_status', $s1 ) === 'completed' );
}

// --------------------------------------------------------------------- render
$t->section( 'Controls generated per field type' );
$html = $render( $ev );
foreach ( [
	'datetime-local'          => 'type="datetime-local" id="skm-f-start_at" name="skm_fields[start_at]" value="2026-11-02T18:00"',
	'date'                    => 'type="date" id="skm-f-recurrence_end_date"',
	'true_false hidden 0'     => '<input type="hidden" name="skm_fields[all_day]" value="0"><input type="checkbox" id="skm-f-all_day" name="skm_fields[all_day]" value="1">',
	'number min'              => 'type="number" class="small-text" id="skm-f-recurrence_interval" name="skm_fields[recurrence_interval]" value="2" min="1"',
	'url'                     => 'type="url"',
	'textarea'                => '<textarea class="large-text" id="skm-f-custom_notes"',
	'checkbox list'           => 'name="skm_fields[recurrence_weekly_days][]" value="mon" checked',
	'multi relation'          => 'name="skm_fields[venues][]" value="' . $v1 . '" checked',
	'single relation select'  => '<option value="' . $s1 . '" selected',
	'repeater template'       => 'name="skm_fields[recurrence_inclusions][__i__][date]"',
	'no-JS spare row'         => 'data-blank',
	'no-JS remove checkbox'   => 'name="skm_fields[rsvp_fields][0][_remove]"',
	'sub-field true_false'    => 'name="skm_fields[rsvp_fields][0][required]" value="0"',
	'required marked'         => 'aria-required="true"',
	'instructions linked'     => 'aria-describedby="skm-f-end_at-desc"',
	'conditional logic'       => 'data-conditions=',
	'tabs from definitions'   => '<h3 class="skm-section__title">Virtual / Hybrid</h3>',
	'nonce'                   => 'name="skm_fields_nonce"',
	'rendered marker'         => '<input type="hidden" name="skm_rendered[]" value="virtual_notes">',
] as $label => $needle ) {
	$t->check( $label, strpos( $html, $needle ) !== false, $needle );
}
$html = $render( $o1 );
$t->check( 'image picker with stored ID', strpos( $html, 'class="skm-image__id" name="skm_fields[logo]" value="' . $img . '"' ) !== false );
$t->check( 'wysiwyg editor named into skm_fields', strpos( $html, 'name="skm_fields[description]"' ) !== false );

// ------------------------------------------------------------------- defaults
$t->section( 'Default venue / organizer: new events only' );
update_option( 'options_default_venue', (string) $v2 );
update_option( 'options_default_organizer', (string) $o1 );
$new  = $post( 'skm_event', 'Auto draft', 'auto-draft' );
$html = $render( $new );
$t->check( 'new event: default venue pre-selected', strpos( $html, 'name="skm_fields[venues][]" value="' . $v2 . '" checked' ) !== false );
$t->check( 'new event: default organizer pre-selected', strpos( $html, 'name="skm_fields[organizers][]" value="' . $o1 . '" checked' ) !== false );
$old  = $post( 'skm_event', 'Existing without venue' );
$html = $render( $old );
$t->check( 'existing event: nothing pre-selected', strpos( $html, 'value="' . $v2 . '" checked' ) === false && strpos( $html, 'value="' . $o1 . '" checked' ) === false );
$t->check( 'existing events not modified by the setting', ! metadata_exists( 'post', $old, 'venues' ) && $get( $ev, 'venues' ) === [ $v1, $v2 ] );
$rest = $post( 'skm_event', 'Created without the box' );
$t->check( 'event created without the box (REST/import) gets nothing implicit', ! metadata_exists( 'post', $rest, 'venues' ) && ! metadata_exists( 'post', $rest, 'organizers' ) );
$submit( $new, [ 'start_at' => '2026-12-01T10:00', 'venues' => [], 'organizers' => [ (string) $o1 ] ] );
$t->check( 'explicit empty selection saves empty', $raw( $new, 'venues' ) === [] && metadata_exists( 'post', $new, 'venues' ) && $get( $new, 'organizers' ) === [ $o1 ] );
$gone = $post( 'skm_event_venue', 'Trashed default venue' );
wp_trash_post( $gone );
update_option( 'options_default_venue', (string) $gone );
$html = $render( $post( 'skm_event', 'Auto draft 2', 'auto-draft' ) );
$t->check( 'a trashed default venue is not pre-selected on a new event', strpos( $html, 'value="' . $gone . '" checked' ) === false && strpos( $html, 'name="skm_fields[organizers][]" value="' . $o1 . '" checked' ) !== false );
ob_start();
( new SettingsPage() )->render();
$html = (string) ob_get_clean();
$t->check( '...and the settings screen marks it as unavailable', preg_match( '/id="skm-f-default_venue-err">[^<]*not published/', $html ) === 1 && strpos( $html, 'skm-f-default_organizer-err' ) === false );
update_option( 'options_default_venue', (string) $v2 );

// ------------------------------------------------------------------- settings
$t->section( 'Settings screen' );
update_option( 'options_google_maps_api_key', 'KEEP-ME' );
ob_start();
( new SettingsPage() )->render();
$html = (string) ob_get_clean();
$t->check( 'hidden maps key never rendered', strpos( $html, 'google_maps_api_key' ) === false && strpos( $html, 'KEEP-ME' ) === false );
$t->check( 'archive page offered', strpos( $html, 'name="skm_fields[events_archive_page]"' ) !== false && strpos( $html, '>Test Calendar Page<' ) !== false );
$t->check( 'instructions shown', strpos( $html, '0 turns the calendar cache off.' ) !== false );
$settings = [
	'default_timezone'      => 'Europe/London',
	'default_venue'         => (string) $v1,
	'default_organizer'     => (string) $o1,
	'default_cta_label'     => 'Register',
	'events_per_page'       => '20',
	'cache_ttl'             => '0',
	'recurrence_max_months' => '6',
	'show_past_events'      => '1',
	'expose_rest_routes'    => '0',
	'events_archive_page'   => (string) $pg,
	'use_tec_urls'          => '0',
	'google_maps_api_key'   => 'OVERWRITTEN', // posted but never drawn
];
$request = [ FieldUi::RENDERED => array_keys( $settings ), FieldUi::INPUT => $settings ];
$errors  = SettingsPage::save( $request );
$t->check( 'all settings saved', $errors === [], wp_json_encode( $errors ) );
$t->check( "switch OFF stored '0' and reads false", get_option( 'options_expose_rest_routes' ) === '0' && FieldStore::get_option( 'expose_rest_routes', true ) === false && FieldStore::get_option( 'use_tec_urls', true ) === false );
$t->check( 'switch ON reads true', FieldStore::get_option( 'show_past_events', false ) === true );
$t->check( 'cache_ttl 0 stored', get_option( 'options_cache_ttl' ) === '0' );
$t->check( 'values re-read', FieldStore::get_option( 'default_timezone' ) === 'Europe/London' && FieldStore::get_option( 'default_venue' ) === $v1 && FieldStore::get_option( 'events_archive_page' ) === $pg && FieldStore::get_option( 'events_per_page' ) === '20' );
$t->check( 'hidden maps key preserved even when posted', get_option( 'options_google_maps_api_key' ) === 'KEEP-ME' );
SettingsPage::save( $request );
$t->check( 'saving again: OFF stays OFF', FieldStore::get_option( 'expose_rest_routes', true ) === false );
$errors = SettingsPage::save( [ FieldUi::RENDERED => [ 'events_per_page', 'recurrence_max_months', 'cache_ttl', 'default_cta_label' ], FieldUi::INPUT => [ 'events_per_page' => '101', 'recurrence_max_months' => '0', 'cache_ttl' => 'abc', 'default_cta_label' => '' ] ] );
$t->check( 'out-of-range numbers refused, old kept', isset( $errors['events_per_page'], $errors['recurrence_max_months'], $errors['cache_ttl'] ) && get_option( 'options_events_per_page' ) === '20' && get_option( 'options_recurrence_max_months' ) === '6' && get_option( 'options_cache_ttl' ) === '0' );
$t->check( 'blank CTA falls back to the documented default', FieldStore::get_option( 'default_cta_label', 'Learn more' ) === 'Learn more' );
update_option( 'options_default_timezone', 'UTC+8' );
$errors = SettingsPage::save( [ FieldUi::RENDERED => [ 'default_timezone' ], FieldUi::INPUT => [ 'default_timezone' => 'UTC+8' ] ] );
$t->check( 'legacy timezone setting preserved', $errors === [] && get_option( 'options_default_timezone' ) === 'UTC+8' );
if ( $acf ) {
	$t->check( "ACF get_field('…', 'option') reads the same settings", (bool) get_field( 'expose_rest_routes', 'option' ) === false && (int) get_field( 'events_per_page', 'option' ) === 20 );
}
update_option( 'options_events_per_page', '200' ); // saved under ACF, above today's maximum (100)
ob_start();
( new SettingsPage() )->render();
$html = (string) ob_get_clean();
$t->check( 'out-of-range legacy setting shown raw, without the max that would block the whole form', strpos( $html, 'type="text" class="regular-text" id="skm-f-events_per_page" name="skm_fields[events_per_page]" value="200"' ) !== false && strpos( $html, 'skm-f-events_per_page-note' ) !== false );
$errors = SettingsPage::save( [ FieldUi::RENDERED => [ 'events_per_page', 'show_past_events' ], FieldUi::INPUT => [ 'events_per_page' => '200', 'show_past_events' => '0' ] ] );
$t->check( '...kept while another setting is switched off', $errors === [] && get_option( 'options_events_per_page' ) === '200' && get_option( 'options_show_past_events' ) === '0', wp_json_encode( $errors ) );
$errors = SettingsPage::save( [ FieldUi::RENDERED => [ 'events_per_page' ], FieldUi::INPUT => [ 'events_per_page' => '150' ] ] );
$t->check( '...but a new out-of-range value is refused', isset( $errors['events_per_page'] ) && get_option( 'options_events_per_page' ) === '200' );
// ------------------------------------------------------------------ colours
$t->section( 'Category colours' );
$tax_post = static function ( string $color, ?string $nonce = null ): void {
	$_POST = wp_slash( [ 'skm_term_color_nonce' => $nonce ?? wp_create_nonce( 'skm_term_color' ), FieldUi::RENDERED => [ 'category_color' ], FieldUi::INPUT => [ 'category_color' => $color ] ] );
};
$tax_post( '#1a73e8' );
$term    = wp_insert_term( 'Colour test ' . wp_generate_password( 4, false ), 'skm_event_category' );
$tid     = (int) $term['term_id'];
$terms[] = $tid;
$_POST   = [];
$t->check( 'add form saves the colour', get_term_meta( $tid, 'category_color', true ) === '#1a73e8' && get_term_meta( $tid, '_category_color', true ) === 'field_skm_cat_color' );
$tax_post( '#ff0000' );
wp_update_term( $tid, 'skm_event_category' );
$_POST = [];
$t->check( 'edit form changes it', get_term_meta( $tid, 'category_color', true ) === '#ff0000' );
$tax_post( 'blue' );
wp_update_term( $tid, 'skm_event_category' );
$_POST = [];
$t->check( 'invalid colour refused, old kept', get_term_meta( $tid, 'category_color', true ) === '#ff0000' && count( FieldUi::take( 'terms' ) ) === 1 );
$tax_post( '#12345' );
$bad   = wp_insert_term( 'Bad colour ' . wp_generate_password( 4, false ), 'skm_event_category' );
$_POST = [];
if ( ! is_wp_error( $bad ) ) {
	$terms[] = (int) $bad['term_id'];
}
$t->check( 'add form: a mistyped colour refuses the add, with the message (no colourless category)', is_wp_error( $bad ) && $bad->get_error_code() === 'skm_invalid_color' && strpos( $bad->get_error_message(), 'hex colour' ) !== false && FieldUi::take( 'terms' ) === [] );
$_POST = wp_slash( [ 'name' => 'Renamed' ] ); // Quick Edit shape: no nonce
wp_update_term( $tid, 'skm_event_category', [ 'name' => 'Renamed ' . $tid ] );
$_POST = [];
$t->check( 'Quick Edit leaves the colour alone', get_term_meta( $tid, 'category_color', true ) === '#ff0000' );
wp_set_current_user( $sub );
$tax_post( '#000000' );
wp_update_term( $tid, 'skm_event_category' );
$_POST = [];
wp_set_current_user( 1 );
$t->check( 'no edit_term capability: untouched', get_term_meta( $tid, 'category_color', true ) === '#ff0000' );
$tax_post( '#ff0000', 'bad' );
wp_update_term( $tid, 'skm_event_category' );
$_POST = [];
$t->check( 'bad nonce: untouched', get_term_meta( $tid, 'category_color', true ) === '#ff0000' );
$col = ( new TermColors() )->column( '', 'skm_color', $tid );
$t->check( 'swatch column', strpos( $col, 'background-color:#ff0000' ) !== false );
$tax_post( '' );
wp_update_term( $tid, 'skm_event_category' );
$_POST = [];
$t->check( 'cleared colour removed', ! metadata_exists( 'term', $tid, 'category_color' ) && ! metadata_exists( 'term', $tid, '_category_color' ) );
// An imported colour carrying a theme ACF reference row.
$imp     = wp_insert_term( 'Imported ' . wp_generate_password( 4, false ), 'skm_event_category' );
$iid     = (int) $imp['term_id'];
$terms[] = $iid;
add_term_meta( $iid, 'category_color', '#00aa00' );
add_term_meta( $iid, '_category_color', 'field_6776c55749962' );
$tax_post( '#00aa00' );
wp_update_term( $iid, 'skm_event_category' );
$_POST = [];
$t->check( 'imported colour saved unchanged keeps its theme reference', get_term_meta( $iid, 'category_color', true ) === '#00aa00' && get_term_meta( $iid, '_category_color', true ) === 'field_6776c55749962' );
$tax_post( '#123456' );
wp_update_term( $iid, 'skm_event_category' );
$_POST = [];
$t->check( 'imported colour changed: theme reference still kept', get_term_meta( $iid, 'category_color', true ) === '#123456' && get_term_meta( $iid, '_category_color', true ) === 'field_6776c55749962' );

// --------------------------------------------- relations and read permission
$t->section( 'Relations offer and accept only posts the user may read' );
$contrib  = (int) wp_insert_user( [ 'user_login' => 'skm_contrib_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'contributor' ] );
$editor_u = (int) wp_insert_user( [ 'user_login' => 'skm_editor_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ] );
$priv_v   = $post( 'skm_event_venue', 'SECRETVENUE', 'private' );
$draft_o  = $post( 'skm_event_organizer', 'DRAFTORG', 'draft' );
$own_v    = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => 'draft', 'post_title' => 'AUTHORVENUE', 'post_author' => $author ] );
$made[]   = $own_v;
foreach ( [ 'author' => $author, 'contributor' => $contrib ] as $role => $uid ) {
	wp_set_current_user( $uid );
	$mine   = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'draft', 'post_title' => $role . ' event', 'post_author' => $uid ] );
	$made[] = $mine;
	$html   = $render( $mine );
	$t->check( "$role: another user's private venue and draft organizer are not offered", strpos( $html, 'SECRETVENUE' ) === false && strpos( $html, 'DRAFTORG' ) === false && strpos( $html, 'value="' . $priv_v . '"' ) === false && strpos( $html, 'value="' . $draft_o . '"' ) === false );
	$t->check( "$role: published venues are offered, and a draft venue only to its author", strpos( $html, 'value="' . $v1 . '"' ) !== false && ( strpos( $html, 'AUTHORVENUE' ) !== false ) === ( $role === 'author' ) );
	$errors = $submit( $mine, [ 'venues' => [ (string) $priv_v ], 'organizers' => [ (string) $draft_o ] ] );
	$t->check( "$role: a crafted ID of a post they may not read is refused", isset( $errors['venues'], $errors['organizers'] ) && ! metadata_exists( 'post', $mine, 'venues' ) && ! metadata_exists( 'post', $mine, 'organizers' ), wp_json_encode( $errors ) );
}
$errors = $submit( $mine, [ 'venues' => [ (string) $v1 ] ] );
$t->check( 'contributor: a published venue is accepted', $errors === [] && $raw( $mine, 'venues' ) === [ (string) $v1 ] );
wp_set_current_user( $editor_u );
$html = $render( $mine );
$t->check( 'editor (read_private_posts, edit_others_posts): every venue and organizer offered', strpos( $html, 'SECRETVENUE' ) !== false && strpos( $html, 'DRAFTORG' ) !== false && strpos( $html, 'AUTHORVENUE' ) !== false );
wp_set_current_user( $author );
$kept   = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'draft', 'post_title' => 'Kept relations', 'post_author' => $author ] );
$made[] = $kept;
wp_set_current_user( 1 );
$submit( $kept, [ 'start_at' => '2026-12-01T10:00', 'venues' => [ (string) $priv_v ], 'organizers' => [ (string) $draft_o ] ] ); // linked by an Administrator
wp_set_current_user( $author );
$html = $render( $kept );
$t->check( 'an existing link the author may not read: still checked, shown by number only', strpos( $html, 'value="' . $priv_v . '" checked' ) !== false && strpos( $html, '#' . $priv_v . ' (not available to you)' ) !== false && strpos( $html, 'SECRETVENUE' ) === false );
$errors = $roundtrip( $kept );
$t->check( '...kept when the author saves the event untouched', $errors === [] && $raw( $kept, 'venues' ) === [ (string) $priv_v ] && $raw( $kept, 'organizers' ) === [ (string) $draft_o ], wp_json_encode( $errors ) );
$errors = $submit( $kept, [ 'venues' => [ (string) $priv_v, (string) $v1 ] ] );
$t->check( '...and when the author adds a published venue beside it', $errors === [] && $raw( $kept, 'venues' ) === [ (string) $priv_v, (string) $v1 ], wp_json_encode( $errors ) );

// ------------------------------------------------- venue pickers show where
$t->section( 'Venue pickers show the address, so same-named venues can be told apart' );
$fresh = static function (): void { // post choices are built once per request; each render here stands for a new one
	( new ReflectionProperty( FieldUi::class, 'posts' ) )->setValue( null, [] );
};
wp_set_current_user( 1 );
$north = $post( 'skm_event_venue', 'Acme Corp' );
$submit( $north, [ 'address_1' => '10 North Rd', 'city' => 'Albany', 'state' => 'NY', 'postal_code' => '12207' ] );
$south = $post( 'skm_event_venue', 'Acme Corp' );
$submit( $south, [ 'city' => 'Buffalo' ] );
$bare  = $post( 'skm_event_venue', 'Acme Corp' );
$dv    = $post( 'skm_event_venue', 'Draft Place', 'draft' );
$submit( $dv, [ 'address_1' => '1 Elm St', 'city' => 'Troy' ] );
$gated  = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => 'publish', 'post_title' => 'Gated Venue', 'post_password' => 'pw' ] );
$made[] = $gated;
$submit( $gated, [ 'address_1' => '7 Hidden Ln', 'city' => 'Utica' ] );
$spaced = $post( 'skm_event_venue', 'Spaced Venue' ); // as imported: non-breaking spaces, a blank kept as an entity
update_post_meta( $spaced, 'address_1', "\u{00A0}12 Marina Blvd\u{00A0}" );
update_post_meta( $spaced, 'city', '&nbsp;' );
update_post_meta( $spaced, 'state', 'CA' );
$fresh();
$html = $render( $ev );
$t->check( 'event checklist: each location of one name shows its address', strpos( $html, 'value="' . $north . '"> Acme Corp — 10 North Rd, Albany, NY</label>' ) !== false && strpos( $html, 'value="' . $south . '"> Acme Corp — Buffalo</label>' ) !== false );
$t->check( '...a venue without an address keeps its plain name', strpos( $html, 'value="' . $bare . '"> Acme Corp</label>' ) !== false );
$t->check( '...the status still follows (draft)', strpos( $html, '> Draft Place — 1 Elm St, Troy — Draft</label>' ) !== false );
$t->check( '...selected venues too (shown first)', strpos( $html, 'value="' . $v1 . '" checked=\'checked\'> Test Hall — 1 Main St, Springfield, IL</label>' ) !== false );
$t->check( '...a password-protected venue, to a user who may edit it', strpos( $html, '> Gated Venue — 7 Hidden Ln, Utica</label>' ) !== false );
$t->check( "...imported non-breaking spaces trimmed, as on the venue's page", strpos( $html, 'value="' . $spaced . '"> Spaced Venue — 12 Marina Blvd, CA</label>' ) !== false );
$html = $render( $s1 );
$t->check( 'series venue select: options show the address', strpos( $html, '<option value="' . $north . '">Acme Corp — 10 North Rd, Albany, NY</option>' ) !== false );
ob_start();
( new SettingsPage() )->render();
$html = (string) ob_get_clean();
$t->check( 'default venue setting: options show the address', strpos( $html, '>Acme Corp — 10 North Rd, Albany, NY</option>' ) !== false );
wp_set_current_user( $contrib );
$fresh();
$html = $render( $mine );
$t->check( "contributor: a password-protected venue's address is not shown", strpos( $html, '> Gated Venue</label>' ) !== false && strpos( $html, '7 Hidden Ln' ) === false && strpos( $html, 'Acme Corp — 10 North Rd, Albany, NY' ) !== false );
wp_set_current_user( 1 );
$fresh();
$render( $ev );
$fresh();
$before = $GLOBALS['wpdb']->num_queries;
$render( $ev );
$base = $GLOBALS['wpdb']->num_queries - $before;
for ( $i = 0; $i < 12; $i++ ) { // published, draft and password-protected, uncached as a new request finds them
	$extra  = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => $i % 3 === 1 ? 'draft' : 'publish', 'post_title' => 'Bulk venue ' . $i, 'post_password' => $i % 3 === 2 ? 'pw' : '' ] );
	$made[] = $extra;
	update_post_meta( $extra, 'address_1', $i . ' Bulk St' );
	clean_post_cache( $extra );
}
$fresh();
$before = $GLOBALS['wpdb']->num_queries;
$html   = $render( $ev );
$t->check( 'addresses and capability checks load in one query each, not one per venue', $GLOBALS['wpdb']->num_queries - $base - $before <= 2 && strpos( $html, '> Bulk venue 11 — 11 Bulk St</label>' ) !== false && strpos( $html, '> Bulk venue 10 — 10 Bulk St — Draft</label>' ) !== false, ( $GLOBALS['wpdb']->num_queries - $before ) . ' vs ' . $base );

// ----------------------------------------------------------------- list table
$t->section( "Events list: times in the event's timezone, category filter, readable relations" );
$cell = static function ( string $column, int $id ): string {
	ob_start();
	( new Columns() )->render( $column, $id );
	return (string) ob_get_clean();
};
wp_set_current_user( 1 );
update_option( 'options_default_timezone', 'America/Chicago' ); // the calendar's zone, unlike WordPress's (New York)
$la = $post( 'skm_event', 'Los Angeles event' );
$submit( $la, [ 'start_at' => '2026-11-20T10:00', 'end_at' => '2026-11-20T11:00', 'timezone' => 'America/Los_Angeles' ] );
$ct = $post( 'skm_event', 'Calendar timezone event' );
$submit( $ct, [ 'start_at' => '2026-11-20T10:00', 'end_at' => '2026-11-20T11:00' ] );
$nc = $post( 'skm_event', 'Uncategorised event' );
$submit( $nc, [ 'start_at' => '2026-11-21T10:00' ] );
foreach ( [ $la, $ct, $nc ] as $id ) {
	EventSync::reindex( $id );
}
$t->check( "Start/End in the event's own timezone, abbreviated when not the calendar's", $cell( 'skm_start', $la ) === 'Nov 20, 2026 10:00 am PST' && $cell( 'skm_end', $la ) === 'Nov 20, 2026 11:00 am PST', $cell( 'skm_start', $la ) );
$t->check( 'an event without its own timezone: the calendar timezone, no abbreviation', $cell( 'skm_start', $ct ) === 'Nov 20, 2026 10:00 am', $cell( 'skm_start', $ct ) );
$t->check( 'no start: a dash', strpos( $cell( 'skm_start', $mine ), '—' ) !== false );
$cat     = wp_insert_term( 'Filter Talks ' . wp_generate_password( 4, false ), 'skm_event_category' );
$terms[] = (int) $cat['term_id'];
$slug    = get_term( (int) $cat['term_id'] )->slug;
wp_set_object_terms( $la, [ (int) $cat['term_id'] ], 'skm_event_category' );
wp_set_object_terms( $ct, [ (int) $cat['term_id'] ], 'skm_event_category' );
$filters = static function ( string $type ): string {
	ob_start();
	do_action( 'restrict_manage_posts', $type, 'top' );
	return (string) ob_get_clean();
};
$html = $filters( 'skm_event' );
$t->check( 'Event Category dropdown on the events list (slug values, an all-categories choice)', strpos( $html, "name='skm_event_category'" ) !== false && strpos( $html, 'value="' . $slug . '"' ) !== false && strpos( $html, 'All event categories' ) !== false && strpos( $html, 'for="skm_event_category"' ) !== false, $html );
$t->check( '...not on other lists', strpos( $filters( 'post' ), 'skm_event_category' ) === false );
$GLOBALS['wp_query']->set( 'skm_event_category', $slug );
$t->check( '...the applied category is selected', strpos( $filters( 'skm_event' ), 'value="' . $slug . '" selected="selected"' ) !== false );
$GLOBALS['wp_query']->set( 'skm_event_category', '' );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
$GLOBALS['current_screen'] = WP_Screen::get( 'edit-skm_event' ); // is_admin() for the list's pre_get_posts
$main = $GLOBALS['wp_the_query'];
$list = static function ( string $order ) use ( $slug ): array {
	$q                       = new WP_Query();
	$GLOBALS['wp_the_query'] = $q; // the list's main query
	return array_map( 'intval', $q->query( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'skm_event_category' => $slug, 'orderby' => 'skm_start', 'order' => $order, 'fields' => 'ids' ] ) );
};
$t->check( 'filtered by category and sorted by Start (desc / asc)', $list( 'desc' ) === [ $la, $ct ] && $list( 'asc' ) === [ $ct, $la ], wp_json_encode( [ $list( 'desc' ), $la, $ct ] ) );
$GLOBALS['wp_the_query'] = $main;
unset( $GLOBALS['current_screen'] );
$t->check( 'Venue column: titles the viewer may read', strpos( $cell( 'skm_venue', $kept ), 'SECRETVENUE' ) !== false && strpos( $cell( 'skm_venue', $kept ), 'Test Hall' ) !== false );
wp_set_current_user( $contrib );
$t->check( "...a Contributor does not see another user's private venue", $cell( 'skm_venue', $kept ) === 'Test Hall', $cell( 'skm_venue', $kept ) );
wp_set_current_user( 1 );

// ------------------------------------------------------------------ autosave
$t->section( 'Autosave' );
define( 'DOING_AUTOSAVE', true );
$submit( $ev, [ 'cost' => 'AUTO' ] );
$t->check( 'autosave requests ignored', $get( $ev, 'cost' ) === '$5' );

// ------------------------------------------------------------------ cleanup
foreach ( array_reverse( $made ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $terms as $id ) {
	wp_delete_term( $id, 'skm_event_category' );
}
foreach ( $saved_opts as $o => $v ) {
	$v === null ? delete_option( $o ) : update_option( $o, $v );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $sub );
wp_delete_user( $author );
wp_delete_user( $contrib );
wp_delete_user( $editor_u );
@unlink( $png ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
$t->done();
