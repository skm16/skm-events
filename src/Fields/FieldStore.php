<?php
declare( strict_types = 1 );

namespace SkmEvents\Fields;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Reads and writes SKM Events fields through WordPress's own metadata and
 * options APIs. ACF is never called.
 *
 * Storage is ACF's layout, so data saved by earlier versions (through ACF) and
 * data saved now are the same thing:
 *
 *   scalar      {name} = value              _{name} = field key
 *   checkbox /  {name} = serialized array of strings
 *   relations   ('a:0:{}' when empty; single relations are a bare ID or '')
 *   true/false  {name} = '1' | '0'
 *   date        {name} = Ymd (reads also accept Y-m-d, which earlier imports wrote)
 *   repeater    {name} = row count; {name}_{i}_{sub} = value; _{name}_{i}_{sub} = sub key
 *   settings    wp_options options_{name} (+ _options_{name})
 *   terms       term meta {name} (+ _{name})
 *
 * Reads distinguish a MISSING value (no row, or a blank select/number/date) from
 * a PRESENT one — including false, 0, '0' and an empty list — so a setting that
 * was switched off stays off. Only a missing value falls back to the caller's
 * default. Text fields keep a stored '' unless their definition sets
 * blank_default.
 *
 * Writes never replace an existing _{name} reference row: some sites' rows point
 * at a theme's field key, and leaving them keeps that theme's get_field() calls
 * working. Values are written as given (shaped for storage, not judged): an
 * importer's unusual-but-real value is preserved rather than dropped. Editors
 * validate input before calling set() — see validate().
 */
final class FieldStore {

	// ---------------------------------------------------------------- posts

	/** A post field's value, or $default when it is missing. */
	public static function get( int $post_id, string $name, $default = null ) {
		$found = self::read( 'post', $post_id, $name, self::post_field( $post_id, $name ) );
		return $found === null ? $default : $found[0];
	}

	/** Whether a post field has a stored value (blank select/number/date count as missing). */
	public static function has( int $post_id, string $name ): bool {
		return self::read( 'post', $post_id, $name, self::post_field( $post_id, $name ) ) !== null;
	}

	public static function set( int $post_id, string $name, $value ): bool {
		return self::write( 'post', $post_id, $name, self::post_field( $post_id, $name ), $value );
	}

	public static function delete( int $post_id, string $name ): void {
		self::remove( 'post', $post_id, $name, self::post_field( $post_id, $name ) );
	}

	// ------------------------------------------------------------- settings

	public static function get_option( string $name, $default = null ) {
		$found = self::read( 'option', 0, $name, Fields::find( 'settings', $name ) );
		return $found === null ? $default : $found[0];
	}

	public static function has_option( string $name ): bool {
		return self::read( 'option', 0, $name, Fields::find( 'settings', $name ) ) !== null;
	}

	public static function set_option( string $name, $value ): bool {
		return self::write( 'option', 0, $name, Fields::find( 'settings', $name ), $value );
	}

	public static function delete_option( string $name ): void {
		self::remove( 'option', 0, $name, Fields::find( 'settings', $name ) );
	}

	// ---------------------------------------------------------------- terms

	public static function get_term( int $term_id, string $name, $default = null ) {
		$found = self::read( 'term', $term_id, $name, Fields::find( Fields::CATEGORY, $name ) );
		return $found === null ? $default : $found[0];
	}

	public static function set_term( int $term_id, string $name, $value ): bool {
		return self::write( 'term', $term_id, $name, Fields::find( Fields::CATEGORY, $name ), $value );
	}

	public static function delete_term( int $term_id, string $name ): void {
		self::remove( 'term', $term_id, $name, Fields::find( Fields::CATEGORY, $name ) );
	}

	// ------------------------------------------------------- pure formatting

