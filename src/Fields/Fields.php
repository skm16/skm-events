<?php
declare( strict_types = 1 );

namespace SkmEvents\Fields;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * The single definition of every SKM Events field: events, venues, organizers,
 * series, the plugin settings and the event-category colour.
 *
 * Everything that reads, writes, edits or validates a field works from these
 * arrays — FieldStore (storage), the native editors and settings screen, the
 * migration, and the optional ACF adapter — so there is one source of truth.
 *
 * The arrays keep ACF's field-array shape and the original ACF field keys
 * (field_skm_*). That is deliberate: data saved by earlier versions through ACF
 * stays readable, and when ACF is active it can resolve get_field() calls made
 * by theme code. ACF itself is never required.
 *
 * Plugin-specific keys (ignored by ACF):
 *   blank_default  a stored '' reads as missing, so the caller's default applies
 *   hidden         stored and preserved, but not offered on the settings screen
 *   html           a textarea the front end shows as HTML (through wp_kses_post):
 *                  the editor keeps its links and formatting (filtered with
 *                  wp_kses_post on save for users without unfiltered_html)
 *   tab            native editor section (set for every field below a tab entry)
 */
final class Fields {

	public const EVENT     = 'skm_event';
	public const VENUE     = 'skm_event_venue';
	public const ORGANIZER = 'skm_event_organizer';
	public const SERIES    = 'skm_event_series';
	public const CATEGORY  = 'skm_event_category';

	/** Settings live in wp_options as options_{name} — ACF's options layout. */
	public const OPTION_PREFIX = 'options_';

	/** @var array<string,list<array<string,mixed>>> */
	private static array $groups = [];

	/** @var array<string,array<string,array<string,mixed>>> */
	private static array $index = [];

	/**
	 * Field list for a post type, settings ('settings') or the category
	 * taxonomy, in display order, including 'tab' entries.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function group( string $scope ): array {
		if ( ! isset( self::$groups[ $scope ] ) ) {
			self::$groups[ $scope ] = match ( $scope ) {
				self::EVENT     => self::event(),
				self::VENUE     => self::venue(),
				self::ORGANIZER => self::organizer(),
				self::SERIES    => self::series(),
				'settings'      => self::settings(),
				self::CATEGORY  => self::category(),
				default         => [],
			};
		}
		return self::$groups[ $scope ];
	}

	/**
	 * Data fields (no tabs) for a scope, keyed by field name.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fields( string $scope ): array {
		if ( ! isset( self::$index[ $scope ] ) ) {
			$out = [];
			$tab = '';
			foreach ( self::group( $scope ) as $field ) {
				if ( ( $field['type'] ?? '' ) === 'tab' ) {
					$tab = (string) $field['label'];
					continue;
				}
				$out[ (string) $field['name'] ] = $field + [ 'tab' => $tab ];
			}
			self::$index[ $scope ] = $out;
		}
		return self::$index[ $scope ];
	}

	/** @return array<string,mixed>|null the field named $name in $scope */
	public static function find( string $scope, string $name ): ?array {
		return self::fields( $scope )[ $name ] ?? null;
	}

	/** Post types that carry SKM fields. @return list<string> */
	public static function post_types(): array {
		return [ self::EVENT, self::VENUE, self::ORGANIZER, self::SERIES ];
	}

	/** Group titles, used by editors and the ACF adapter. */
	public static function title( string $scope ): string {
		return match ( $scope ) {
			self::EVENT     => 'Event Details',
			self::VENUE     => 'Venue Details',
			self::ORGANIZER => 'Organizer Details',
			self::SERIES    => 'Series Details',
			'settings'      => 'Events Settings',
			self::CATEGORY  => 'Event Category',
			default         => '',
		};
	}

	/** ACF group keys from earlier versions, kept for the optional adapter. */
	public static function group_key( string $scope ): string {
		return match ( $scope ) {
			self::EVENT     => 'group_skm_event',
			self::VENUE     => 'group_skm_venue',
			self::ORGANIZER => 'group_skm_organizer',
			self::SERIES    => 'group_skm_series',
			'settings'      => 'group_skm_settings',
			self::CATEGORY  => 'group_skm_event_category',
			default         => '',
		};
	}