	/**
	 * Turn one stored value into the value readers get, per field type. Returns
	 * [value] when the value is present, or null when it counts as missing.
	 * Pure PHP apart from image attachments, so it is unit-testable.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $raw
	 * @return array{0:mixed}|null
	 */
	public static function format( array $field, $raw ): ?array {
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'true_false':
				// ACF's rule: '' and '0' are off, any other stored value is on.
				return [ ! empty( $raw ) ];

			case 'number':
				// Returned as stored (as ACF did); callers cast or validate.
				if ( ! is_scalar( $raw ) ) {
					return null;
				}
				$s = trim( (string) $raw );
				return $s === '' ? null : [ $s ];

			case 'select':
				if ( is_array( $raw ) ) {
					$raw = reset( $raw );
				}
				$s = is_scalar( $raw ) ? (string) $raw : '';
				return $s === '' ? null : [ $s ];

			case 'date_picker':
				$d = self::date( $raw );
				if ( $d === '' ) {
					$d = substr( self::lenient_datetime( $raw ), 0, 10 );
				}
				return $d === '' ? null : [ $d ];

			case 'date_time_picker':
				$d = self::datetime( $raw );
				if ( $d === '' ) {
					$d = self::lenient_datetime( $raw );
				}
				return $d === '' ? null : [ $d ];

			case 'checkbox':
				return [ self::string_list( $raw ) ];

			case 'post_object':
			case 'relationship':
				$ids = self::id_list( $raw );
				if ( ! empty( $field['multiple'] ) || $field['type'] === 'relationship' ) {
					return [ $ids ];
				}
				return $ids === [] ? null : [ $ids[0] ];

			case 'image':
				$id = self::id_list( $raw )[0] ?? 0;
				if ( $id <= 0 ) {
					return null;
				}
				if ( ( $field['return_format'] ?? 'array' ) !== 'array' ) {
					return [ $id ];
				}
				$attachment = self::attachment( $id );
				return $attachment === null ? null : [ $attachment ];

			case 'repeater':
				// Only reached for a repeater stored as a plain array of rows (not
				// ACF's count + indexed rows, which read() expands itself).
				if ( ! is_array( $raw ) ) {
					return null;
				}
				$rows = [];
				foreach ( $raw as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = self::format_row( $field, $row );
					}
				}
				return [ $rows ];