	/**
	 * A field's select/checkbox choices. 'timezones' is shorthand for every IANA
	 * identifier, built only when a screen actually needs the list.
	 *
	 * @param array<string,mixed> $field
	 * @return array<string,string>
	 */
	public static function choices( array $field ): array {
		$choices = $field['choices'] ?? [];
		if ( $choices === 'timezones' ) {
			return self::tz_choices();
		}
		return is_array( $choices ) ? $choices : [];
	}

	/** IANA timezone identifiers as select choices. @return array<string,string> */
	public static function tz_choices(): array {
		$out = [];
		foreach ( \DateTimeZone::listIdentifiers() as $id ) {
			$out[ $id ] = $id;
		}
		return $out;
	}

	/** @return list<array<string,mixed>> */
	private static function event(): array {
		$rec_on = [ [ [ 'field' => 'field_skm_rec_enabled', 'operator' => '==', 'value' => '1' ] ] ];
		$rsvp   = [ [ [ 'field' => 'field_skm_rsvp_enabled', 'operator' => '==', 'value' => '1' ] ] ];
		return [
			// ---- Tab: Dates & Time ----
			[ 'key' => 'field_skm_tab_dates', 'label' => 'Dates & Time', 'type' => 'tab' ],
			[ 'key' => 'field_skm_start', 'label' => 'Start', 'name' => 'start_at', 'type' => 'date_time_picker', 'required' => 1, 'return_format' => 'Y-m-d H:i:s', 'display_format' => 'Y-m-d g:i a' ],
			[ 'key' => 'field_skm_end', 'label' => 'End', 'name' => 'end_at', 'type' => 'date_time_picker', 'return_format' => 'Y-m-d H:i:s', 'display_format' => 'Y-m-d g:i a', 'instructions' => 'Leave blank for events with no defined end. For all-day events, the date is used and time is ignored.' ],
			[ 'key' => 'field_skm_all_day', 'label' => 'All day', 'name' => 'all_day', 'type' => 'true_false', 'ui' => 1 ],
			[ 'key' => 'field_skm_timezone', 'label' => 'Timezone', 'name' => 'timezone', 'type' => 'select', 'choices' => 'timezones', 'allow_null' => 1, 'ui' => 1, 'instructions' => 'Leave blank to use the site/default timezone.' ],

			// ---- Recurrence (still on Dates tab) ----
			[ 'key' => 'field_skm_rec_enabled', 'label' => 'Recurring event', 'name' => 'recurrence_enabled', 'type' => 'true_false', 'ui' => 1 ],
			[ 'key' => 'field_skm_rec_freq', 'label' => 'Frequency', 'name' => 'recurrence_frequency', 'type' => 'select', 'choices' => [ 'none' => 'None', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly' ], 'default_value' => 'none', 'conditional_logic' => $rec_on ],
			[ 'key' => 'field_skm_rec_interval', 'label' => 'Repeat every', 'name' => 'recurrence_interval', 'type' => 'number', 'default_value' => 1, 'min' => 1, 'append' => 'interval(s)', 'conditional_logic' => $rec_on ],
			[ 'key' => 'field_skm_rec_weekdays', 'label' => 'On days', 'name' => 'recurrence_weekly_days', 'type' => 'checkbox', 'choices' => [ 'mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun' ], 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_freq', 'operator' => '==', 'value' => 'weekly' ] ] ] ],
			[ 'key' => 'field_skm_rec_monthly_mode', 'label' => 'Monthly mode', 'name' => 'recurrence_monthly_mode', 'type' => 'select', 'choices' => [ 'day_of_month' => 'Day of month (e.g. the 15th)', 'nth_weekday' => 'Nth weekday (e.g. 3rd Tuesday)' ], 'default_value' => 'day_of_month', 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_freq', 'operator' => '==', 'value' => 'monthly' ] ] ] ],
			[ 'key' => 'field_skm_rec_monthly_day', 'label' => 'Day of month', 'name' => 'recurrence_monthly_day', 'type' => 'number', 'min' => 1, 'max' => 31, 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_monthly_mode', 'operator' => '==', 'value' => 'day_of_month' ], [ 'field' => 'field_skm_rec_freq', 'operator' => '==', 'value' => 'monthly' ] ] ] ],
			[ 'key' => 'field_skm_rec_ordinal', 'label' => 'Ordinal', 'name' => 'recurrence_monthly_ordinal', 'type' => 'checkbox', 'choices' => [ 'first' => 'First', 'second' => 'Second', 'third' => 'Third', 'fourth' => 'Fourth', 'last' => 'Last' ], 'instructions' => 'Select one or more, e.g. "Second" and "Fourth" for the 2nd &amp; 4th weekday.', 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_monthly_mode', 'operator' => '==', 'value' => 'nth_weekday' ], [ 'field' => 'field_skm_rec_freq', 'operator' => '==', 'value' => 'monthly' ] ] ] ],
			[ 'key' => 'field_skm_rec_monthly_weekday', 'label' => 'Weekday', 'name' => 'recurrence_monthly_weekday', 'type' => 'select', 'choices' => [ 'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday' ], 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_monthly_mode', 'operator' => '==', 'value' => 'nth_weekday' ], [ 'field' => 'field_skm_rec_freq', 'operator' => '==', 'value' => 'monthly' ] ] ] ],
			[ 'key' => 'field_skm_rec_end_mode', 'label' => 'Ends', 'name' => 'recurrence_end_mode', 'type' => 'select', 'choices' => [ 'never' => 'Never', 'on_date' => 'On date', 'after_count' => 'After N occurrences' ], 'default_value' => 'never', 'conditional_logic' => $rec_on ],
			[ 'key' => 'field_skm_rec_end_date', 'label' => 'End date', 'name' => 'recurrence_end_date', 'type' => 'date_picker', 'return_format' => 'Y-m-d', 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_end_mode', 'operator' => '==', 'value' => 'on_date' ] ] ] ],
			[ 'key' => 'field_skm_rec_count', 'label' => 'Occurrence count', 'name' => 'recurrence_count', 'type' => 'number', 'min' => 1, 'conditional_logic' => [ [ [ 'field' => 'field_skm_rec_end_mode', 'operator' => '==', 'value' => 'after_count' ] ] ] ],
			// Inclusion dates also apply to a non-recurring event (an irregular
			// schedule imported from TEC), so they are shown whenever recurrence is
			// off too; exclusions only make sense against a repeating rule.
			[ 'key' => 'field_skm_rec_inclusions', 'label' => 'Inclusion dates', 'name' => 'recurrence_inclusions', 'type' => 'repeater', 'button_label' => 'Add date', 'layout' => 'table', 'instructions' => 'Extra dates this event also happens on.', 'sub_fields' => [ [ 'key' => 'field_skm_rec_inc_date', 'label' => 'Date', 'name' => 'date', 'type' => 'date_picker', 'return_format' => 'Y-m-d' ] ] ],
			[ 'key' => 'field_skm_rec_exclusions', 'label' => 'Exclusion dates', 'name' => 'recurrence_exclusions', 'type' => 'repeater', 'button_label' => 'Add date', 'layout' => 'table', 'instructions' => 'Dates the repeating rule skips.', 'conditional_logic' => $rec_on, 'sub_fields' => [ [ 'key' => 'field_skm_rec_exc_date', 'label' => 'Date', 'name' => 'date', 'type' => 'date_picker', 'return_format' => 'Y-m-d' ] ] ],

			// ---- Tab: Details ----
			[ 'key' => 'field_skm_tab_details', 'label' => 'Details', 'type' => 'tab' ],
			[ 'key' => 'field_skm_status', 'label' => 'Status', 'name' => 'event_status', 'type' => 'select', 'choices' => [ 'scheduled' => 'Scheduled', 'canceled' => 'Canceled', 'postponed' => 'Postponed' ], 'default_value' => 'scheduled' ],
			[ 'key' => 'field_skm_status_msg', 'label' => 'Status message', 'name' => 'event_status_message', 'type' => 'text', 'conditional_logic' => [ [ [ 'field' => 'field_skm_status', 'operator' => '!=', 'value' => 'scheduled' ] ] ] ],
			[ 'key' => 'field_skm_featured', 'label' => 'Featured (pin to top)', 'name' => 'featured', 'type' => 'true_false', 'ui' => 1, 'instructions' => 'Pins this event to the "Featured" section at the top of the events list until it has passed.' ],
			[ 'key' => 'field_skm_website', 'label' => 'Event website', 'name' => 'event_website', 'type' => 'url' ],
			[ 'key' => 'field_skm_cost', 'label' => 'Cost', 'name' => 'cost', 'type' => 'text', 'instructions' => 'Free text, e.g. "Free" or "$25".' ],
			[ 'key' => 'field_skm_reg_url', 'label' => 'Registration URL', 'name' => 'registration_url', 'type' => 'url', 'instructions' => 'An external registration page. Leave blank when using this plugin\'s RSVP form.' ],
			[ 'key' => 'field_skm_cta', 'label' => 'CTA label', 'name' => 'cta_label', 'type' => 'text', 'instructions' => 'Button text. Leave blank to use the default from Events Settings.' ],
			[ 'key' => 'field_skm_notes', 'label' => 'Custom notes / details', 'name' => 'custom_notes', 'type' => 'textarea', 'rows' => 3, 'html' => true ],

			// ---- Tab: Venue & People ----
			[ 'key' => 'field_skm_tab_people', 'label' => 'Venue & People', 'type' => 'tab' ],
			[ 'key' => 'field_skm_venues', 'label' => 'Venues', 'name' => 'venues', 'type' => 'post_object', 'post_type' => [ self::VENUE ], 'multiple' => 1, 'return_format' => 'id' ],
			[ 'key' => 'field_skm_organizers', 'label' => 'Organizers', 'name' => 'organizers', 'type' => 'post_object', 'post_type' => [ self::ORGANIZER ], 'multiple' => 1, 'return_format' => 'id' ],
			[ 'key' => 'field_skm_series', 'label' => 'Series', 'name' => 'series', 'type' => 'post_object', 'post_type' => [ self::SERIES ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1 ],

			// ---- Tab: Virtual / Hybrid ----
			[ 'key' => 'field_skm_tab_virtual', 'label' => 'Virtual / Hybrid', 'type' => 'tab' ],
			[ 'key' => 'field_skm_mode', 'label' => 'Mode', 'name' => 'virtual_mode', 'type' => 'select', 'choices' => [ 'in_person' => 'In person', 'virtual' => 'Virtual', 'hybrid' => 'Hybrid' ], 'default_value' => 'in_person' ],
			[ 'key' => 'field_skm_provider', 'label' => 'Provider', 'name' => 'virtual_provider', 'type' => 'select', 'choices' => [ 'none' => 'None', 'zoom' => 'Zoom', 'google_meet' => 'Google Meet', 'teams' => 'Microsoft Teams', 'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'custom' => 'Custom' ], 'default_value' => 'none', 'conditional_logic' => [ [ [ 'field' => 'field_skm_mode', 'operator' => '!=', 'value' => 'in_person' ] ] ] ],
			[ 'key' => 'field_skm_public_video', 'label' => 'Public video / embed URL', 'name' => 'public_video_url', 'type' => 'url', 'instructions' => 'Safe to show publicly (e.g. a YouTube livestream). Included in the plugin\'s public REST routes.' ],
			[ 'key' => 'field_skm_join_url', 'label' => 'Private join URL', 'name' => 'private_join_url', 'type' => 'url', 'instructions' => 'Never included in the plugin\'s REST routes or calendar feed. Shown on the event page only per the visibility rule below.' ],
			[ 'key' => 'field_skm_join_vis', 'label' => 'Join URL visibility', 'name' => 'join_url_visibility', 'type' => 'select', 'choices' => [ 'always_visible' => 'Always visible', 'visible_before_start' => 'Visible until start', 'logged_in_only' => 'Logged-in users only', 'manually_hidden' => 'Hidden' ], 'default_value' => 'manually_hidden' ],
			[ 'key' => 'field_skm_dialin', 'label' => 'Dial-in details', 'name' => 'dial_in_details', 'type' => 'textarea', 'rows' => 3, 'html' => true ],
			[ 'key' => 'field_skm_virtual_notes', 'label' => 'Virtual notes', 'name' => 'virtual_notes', 'type' => 'textarea', 'rows' => 3, 'html' => true, 'instructions' => 'Shown publicly with the virtual details on the event page.' ],

			// ---- Tab: RSVP ----
			// The registration questions are a per-event repeater rather than a
			// fixed form: the three events migrated from The Events Calendar each
			// asked a different set (Title/Affiliation/City vs First/Last/Country
			// of Origin), so a hardcoded form would be rebuilt on the first event
			// that needed a different question.
			[ 'key' => 'field_skm_tab_rsvp', 'label' => 'RSVP', 'type' => 'tab' ],
			[ 'key' => 'field_skm_rsvp_enabled', 'label' => 'Enable RSVP', 'name' => 'rsvp_enabled', 'type' => 'true_false', 'ui' => 1, 'instructions' => 'Show a registration form on this event while it is published, scheduled and open for registration.' ],
			// New in 1.9. Missing (every event saved before) reads as 'event', the
			// behaviour those registrations were made under.
			[ 'key' => 'field_skm_rsvp_scope', 'label' => 'Registration applies to', 'name' => 'rsvp_scope', 'type' => 'select', 'choices' => [ 'event' => 'The whole event (one registration covers every date)', 'occurrence' => 'Each date separately (people choose a date; capacity is per date)' ], 'default_value' => 'event', 'instructions' => '"Each date separately" is for recurring events whose dates are attended independently.', 'conditional_logic' => $rsvp ],
			[ 'key' => 'field_skm_rsvp_capacity', 'label' => 'Capacity', 'name' => 'rsvp_capacity', 'type' => 'number', 'min' => 0, 'default_value' => 0, 'instructions' => 'Maximum confirmed RSVPs. 0 = unlimited.', 'conditional_logic' => $rsvp ],
			[ 'key' => 'field_skm_rsvp_opens', 'label' => 'Registration opens', 'name' => 'rsvp_opens_at', 'type' => 'date_time_picker', 'return_format' => 'Y-m-d H:i:s', 'display_format' => 'Y-m-d g:i a', 'instructions' => 'Leave blank to open immediately.', 'conditional_logic' => $rsvp ],
			[ 'key' => 'field_skm_rsvp_closes', 'label' => 'Registration closes', 'name' => 'rsvp_closes_at', 'type' => 'date_time_picker', 'return_format' => 'Y-m-d H:i:s', 'display_format' => 'Y-m-d g:i a', 'instructions' => 'Leave blank to close when the event starts (with registration per date: when each date starts). A date set here can only close registration earlier, never reopen a date that has started.', 'conditional_logic' => $rsvp ],
			[ 'key' => 'field_skm_rsvp_confirm', 'label' => 'Send confirmation email', 'name' => 'rsvp_send_confirmation', 'type' => 'true_false', 'ui' => 1, 'default_value' => 1, 'conditional_logic' => $rsvp ],
			[ 'key' => 'field_skm_rsvp_full_msg', 'label' => 'Message when full', 'name' => 'rsvp_full_message', 'type' => 'textarea', 'rows' => 2, 'instructions' => 'Shown once capacity is reached. Leave blank for the default.', 'conditional_logic' => $rsvp ],
			[
				'key'               => 'field_skm_rsvp_fields',
				'label'             => 'Registration questions',
				'name'              => 'rsvp_fields',
				'type'              => 'repeater',
				'button_label'      => 'Add question',
				'layout'            => 'table',
				'instructions'      => 'Asked in addition to name and email, which are always collected.',
				'conditional_logic' => $rsvp,
				'sub_fields'        => [
					[ 'key' => 'field_skm_rsvp_f_label', 'label' => 'Label', 'name' => 'label', 'type' => 'text', 'required' => 1 ],
					[ 'key' => 'field_skm_rsvp_f_type', 'label' => 'Type', 'name' => 'type', 'type' => 'select', 'choices' => [ 'text' => 'Text', 'textarea' => 'Long text', 'email' => 'Email', 'select' => 'Dropdown', 'checkbox' => 'Checkbox' ], 'default_value' => 'text' ],
					[ 'key' => 'field_skm_rsvp_f_choices', 'label' => 'Choices', 'name' => 'choices', 'type' => 'textarea', 'rows' => 2, 'instructions' => 'One per line (dropdown only).', 'conditional_logic' => [ [ [ 'field' => 'field_skm_rsvp_f_type', 'operator' => '==', 'value' => 'select' ] ] ] ],
					[ 'key' => 'field_skm_rsvp_f_required', 'label' => 'Required', 'name' => 'required', 'type' => 'true_false', 'ui' => 1 ],
				],
			],
		];
	}

	/** @return list<array<string,mixed>> */
	private static function venue(): array {
		return [
			[ 'key' => 'field_skm_v_addr1', 'label' => 'Address line 1', 'name' => 'address_1', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_addr2', 'label' => 'Address line 2', 'name' => 'address_2', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_city', 'label' => 'City', 'name' => 'city', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_state', 'label' => 'State / region', 'name' => 'state', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_zip', 'label' => 'Postal code', 'name' => 'postal_code', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_country', 'label' => 'Country', 'name' => 'country', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_lat', 'label' => 'Latitude', 'name' => 'lat', 'type' => 'number', 'step' => 'any', 'min' => -90, 'max' => 90 ],
			[ 'key' => 'field_skm_v_lng', 'label' => 'Longitude', 'name' => 'lng', 'type' => 'number', 'step' => 'any', 'min' => -180, 'max' => 180 ],
			[ 'key' => 'field_skm_v_phone', 'label' => 'Phone', 'name' => 'phone', 'type' => 'text' ],
			[ 'key' => 'field_skm_v_email', 'label' => 'Email', 'name' => 'email', 'type' => 'email' ],
			[ 'key' => 'field_skm_v_web', 'label' => 'Website', 'name' => 'website', 'type' => 'url' ],
			[ 'key' => 'field_skm_v_access', 'label' => 'Accessibility notes', 'name' => 'accessibility_notes', 'type' => 'textarea', 'rows' => 3, 'html' => true ],
			[ 'key' => 'field_skm_v_parking', 'label' => 'Parking / transit notes', 'name' => 'parking_notes', 'type' => 'textarea', 'rows' => 3, 'html' => true ],
		];
	}

	/** @return list<array<string,mixed>> */
	private static function organizer(): array {
		return [
			[ 'key' => 'field_skm_o_contact', 'label' => 'Contact name', 'name' => 'contact_name', 'type' => 'text' ],
			[ 'key' => 'field_skm_o_email', 'label' => 'Email', 'name' => 'email', 'type' => 'email' ],
			[ 'key' => 'field_skm_o_phone', 'label' => 'Phone', 'name' => 'phone', 'type' => 'text' ],
			[ 'key' => 'field_skm_o_web', 'label' => 'Website', 'name' => 'website', 'type' => 'url' ],
			[ 'key' => 'field_skm_o_logo', 'label' => 'Logo', 'name' => 'logo', 'type' => 'image', 'return_format' => 'array', 'preview_size' => 'medium' ],
			[ 'key' => 'field_skm_o_desc', 'label' => 'Description', 'name' => 'description', 'type' => 'wysiwyg', 'tabs' => 'visual', 'media_upload' => 0 ],
		];
	}

	/** @return list<array<string,mixed>> */
	private static function series(): array {
		return [
			[ 'key' => 'field_skm_s_desc', 'label' => 'Description', 'name' => 'series_description', 'type' => 'wysiwyg', 'tabs' => 'visual', 'media_upload' => 0 ],
			[ 'key' => 'field_skm_s_status', 'label' => 'Status', 'name' => 'series_status', 'type' => 'select', 'choices' => [ 'active' => 'Active', 'completed' => 'Completed', 'canceled' => 'Canceled' ], 'default_value' => 'active' ],
			[ 'key' => 'field_skm_s_summary', 'label' => 'Date summary', 'name' => 'series_date_summary', 'type' => 'text', 'instructions' => 'Optional human-readable summary, e.g. "Tuesdays, Sept–Dec 2026".' ],
			[ 'key' => 'field_skm_s_org', 'label' => 'Organizer', 'name' => 'series_organizer', 'type' => 'post_object', 'post_type' => [ self::ORGANIZER ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1 ],
			[ 'key' => 'field_skm_s_venue', 'label' => 'Venue', 'name' => 'series_venue', 'type' => 'post_object', 'post_type' => [ self::VENUE ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1 ],
		];
	}

	/** @return list<array<string,mixed>> */
	private static function settings(): array {
		return [
			[ 'key' => 'field_skm_opt_tz', 'label' => 'Default timezone', 'name' => 'default_timezone', 'type' => 'select', 'choices' => 'timezones', 'allow_null' => 1, 'ui' => 1, 'instructions' => 'Used for events without their own timezone and for the calendar. Leave blank to use the WordPress timezone (Settings → General).' ],
			[ 'key' => 'field_skm_opt_venue', 'label' => 'Default venue', 'name' => 'default_venue', 'type' => 'post_object', 'post_type' => [ self::VENUE ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1, 'instructions' => 'Pre-selected on NEW events only. Existing events are not changed.' ],
			[ 'key' => 'field_skm_opt_org', 'label' => 'Default organizer', 'name' => 'default_organizer', 'type' => 'post_object', 'post_type' => [ self::ORGANIZER ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1, 'instructions' => 'Pre-selected on NEW events only. Existing events are not changed.' ],
			[ 'key' => 'field_skm_opt_cta', 'label' => 'Default CTA label', 'name' => 'default_cta_label', 'type' => 'text', 'default_value' => 'Learn more', 'blank_default' => true ],
			[ 'key' => 'field_skm_opt_perpage', 'label' => 'Events per page', 'name' => 'events_per_page', 'type' => 'number', 'default_value' => 10, 'min' => 1, 'max' => 100 ],
			[ 'key' => 'field_skm_opt_ttl', 'label' => 'Cache duration (seconds)', 'name' => 'cache_ttl', 'type' => 'number', 'default_value' => 3600, 'min' => 0, 'max' => 604800, 'instructions' => '0 turns the calendar cache off.' ],
			[ 'key' => 'field_skm_opt_months', 'label' => 'Recurrence horizon (months)', 'name' => 'recurrence_max_months', 'type' => 'number', 'default_value' => 12, 'min' => 1, 'max' => 60, 'instructions' => 'How far into the future open-ended recurring events are expanded.' ],
			[ 'key' => 'field_skm_opt_past', 'label' => 'Show past events', 'name' => 'show_past_events', 'type' => 'true_false', 'ui' => 1, 'default_value' => 0 ],
			[ 'key' => 'field_skm_opt_rest', 'label' => 'Expose plugin REST routes', 'name' => 'expose_rest_routes', 'type' => 'true_false', 'ui' => 1, 'default_value' => 1, 'instructions' => 'Controls the skm-events/v1 list, single and preview routes. It does not change WordPress\'s own /wp/v2 routes for these post types.' ],
			// No map uses this key yet (the map view is a location list); kept so a
			// stored key is preserved, but not offered on the settings screen.
			[ 'key' => 'field_skm_opt_gmaps', 'label' => 'Google Maps API key', 'name' => 'google_maps_api_key', 'type' => 'text', 'hidden' => true ],
			[ 'key' => 'field_skm_opt_archive', 'label' => 'Events archive page', 'name' => 'events_archive_page', 'type' => 'post_object', 'post_type' => [ 'page' ], 'multiple' => 0, 'return_format' => 'id', 'allow_null' => 1, 'instructions' => 'Optional. A page that shows the full events calendar; calendar navigation links point to it.' ],
			[ 'key' => 'field_skm_opt_tec_urls', 'label' => "Use The Events Calendar's URLs", 'name' => 'use_tec_urls', 'type' => 'true_false', 'ui' => 1, 'default_value' => 0, 'instructions' => "Serve events at The Events Calendar's addresses (/events/, /event/…, /venue/…, /organizer/…) and redirect its old category and tag archives, so existing links keep working after migrating. Takes effect only while The Events Calendar is deactivated." ],
		];
	}

	/** @return list<array<string,mixed>> */
	private static function category(): array {
		return [
			[ 'key' => 'field_skm_cat_color', 'label' => 'Color', 'name' => 'category_color', 'type' => 'color_picker', 'instructions' => 'Used for this category\'s calendar bars and pills. Leave blank for the default colour.' ],
		];
	}
}