			default: // text, textarea, wysiwyg, url, email, color_picker
				if ( ! is_scalar( $raw ) ) {
					return null;
				}
				$s = (string) $raw;
				if ( $s === '' && ! empty( $field['blank_default'] ) ) {
					return null;
				}
				return [ $s ];
		}
	}

	/**
	 * Shape a value for storage, per field type, in ACF's stored format. Shapes,
	 * never judges: an unparseable date is stored as given (and reads as
	 * missing) rather than silently discarded.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value
	 * @return string|array<int,string>
	 */
	public static function to_storage( array $field, $value ) {
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'true_false':
				return self::truthy( $value ) ? '1' : '0';

			case 'number':
				// Stored as given (e.g. a "40,7128" coordinate from an import), as ACF
				// did; editors validate before writing.
				return is_scalar( $value ) ? trim( (string) $value ) : '';

			case 'date_picker':
				$d = self::date( $value );
				return $d !== '' ? str_replace( '-', '', $d ) : ( is_scalar( $value ) ? trim( (string) $value ) : '' );

			case 'date_time_picker':
				$d = self::datetime( $value );
				return $d !== '' ? $d : ( is_scalar( $value ) ? trim( (string) $value ) : '' );

			case 'checkbox':
				return self::string_list( $value );

			case 'post_object':
			case 'relationship':
				$ids = array_map( 'strval', self::id_list( $value ) );
				if ( ! empty( $field['multiple'] ) || $field['type'] === 'relationship' ) {
					return $ids;
				}
				return $ids[0] ?? '';

			case 'image':
				if ( is_array( $value ) ) {
					$value = $value['ID'] ?? $value['id'] ?? 0;
				}
				$id = self::id_list( $value )[0] ?? 0;
				return $id > 0 ? (string) $id : '';

			case 'select':
				if ( is_array( $value ) ) {
					$value = reset( $value );
				}
				return is_scalar( $value ) ? (string) $value : '';

			default:
				return is_scalar( $value ) ? (string) $value : '';
		}
	}

	/**
	 * Validate a value an editor wants to save. Returns '' when acceptable, else
	 * a message. Shared by the native editors and settings screen so a rule
	 * lives in one place; imports call it only to report, never to drop data.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value already sanitized for its type
	 */
	public static function validate( array $field, $value ): string {
		$label = (string) ( $field['label'] ?? $field['name'] ?? '' );
		$blank = $value === '' || $value === null || $value === [];
		if ( ! empty( $field['required'] ) && $blank ) {
			/* translators: %s: field label */
			return sprintf( __( '%s is required.', 'skm-events' ), $label );
		}
		if ( $blank ) {
			return '';
		}
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'number':
				if ( ! is_numeric( $value ) ) {
					/* translators: %s: field label */
					return sprintf( __( '%s must be a number.', 'skm-events' ), $label );
				}
				if ( isset( $field['min'] ) && (float) $value < (float) $field['min'] ) {
					/* translators: 1: field label, 2: minimum */
					return sprintf( __( '%1$s must be at least %2$s.', 'skm-events' ), $label, (string) $field['min'] );
				}
				if ( isset( $field['max'] ) && (float) $value > (float) $field['max'] ) {
					/* translators: 1: field label, 2: maximum */
					return sprintf( __( '%1$s must be at most %2$s.', 'skm-events' ), $label, (string) $field['max'] );
				}
				if ( ( $field['step'] ?? '' ) !== 'any' && floor( (float) $value ) !== (float) $value ) {
					/* translators: %s: field label */
					return sprintf( __( '%s must be a whole number.', 'skm-events' ), $label );
				}
				return '';
			case 'date_picker':
				/* translators: %s: field label */
				return self::date( $value ) === '' ? sprintf( __( '%s is not a valid date.', 'skm-events' ), $label ) : '';
			case 'date_time_picker':
				/* translators: %s: field label */
				return self::datetime( $value ) === '' ? sprintf( __( '%s is not a valid date and time.', 'skm-events' ), $label ) : '';
			case 'select':
				$choices = Fields::choices( $field );
				/* translators: %s: field label */
				return ( $choices !== [] && ! isset( $choices[ (string) $value ] ) ) ? sprintf( __( '%s has an unknown choice.', 'skm-events' ), $label ) : '';
			case 'checkbox':
				$choices = Fields::choices( $field );
				foreach ( (array) $value as $v ) {
					if ( $choices !== [] && ! isset( $choices[ (string) $v ] ) ) {
						/* translators: %s: field label */
						return sprintf( __( '%s has an unknown choice.', 'skm-events' ), $label );
					}
				}
				return '';
			case 'email':
				/* translators: %s: field label */
				return ( function_exists( 'is_email' ) && ! is_email( (string) $value ) ) ? sprintf( __( '%s is not a valid email address.', 'skm-events' ), $label ) : '';
			case 'color_picker':
				/* translators: %s: field label */
				return preg_match( '/^#([0-9a-f]{3}){1,2}$/iD', (string) $value ) ? '' : sprintf( __( '%s must be a hex colour such as #1a73e8.', 'skm-events' ), $label );
		}
		return '';
	}

	/**
	 * A strict calendar date: 'Y-m-d' or 'Ymd' that names a real day, returned
	 * as 'Y-m-d'; '' for anything else (including 2026-02-30 and arrays).
	 *
	 * @param mixed $value
	 */
	public static function date( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$s = trim( (string) $value );
		// Fully separated or fully compact — never a mix such as 2026-1007.
		if ( ! preg_match( '/^(?|(\d{4})-(\d{2})-(\d{2})|(\d{4})(\d{2})(\d{2}))$/D', $s, $m ) ) {
			return '';
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}

	/**
	 * A strict date-time: 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-dTH:i(:s)' (an HTML
	 * datetime-local value) or a bare date (midnight), returned as
	 * 'Y-m-d H:i:s'; '' for anything else.
	 *
	 * @param mixed $value
	 */
	public static function datetime( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$s = trim( (string) $value );
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/D', $s, $m ) ) {
			return '';
		}
		if ( self::date( $m[1] ) === '' ) {
			return '';
		}
		$h   = (int) ( $m[2] ?? 0 );
		$min = (int) ( $m[3] ?? 0 );
		$sec = (int) ( $m[4] ?? 0 );
		if ( $h > 23 || $min > 59 || $sec > 59 ) {
			return '';
		}
		return sprintf( '%s %02d:%02d:%02d', $m[1], $h, $min, $sec );
	}

	/**
	 * Read-side fallback for a stored date that is not in the canonical form
	 * (e.g. "2026/11/02 18:00", fractional seconds, an ISO string with an
	 * offset). Earlier versions parsed stored dates leniently, so a value they
	 * showed is still shown; editors and validate() stay strict. Needs a 4-digit
	 * year so words ("tomorrow") and bare numbers are never taken as dates, and
	 * an impossible day (2026-02-30) is missing — PHP would silently roll it to
	 * March 2, which can hide an event or end its recurrence early.
	 * Returns the stored wall-clock time as 'Y-m-d H:i:s', or ''.
	 *
	 * @param mixed $value
	 */
	private static function lenient_datetime( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/\d{4}/', $value ) || is_numeric( trim( $value ) ) ) {
			return '';
		}
		if ( preg_match( '#\b(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})\b#', $value, $m ) && ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		try {
			return ( new \DateTimeImmutable( trim( $value ) ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	// -------------------------------------------------------------- internals

	/** @return array<string,mixed>|null */
	private static function post_field( int $post_id, string $name ): ?array {
		$type = get_post_type( $post_id );
		return is_string( $type ) ? Fields::find( $type, $name ) : null;
	}

	/**
	 * @param array<string,mixed>|null $field
	 * @return array{0:mixed}|null
	 */
	private static function read( string $type, int $id, string $name, ?array $field ): ?array {
		$rows = self::raw_get( $type, $id, $name );
		if ( $rows === [] ) {
			return null;
		}
		if ( $field === null ) {
			// Not one of ours (e.g. a theme field read through Helpers): the
			// historical rule — blank means missing.
			$raw = $rows[0];
			return ( $raw === '' || $raw === null ) ? null : [ $raw ];
		}
		if ( $field['type'] === 'repeater' && ! is_array( $rows[0] ) ) {
			return self::read_repeater( $type, $id, $name, $field, $rows[0] );
		}
		return self::format( $field, $rows[0] );
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $count
	 * @return array{0:list<array<string,mixed>>}|null
	 */
	private static function read_repeater( string $type, int $id, string $name, array $field, $count ): ?array {
		if ( ! is_numeric( $count ) ) {
			return null;
		}
		$rows = [];
		for ( $i = 0, $n = max( 0, (int) $count ); $i < $n; $i++ ) {
			$row = [];
			foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
				$raw   = self::raw_get( $type, $id, $name . '_' . $i . '_' . $sub['name'] );
				$found = $raw === [] ? null : self::format( $sub, $raw[0] );
				$row[ $sub['name'] ] = $found === null ? self::empty_value( $sub ) : $found[0];
			}
			$rows[] = $row;
		}
		return [ $rows ];
	}

	/**
	 * @param array<string,mixed> $field
	 * @param array<mixed>        $row  keyed by sub-field name or key
	 * @return array<string,mixed>
	 */
	private static function format_row( array $field, array $row ): array {
		$out = [];
		foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
			$raw   = $row[ $sub['name'] ] ?? $row[ $sub['key'] ] ?? null;
			$found = $raw === null ? null : self::format( $sub, $raw );
			$out[ $sub['name'] ] = $found === null ? self::empty_value( $sub ) : $found[0];
		}
		return $out;
	}

	/** The value a sub-field has in a row that never stored it. @param array<string,mixed> $sub */
	private static function empty_value( array $sub ) {
		return match ( (string) $sub['type'] ) {
			'true_false' => false,
			'checkbox'   => [],
			default      => isset( $sub['default_value'] ) ? $sub['default_value'] : '',
		};
	}

	/**
	 * @param array<string,mixed>|null $field
	 * @param mixed                    $value
	 */
	private static function write( string $type, int $id, string $name, ?array $field, $value ): bool {
		if ( $field !== null && $field['type'] === 'repeater' ) {
			return self::write_repeater( $type, $id, $name, $field, $value );
		}
		$stored = $field !== null ? self::to_storage( $field, $value ) : $value;
		$ok     = self::raw_set( $type, $id, $name, $stored );
		if ( $field !== null ) {
			self::ensure_reference( $type, $id, $name, (string) $field['key'] );
		}
		return $ok;
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $value list of rows keyed by sub-field name (or key)
	 */
	private static function write_repeater( string $type, int $id, string $name, array $field, $value ): bool {
		$rows = [];
		foreach ( is_array( $value ) ? $value : [] as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = $row;
			}
		}
		$old = self::raw_get( $type, $id, $name );
		$was = ( $old !== [] && is_numeric( $old[0] ) ) ? (int) $old[0] : 0;
		$ok  = true;
		foreach ( $rows as $i => $row ) {
			foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
				$v   = $row[ $sub['name'] ] ?? $row[ $sub['key'] ] ?? '';
				$key = $name . '_' . $i . '_' . $sub['name'];
				$ok  = self::raw_set( $type, $id, $key, self::to_storage( $sub, $v ) ) && $ok;
				self::ensure_reference( $type, $id, $key, (string) $sub['key'] );
			}
		}
		// Drop rows the new value no longer has, as ACF does.
		for ( $i = count( $rows ); $i < $was; $i++ ) {
			foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
				self::raw_delete( $type, $id, $name . '_' . $i . '_' . $sub['name'] );
				self::raw_delete( $type, $id, '_' . $name . '_' . $i . '_' . $sub['name'] );
			}
		}
		$ok = self::raw_set( $type, $id, $name, (string) count( $rows ) ) && $ok;
		self::ensure_reference( $type, $id, $name, (string) $field['key'] );
		return $ok;
	}

	/** @param array<string,mixed>|null $field */
	private static function remove( string $type, int $id, string $name, ?array $field ): void {
		if ( $field !== null && $field['type'] === 'repeater' ) {
			$old = self::raw_get( $type, $id, $name );
			$was = ( $old !== [] && is_numeric( $old[0] ) ) ? (int) $old[0] : 0;
			for ( $i = 0; $i < $was; $i++ ) {
				foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
					self::raw_delete( $type, $id, $name . '_' . $i . '_' . $sub['name'] );
					self::raw_delete( $type, $id, '_' . $name . '_' . $i . '_' . $sub['name'] );
				}
			}
		}
		self::raw_delete( $type, $id, $name );
		self::raw_delete( $type, $id, '_' . $name );
	}

	/** Add the _{name} -> field key row ACF resolves fields by, unless one exists. */
	private static function ensure_reference( string $type, int $id, string $name, string $key ): void {
		if ( $key !== '' && self::raw_get( $type, $id, '_' . $name ) === [] ) {
			self::raw_set( $type, $id, '_' . $name, $key );
		}
	}

	/**
	 * The wp_options name for a setting or its reference row, as ACF names them:
	 * 'cache_ttl' -> 'options_cache_ttl', '_cache_ttl' -> '_options_cache_ttl'.
	 */
	private static function option_key( string $name ): string {
		return $name !== '' && $name[0] === '_'
			? '_' . Fields::OPTION_PREFIX . substr( $name, 1 )
			: Fields::OPTION_PREFIX . $name;
	}

	/** @return list<mixed> stored values for the key; [] when there are none */
	private static function raw_get( string $type, int $id, string $name ): array {
		if ( $type === 'option' ) {
			$missing = new \stdClass();
			$value   = get_option( self::option_key( $name ), $missing );
			return $value === $missing ? [] : [ $value ];
		}
		$values = get_metadata( $type, $id, $name, false );
		return is_array( $values ) ? array_values( $values ) : [];
	}

	/** @param mixed $value */
	private static function raw_set( string $type, int $id, string $name, $value ): bool {
		if ( $type === 'option' ) {
			$key = self::option_key( $name );
			return update_option( $key, $value ) || get_option( $key ) === $value;
		}
		// update_metadata() unslashes; slash so backslashes in values survive.
		$result = update_metadata( $type, $id, $name, wp_slash( $value ) );
		if ( $result !== false ) {
			return true;
		}
		// false also means "unchanged": confirm against what is stored.
		$now = self::raw_get( $type, $id, $name );
		return $now !== [] && $now[0] == $value; // phpcs:ignore Universal.Operators.StrictComparisons -- meta round-trips ints as strings
	}

	private static function raw_delete( string $type, int $id, string $name ): void {
		if ( $type === 'option' ) {
			delete_option( self::option_key( $name ) );
			return;
		}
		delete_metadata( $type, $id, $name );
	}

	/** @param mixed $value */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			return $value !== [];
		}
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		return in_array( strtolower( trim( (string) $value ) ), [ '1', 'true', 'on', 'yes' ], true )
			|| ( is_numeric( $value ) && (float) $value != 0 ); // phpcs:ignore Universal.Operators.StrictComparisons
	}

	/**
	 * @param mixed $value
	 * @return list<string>
	 */
	private static function string_list( $value ): array {
		if ( is_scalar( $value ) ) {
			$value = (string) $value === '' ? [] : [ (string) $value ];
		}
		if ( ! is_array( $value ) ) {
			return [];
		}
		$out = [];
		foreach ( $value as $v ) {
			if ( is_scalar( $v ) && (string) $v !== '' ) {
				$out[] = (string) $v;
			}
		}
		return $out;
	}

	/**
	 * Positive, de-duplicated post IDs from an ID, a list, or WP_Post objects.
	 *
	 * @param mixed $value
	 * @return list<int>
	 */
	private static function id_list( $value ): array {
		if ( ! is_array( $value ) ) {
			$value = ( $value === '' || $value === null || $value === false ) ? [] : [ $value ];
		}
		$out = [];
		foreach ( $value as $v ) {
			$id = is_object( $v ) ? (int) ( $v->ID ?? 0 ) : ( is_numeric( $v ) ? (int) $v : 0 );
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * The image array ACF's image field returned (return_format 'array'), built
	 * from core APIs. null when the attachment no longer exists.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function attachment( int $id ): ?array {
		if ( ! function_exists( 'wp_get_attachment_url' ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $id );
		if ( ! $url ) {
			return null;
		}
		$meta  = wp_get_attachment_metadata( $id );
		$sizes = [];
		foreach ( (array) get_intermediate_image_sizes() as $size ) {
			$src = wp_get_attachment_image_src( $id, $size );
			if ( $src ) {
				$sizes[ $size ]             = $src[0];
				$sizes[ $size . '-width' ]  = (int) $src[1];
				$sizes[ $size . '-height' ] = (int) $src[2];
			}
		}
		return [
			'ID'       => $id,
			'id'       => $id,
			'title'    => get_the_title( $id ),
			'url'      => $url,
			'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'width'    => is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0,
			'height'   => is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0,
			'sizes'    => $sizes,
		];
	}
}
