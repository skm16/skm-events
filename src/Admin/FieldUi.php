<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\Links;

/**
 * Native controls for SKM Events fields, generated from the Fields definitions
 * and shared by the post editors, the settings screen and the category colour
 * form — so every field is drawn, read back and validated one way.
 *
 * row() prints a labelled control for an ACF-shaped field plus a hidden
 * skm_rendered[] marker; collect() reads back ONLY the marked fields. A field a
 * screen did not draw (hidden, added by a later version, or simply not on that
 * form) is therefore never overwritten with an empty value.
 *
 * Opening and saving a screen never changes a value the editor did not touch.
 * A submitted value identical to the stored one (also inside a repeater) is
 * kept exactly as stored — not re-cleaned, so ACF-era HTML in a note or a
 * zoommtg:// join link survives, and not re-judged, so an imported timezone
 * such as 'UTC+8', an impossible date or a number above a newer maximum is
 * shown as "(current value)" or raw and kept unless the editor replaces it.
 * Only values the editor actually changed are cleaned and validated.
 *
 * Errors are flashed to a short-lived per-user transient and shown after the
 * save: as admin notices on classic screens, or fetched by skm-admin.js and
 * shown as block-editor notices (that editor does not display admin_notices).
 */
final class FieldUi {

	/** POST array holding the field values. */
	public const INPUT = 'skm_fields';

	/** POST list of the field names a form drew. */
	public const RENDERED = 'skm_rendered';

	/** Types that are a group of inputs, labelled as a group rather than by <label for>. */
	private const GROUPS = [ 'checkbox', 'repeater', 'image' ];

	/** Types whose unreadable stored value is shown raw (in a text box) rather than as blank. */
	private const RAW_FALLBACK = [ 'number', 'date_picker', 'date_time_picker', 'image' ];

	/** Sub-field types ignored when deciding whether a repeater row was left blank. */
	private const NOT_CONTENT = [ 'true_false', 'select', 'checkbox' ];

	/** @var array<string,array<int,string>> post choices per user and post-type list, built once per request */
	private static array $posts = [];

	// ------------------------------------------------------------- rendering

	/**
	 * One labelled field: label, control, instructions and any error.
	 *
	 * @param array<string,mixed> $field a Fields definition
	 * @param mixed               $value as FieldStore reads it; null when missing
	 * @param array{stored?:callable(string):mixed,error?:string} $args
	 *        stored: a raw stored value by storage key, null when none (the same
	 *        callable collect() takes) — lets a value the normal control cannot
	 *        show be shown raw and kept; error: a message from the last save
	 */
	public static function row( array $field, $value, array $args = [] ): void {
		$type   = (string) $field['type'];
		$name   = (string) $field['name'];
		$id     = self::id( $field, 'skm-f-' . $name );
		$error  = (string) ( $args['error'] ?? '' );
		$stored = $args['stored'] ?? null;
		$rows   = $type === 'repeater' && is_callable( $stored ) ? self::stored_rows( $field, $stored ) : [];
		$shown  = $type === 'repeater' ? null : self::legacy( $field, $value, is_callable( $stored ) ? $stored( $name ) : null );
		$legacy = $shown !== null;
		if ( $legacy ) {
			$value = $shown;
		} elseif ( $value === null ) {
			$value = self::initial( $field );
		}

		$describe = [];
		if ( ! empty( $field['instructions'] ) ) {
			$describe[] = $id . '-desc';
		}
		if ( $legacy ) {
			$describe[] = $id . '-note';
		}
		if ( $error !== '' ) {
			$describe[] = $id . '-err';
		}
		$aria = [
			'aria-describedby' => implode( ' ', $describe ),
			'aria-required'    => empty( $field['required'] ) ? '' : 'true',
			'aria-invalid'     => $error === '' ? '' : 'true',
		];
		$group = self::is_group( $field );
		if ( $group ) {
			$aria['aria-labelledby'] = $id . '-label';
		}

		printf(
			'<div class="skm-field skm-field--%1$s%2$s" data-type="%1$s" data-key="%3$s" data-name="%4$s"%5$s>',
			esc_attr( $type ),
			$error !== '' ? ' skm-field--error' : '',
			esc_attr( (string) $field['key'] ),
			esc_attr( $name ),
			self::conditions( $field )
		);
		echo '<div class="skm-field__label">';
		$label = esc_html( (string) $field['label'] ) . ( empty( $field['required'] ) ? '' : ' <span class="skm-required" aria-hidden="true">*</span>' );
		if ( $group ) {
			printf( '<span class="skm-field__label-text" id="%s">%s</span>', esc_attr( $id . '-label' ), $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
		} else {
			printf( '<label for="%s">%s</label>', esc_attr( $id ), $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
		}
		echo '</div><div class="skm-field__control">';
		if ( $type === 'repeater' ) {
			self::repeater( $field, is_array( $value ) ? $value : [], $id, self::attrs( $aria ), $rows );
		} else {
			self::control( $field, $value, self::INPUT . '[' . $name . ']', $id, $aria, $legacy );
		}
		if ( ! empty( $field['instructions'] ) ) {
			printf( '<p class="description" id="%s">%s</p>', esc_attr( $id . '-desc' ), wp_kses_post( (string) $field['instructions'] ) );
		}
		if ( $legacy ) {
			self::note( $id, (string) $value );
		}
		if ( $error !== '' ) {
			printf( '<p class="skm-field__error" id="%s">%s</p>', esc_attr( $id . '-err' ), esc_html( $error ) );
		}
		echo '</div>';
		printf( '<input type="hidden" name="%s[]" value="%s">', esc_attr( self::RENDERED ), esc_attr( $name ) );
		echo '</div>';
	}

	/**
	 * The input(s) for one field, without label or wrapper.
	 *
	 * @param array<string,mixed>  $field
	 * @param mixed                $value  display value (already resolved; never null)
	 * @param string               $name   input name, e.g. skm_fields[start_at]
	 * @param array<string,string> $aria   attributes for the control (empty ones are skipped)
	 * @param bool                 $legacy the value is an unreadable stored value, shown raw
	 */
	public static function control( array $field, $value, string $name, string $id, array $aria = [], bool $legacy = false ): void {
		$type  = (string) $field['type'];
		$attrs = self::attrs( $aria );
		if ( $legacy && $type !== 'image' ) {
			$type = 'text';
		}
		switch ( $type ) {
			case 'true_false':
				// The hidden 0 is what an unchecked box submits, so switching it off saves false.
				printf(
					'<input type="hidden" name="%1$s" value="0"><input type="checkbox" id="%2$s" name="%1$s" value="1"%3$s%4$s>',
					esc_attr( $name ),
					esc_attr( $id ),
					checked( (bool) $value, true, false ),
					$attrs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by attrs()
				);
				return;

			case 'date_time_picker':
				printf( '<input type="datetime-local" id="%s" name="%s" value="%s"%s%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( self::local_datetime( $value ) ), self::seconds( $value ) ? ' step="1"' : '', $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return;

			case 'date_picker':
				printf( '<input type="date" id="%s" name="%s" value="%s"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( FieldStore::date( $value ) ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return;

			case 'number':
				printf(
					'<input type="number" class="small-text" id="%s" name="%s" value="%s"%s%s step="%s"%s>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( is_scalar( $value ) ? (string) $value : '' ),
					isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '',
					isset( $field['max'] ) ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : '',
					esc_attr( (string) ( $field['step'] ?? '1' ) ),
					$attrs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				if ( ! empty( $field['append'] ) ) {
					printf( ' <span class="skm-field__append">%s</span>', esc_html( (string) $field['append'] ) );
				}
				return;

			case 'select':
				self::select( $field, is_scalar( $value ) ? (string) $value : '', $name, $id, $attrs );
				return;

			case 'checkbox':
				self::checkboxes( $field, (array) $value, $name, $id, $attrs );
				return;

			case 'post_object':
				self::posts( $field, $value, $name, $id, $attrs );
				return;

			case 'image':
				self::image( $field, $value, $name, $id, $attrs );
				return;

			case 'color_picker':
				printf( '<input type="text" class="skm-color" id="%s" name="%s" value="%s" maxlength="7"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( is_scalar( $value ) ? (string) $value : '' ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return;

			case 'textarea':
				printf( '<textarea class="large-text" id="%s" name="%s" rows="%d"%s>%s</textarea>', esc_attr( $id ), esc_attr( $name ), (int) ( $field['rows'] ?? 4 ), $attrs, esc_textarea( is_scalar( $value ) ? (string) $value : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return;

			case 'wysiwyg':
				wp_editor(
					is_scalar( $value ) ? (string) $value : '',
					$id,
					[
						'textarea_name' => $name,
						'textarea_rows' => 8,
						'teeny'         => true,
						'media_buttons' => false,
					]
				);
				return;

			case 'repeater':
				self::repeater( $field, is_array( $value ) ? $value : [], $id, $attrs, [] );
				return;

			default: // text, url, email
				$input = in_array( $type, [ 'url', 'email' ], true ) ? $type : 'text';
				$hint  = ! empty( $field['blank_default'] ) && isset( $field['default_value'] ) ? ' placeholder="' . esc_attr( (string) $field['default_value'] ) . '"' : '';
				printf( '<input type="%s" class="regular-text" id="%s" name="%s" value="%s"%s%s>', esc_attr( $input ), esc_attr( $id ), esc_attr( $name ), esc_attr( is_scalar( $value ) ? (string) $value : '' ), $hint, $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	// --------------------------------------------------------------- reading

	/**
	 * Read the fields a form drew from a request, sanitized per type and
	 * validated (FieldStore::validate() plus relation checks).
	 *
	 * @param array<string,array<string,mixed>> $fields  the scope's fields (Fields::fields())
	 * @param array<string,mixed>               $request the UNSLASHED POST data
	 * @param callable(string):mixed            $stored  a raw stored value by storage key (a field
	 *                                                   name, or a repeater's {name}_{i}_{sub});
	 *                                                   null when none
	 * @return array{values:array<string,mixed>,errors:array<string,string>}
	 *         values to persist (only valid ones) and messages for the rest
	 */
	public static function collect( array $fields, array $request, callable $stored ): array {
		$names  = is_array( $request[ self::RENDERED ] ?? null ) ? $request[ self::RENDERED ] : [];
		$input  = is_array( $request[ self::INPUT ] ?? null ) ? $request[ self::INPUT ] : [];
		$values = [];
		$errors = [];
		foreach ( array_unique( array_map( 'strval', array_filter( $names, 'is_scalar' ) ) ) as $name ) {
			$field = $fields[ $name ] ?? null;
			if ( $field === null || ! empty( $field['hidden'] ) ) {
				continue; // unknown, or a setting no screen offers: never written from a form
			}
			$in = $input[ $name ] ?? null;
			if ( $field['type'] === 'repeater' ) {
				$old   = self::stored_rows( $field, $stored );
				$value = self::sanitize_rows( $field, $in, $old );
			} else {
				$old = $stored( $name );
				if ( self::same( $in, $old ) ) {
					continue; // left exactly as stored: nothing to write, nothing to re-clean or re-judge
				}
				$value = self::sanitize( $field, $in );
			}
			$error = self::check( $field, $value, $old );
			if ( $error === '' ) {
				$values[ $name ] = $value;
			} else {
				$errors[ $name ] = $error;
			}
		}
		return [ 'values' => $values, 'errors' => $errors ];
	}

	// ---------------------------------------------------------------- notices

	/**
	 * Remember a save's errors for the current user until the next screen shows
	 * them. An empty list clears older ones.
	 *
	 * @param array<string,string> $errors field name => message
	 */
	public static function flash( string $context, array $errors ): void {
		$key = self::notice_key( $context );
		if ( $errors === [] ) {
			delete_transient( $key );
			return;
		}
		$list = [];
		foreach ( $errors as $field => $message ) {
			$list[] = [ 'field' => (string) $field, 'message' => (string) $message ];
		}
		set_transient( $key, $list, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Return and forget the current user's flashed errors.
	 *
	 * @return list<array{field:string,message:string}>
	 */
	public static function take( string $context ): array {
		$key  = self::notice_key( $context );
		$list = get_transient( $key );
		if ( $list !== false ) {
			delete_transient( $key );
		}
		return is_array( $list ) ? array_values( $list ) : [];
	}

	/** @param list<array{field:string,message:string}> $list */
	public static function notice( array $list, string $intro ): void {
		if ( $list === [] ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $intro ) . '</p><ul class="skm-notice-list">';
		foreach ( $list as $item ) {
			echo '<li>' . esc_html( (string) ( $item['message'] ?? '' ) ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * The admin stylesheet and script, on the screens that draw fields.
	 *
	 * @param array<string,mixed> $data  extra SKM_ADMIN settings for the script
	 * @param list<string>        $deps  extra script dependencies (wp-color-picker)
	 */
	public static function enqueue( array $data = [], array $deps = [] ): void {
		wp_enqueue_style( 'skm-events-admin', SKM_EVENTS_URL . 'assets/css/skm-admin.css', in_array( 'wp-color-picker', $deps, true ) ? [ 'wp-color-picker' ] : [], SKM_EVENTS_VERSION );
		wp_enqueue_script( 'skm-events-admin', SKM_EVENTS_URL . 'assets/js/skm-admin.js', $deps, SKM_EVENTS_VERSION, true );
		wp_localize_script(
			'skm-events-admin',
			'SKM_ADMIN',
			$data + [
				'i18n' => [
					/* translators: %s: field label, e.g. Venues */
					'filter'     => __( 'Filter %s', 'skm-events' ),
					'filterHint' => __( 'Type to filter…', 'skm-events' ),
					/* translators: %d: row number */
					'rowUp'      => __( 'Move row %d up', 'skm-events' ),
					/* translators: %d: row number */
					'rowDown'    => __( 'Move row %d down', 'skm-events' ),
					/* translators: %d: row number */
					'rowRemove'  => __( 'Remove row %d', 'skm-events' ),
					'useImage'   => __( 'Use this image', 'skm-events' ),
					'expired'    => __( 'This page has expired, so the details below may not have been saved. Reload the page and check them.', 'skm-events' ),
				],
			]
		);
	}

	// -------------------------------------------------------------- internals

	/** @param array<string,mixed> $field */
	private static function is_group( array $field ): bool {
		return in_array( $field['type'], self::GROUPS, true ) || ( $field['type'] === 'post_object' && ! empty( $field['multiple'] ) );
	}

	/** A wp_editor() id may hold only lowercase letters and underscores. @param array<string,mixed> $field */
	private static function id( array $field, string $id ): string {
		return $field['type'] === 'wysiwyg' ? str_replace( '-', '_', $id ) : $id;
	}

	/**
	 * What a control shows when nothing is stored: the field's default, except
	 * blank_default text, which shows its default as a placeholder instead.
	 *
	 * @param array<string,mixed> $field
	 */
	private static function initial( array $field ) {
		switch ( $field['type'] ) {
			case 'true_false':
				return ! empty( $field['default_value'] );
			case 'checkbox':
			case 'repeater':
				return [];
			case 'post_object':
				return empty( $field['multiple'] ) ? '' : [];
		}
		return empty( $field['blank_default'] ) ? (string) ( $field['default_value'] ?? '' ) : '';
	}

	/**
	 * A stored value the normal control would show wrongly — unreadable (an
	 * impossible date, "40,7128" in a number box) or outside today's rules (a
	 * number above a newer maximum, which the browser would refuse to submit,
	 * blocking the whole form) — as the raw text to show instead, so it is
	 * kept unless the editor changes it. null when the normal control fits.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value as FieldStore reads it (null or '' when unreadable)
	 * @param mixed               $raw   as stored
	 */
	private static function legacy( array $field, $value, $raw ): ?string {
		if ( ! in_array( $field['type'], self::RAW_FALLBACK, true ) ) {
			return null;
		}
		if ( $value === null || $value === '' ) {
			return is_scalar( $raw ) && trim( (string) $raw ) !== '' ? trim( (string) $raw ) : null;
		}
		if ( $field['type'] === 'number' && is_scalar( $value ) && FieldStore::validate( $field, trim( (string) $value ) ) !== '' ) {
			return trim( (string) $value );
		}
		return null;
	}

	private static function note( string $id, string $value ): void {
		printf(
			'<p class="description skm-field__note" id="%s">%s</p>',
			esc_attr( $id . '-note' ),
			/* translators: %s: the stored value */
			esc_html( sprintf( __( 'The stored value “%s” is not one this field accepts now. It is kept unless you change it.', 'skm-events' ), $value ) )
		);
	}

	/**
	 * Whether a submitted value is the stored one as the form showed it (the
	 * browser sends textarea line breaks as CRLF and drops a leading one). A
	 * blank stored value never counts, so a required field left blank is
	 * still reported.
	 *
	 * @param mixed $in  submitted
	 * @param mixed $old stored
	 */
	private static function same( $in, $old ): bool {
		if ( ! is_scalar( $in ) || ! is_scalar( $old ) ) {
			return false;
		}
		$plain = static fn( $v ) => trim( str_replace( [ "\r\n", "\r" ], "\n", (string) $v ) );
		return $plain( $old ) !== '' && $plain( $in ) === $plain( $old );
	}

	/**
	 * The stored value a submitted repeater sub-value equals, if any — any row,
	 * since rows can be reordered — so it is kept exactly as stored.
	 *
	 * @param mixed       $in
	 * @param list<mixed> $stored the sub-field's raw values across the stored rows
	 */
	private static function kept( $in, array $stored ): ?string {
		foreach ( $stored as $old ) {
			if ( self::same( $in, $old ) ) {
				return (string) $old;
			}
		}
		return null;
	}

	/**
	 * A repeater's stored rows as raw sub-values, in ACF's layout ({name} = row
	 * count, {name}_{i}_{sub} = value), read through the screen's $stored.
	 *
	 * @param array<string,mixed>    $field
	 * @param callable(string):mixed $stored
	 * @return list<array<string,mixed>>
	 */
	private static function stored_rows( array $field, callable $stored ): array {
		$name  = (string) $field['name'];
		$count = $stored( $name );
		$rows  = [];
		for ( $i = 0, $n = is_numeric( $count ) ? max( 0, (int) $count ) : 0; $i < $n; $i++ ) {
			foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
				$rows[ $i ][ $sub['name'] ] = $stored( $name . '_' . $i . '_' . $sub['name'] );
			}
		}
		return $rows;
	}

	/** @param array<string,mixed> $field */
	private static function conditions( array $field ): string {
		if ( empty( $field['conditional_logic'] ) || ! is_array( $field['conditional_logic'] ) ) {
			return '';
		}
		return ' data-conditions="' . esc_attr( (string) wp_json_encode( $field['conditional_logic'] ) ) . '"';
	}

	/** @param array<string,string> $attrs */
	private static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $k => $v ) {
			if ( $v !== '' ) {
				$out .= ' ' . $k . '="' . esc_attr( $v ) . '"';
			}
		}
		return $out;
	}

	/** 'Y-m-d H:i:s' -> the value a datetime-local input takes ('Y-m-d\TH:i', seconds only when set). @param mixed $value */
	private static function local_datetime( $value ): string {
		$d = FieldStore::datetime( $value );
		if ( $d === '' ) {
			return '';
		}
		return substr( $d, 0, 10 ) . 'T' . ( self::seconds( $d ) ? substr( $d, 11, 8 ) : substr( $d, 11, 5 ) );
	}

	/** Whether a stored time carries seconds (kept, so re-saving does not round it). @param mixed $value */
	private static function seconds( $value ): bool {
		$d = FieldStore::datetime( $value );
		return $d !== '' && substr( $d, 17, 2 ) !== '00';
	}

	/** @param array<string,mixed> $field */
	private static function select( array $field, string $current, string $name, string $id, string $attrs ): void {
		$choices = Fields::choices( $field );
		printf( '<select id="%s" name="%s"%s>', esc_attr( $id ), esc_attr( $name ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( ! empty( $field['allow_null'] ) ) {
			echo '<option value="">' . esc_html__( '— Not set —', 'skm-events' ) . '</option>';
		}
		if ( $current !== '' && ! isset( $choices[ $current ] ) ) {
			/* translators: %s: a stored value that is not one of the choices */
			printf( '<option value="%s" selected>%s</option>', esc_attr( $current ), esc_html( sprintf( __( '%s (current value)', 'skm-events' ), $current ) ) );
		}
		foreach ( $choices as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $key ), selected( $current, (string) $key, false ), esc_html( (string) $label ) );
		}
		echo '</select>';
	}

	/**
	 * @param array<string,mixed> $field
	 * @param array<mixed>        $current
	 */
	private static function checkboxes( array $field, array $current, string $name, string $id, string $attrs ): void {
		$current = array_map( 'strval', $current );
		$choices = Fields::choices( $field );
		foreach ( $current as $value ) {
			if ( ! isset( $choices[ $value ] ) ) {
				/* translators: %s: a stored value that is not one of the choices */
				$choices[ $value ] = sprintf( __( '%s (current value)', 'skm-events' ), $value );
			}
		}
		printf( '<div class="skm-checks" id="%s" role="group"%s>', esc_attr( $id ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $choices as $key => $label ) {
			printf(
				'<label class="skm-check"><input type="checkbox" name="%s[]" value="%s"%s> %s</label>',
				esc_attr( $name ),
				esc_attr( (string) $key ),
				checked( in_array( (string) $key, $current, true ), true, false ),
				esc_html( (string) $label )
			);
		}
		echo '</div>';
	}

	/**
	 * A relation: a <select> for one post, a filterable checkbox list for several.
	 * Lists every post of the type the current user may read (sites have 500+
	 * venues; skm-admin.js adds a filter box), plus anything already selected
	 * whatever its status, so opening and saving never drops a relation — one
	 * the user may not read is shown by number only, never by title.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value
	 */
	private static function posts( array $field, $value, string $name, string $id, string $attrs ): void {
		$selected = array_values( array_filter( array_map( 'intval', is_array( $value ) ? $value : [ $value ] ), static fn( int $v ) => $v > 0 ) );
		$choices  = self::post_choices( array_map( 'strval', (array) ( $field['post_type'] ?? [] ) ), $selected );
		$label    = (string) $field['label'];

		if ( empty( $field['multiple'] ) ) {
			printf( '<select id="%s" name="%s" data-skm-filter="%s"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( $label ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<option value="">' . esc_html__( '— Not set —', 'skm-events' ) . '</option>';
			foreach ( $choices as $post_id => $title ) {
				printf( '<option value="%d"%s>%s</option>', (int) $post_id, selected( in_array( $post_id, $selected, true ), true, false ), esc_html( $title ) );
			}
			echo '</select>';
			return;
		}

		// Selected first, so the current choices are visible without scrolling.
		$ordered = [];
		foreach ( $selected as $post_id ) {
			$ordered[ $post_id ] = $choices[ $post_id ];
		}
		$ordered += $choices;
		printf( '<div class="skm-checklist" id="%s" role="group" data-skm-filter="%s"%s><ul>', esc_attr( $id ), esc_attr( $label ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $ordered as $post_id => $title ) {
			printf(
				'<li><label><input type="checkbox" name="%s[]" value="%d"%s> %s</label></li>',
				esc_attr( $name ),
				(int) $post_id,
				checked( in_array( $post_id, $selected, true ), true, false ),
				esc_html( $title )
			);
		}
		echo '</ul></div>';
	}

	/**
	 * Selectable posts of the given types, id => label, A–Z. One light query per
	 * type list per request (ID, title and status only).
	 *
	 * Only posts the current user may read are offered: published ones, plus
	 * drafts, scheduled and private posts only where read_post allows (their
	 * own, or all for Editors and Administrators). A Contributor or Author must
	 * not see — or link, and so publish on the event page — another user's
	 * private venue or draft organizer. check() refuses the same on save.
	 *
	 * Venues are labelled with their address too: one organisation often has
	 * several venues under the same name, one per location.
	 *
	 * @param list<string> $types
	 * @param list<int>    $selected always included, whatever their status
	 * @return array<int,string>
	 */
	private static function post_choices( array $types, array $selected ): array {
		global $wpdb;
		$key = get_current_user_id() . ':' . implode( ',', $types );
		if ( ! isset( self::$posts[ $key ] ) ) {
			self::$posts[ $key ] = [];
			if ( $types !== [] ) {
				$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
				$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT ID, post_title, post_status, post_type, post_password FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status IN ('publish','future','draft','pending','private') ORDER BY post_title ASC, ID ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only
						$types
					)
				);
				if ( in_array( Fields::VENUE, $types, true ) ) {
					update_meta_cache( 'post', array_map( 'intval', array_column( $rows, 'ID' ) ) ); // one query for every venue's address
				}
				// The capability checks below load each post they ask about; load
				// those few (unpublished, or with a password) in one query.
				$checked = array_filter( $rows, static fn( $row ) => $row->post_status !== 'publish' || (string) $row->post_password !== '' );
				_prime_post_caches( array_map( 'intval', array_column( $checked, 'ID' ) ), false, false );
				foreach ( $rows as $row ) {
					if ( $row->post_status === 'publish' || current_user_can( 'read_post', (int) $row->ID ) ) {
						self::$posts[ $key ][ (int) $row->ID ] = self::post_label( (int) $row->ID, (string) $row->post_title, (string) $row->post_status, self::place( $row ) );
					}
				}
			}
		}
		$out = self::$posts[ $key ];
		foreach ( $selected as $post_id ) {
			if ( isset( $out[ $post_id ] ) ) {
				continue;
			}
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				/* translators: %d: post ID */
				$out[ $post_id ] = sprintf( __( '#%d (no longer exists)', 'skm-events' ), $post_id );
			} elseif ( current_user_can( 'read_post', $post_id ) ) {
				$out[ $post_id ] = self::post_label( $post_id, $post->post_title, $post->post_status, self::place( $post ) );
			} else {
				/* translators: %d: post ID */
				$out[ $post_id ] = sprintf( __( '#%d (not available to you)', 'skm-events' ), $post_id );
			}
		}
		return $out;
	}

	/**
	 * A venue's street, city and state ('' for other post types, or none set).
	 * Left out when the venue has a password the user could not bypass by
	 * editing it, since the password is what keeps the address private.
	 * Read as stored (get_post_meta, primed by post_choices()), not through
	 * FieldStore, which would load every venue's post row one by one.
	 *
	 * @param object $post a posts row (ID, post_type, post_password)
	 */
	private static function place( object $post ): string {
		if ( $post->post_type !== Fields::VENUE || ( (string) $post->post_password !== '' && ! current_user_can( 'edit_post', (int) $post->ID ) ) ) {
			return '';
		}
		$parts = [];
		foreach ( [ 'address_1', 'city', 'state' ] as $name ) {
			$parts[] = Links::text( get_post_meta( (int) $post->ID, $name, true ) );
		}
		return implode( ', ', array_filter( $parts, 'strlen' ) );
	}

	private static function post_label( int $post_id, string $title, string $status, string $place = '' ): string {
		/* translators: %d: post ID */
		$title = $title !== '' ? $title : sprintf( __( '(no title) #%d', 'skm-events' ), $post_id );
		if ( $place !== '' ) {
			$title .= ' — ' . $place;
		}
		if ( $status === 'publish' ) {
			return $title;
		}
		$object = get_post_status_object( $status );
		return $title . ' — ' . ( $object ? (string) $object->label : $status );
	}

	/**
	 * An attachment picker (wp.media, via skm-admin.js) storing the ID.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value attachment ID, or the image array FieldStore returns
	 */
	private static function image( array $field, $value, string $name, string $id, string $attrs ): void {
		$attachment = is_array( $value ) ? (int) ( $value['ID'] ?? $value['id'] ?? 0 ) : absint( $value );
		$preview    = $attachment > 0 ? wp_get_attachment_image( $attachment, 'thumbnail' ) : '';
		if ( $attachment > 0 && $preview === '' ) {
			/* translators: %d: attachment ID */
			$preview = '<span class="skm-image__missing">' . esc_html( sprintf( __( 'Image #%d is no longer in the media library.', 'skm-events' ), $attachment ) ) . '</span>';
		}
		printf( '<div class="skm-image" id="%s" role="group" data-title="%s"%s>', esc_attr( $id ), esc_attr( (string) $field['label'] ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		printf( '<input type="hidden" class="skm-image__id" name="%s" value="%s">', esc_attr( $name ), $attachment > 0 ? (int) $attachment : '' );
		echo '<div class="skm-image__preview">' . $preview . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core image markup / escaped above
		echo '<p class="skm-js-only">';
		echo '<button type="button" class="button skm-image__choose">' . esc_html__( 'Select image', 'skm-events' ) . '</button> ';
		echo '<button type="button" class="button-link button-link-delete skm-image__remove"' . ( $attachment > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove image', 'skm-events' ) . '</button>';
		echo '</p></div>';
	}

	/**
	 * Repeater rows as a table. Without JavaScript: the existing rows, two blank
	 * rows to add to, and a Remove checkbox per row. skm-admin.js swaps those
	 * for Add / Move / Remove buttons and renumbers rows so the saved order is
	 * the displayed order.
	 *
	 * @param array<string,mixed>       $field
	 * @param list<array<string,mixed>> $rows  as FieldStore reads them
	 * @param list<array<string,mixed>> $raw   the same rows as stored (stored_rows())
	 */
	private static function repeater( array $field, array $rows, string $id, string $attrs, array $raw ): void {
		$name = (string) $field['name'];
		$subs = (array) ( $field['sub_fields'] ?? [] );
		printf( '<div class="skm-repeater" id="%s" role="group" data-name="%s"%s>', esc_attr( $id ), esc_attr( $name ), $attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<table class="skm-repeater__table widefat"><thead><tr><th scope="col" class="skm-repeater__num"><span class="screen-reader-text">' . esc_html__( 'Row', 'skm-events' ) . '</span></th>';
		foreach ( $subs as $sub ) {
			printf( '<th scope="col">%s%s</th>', esc_html( (string) $sub['label'] ), empty( $sub['required'] ) ? '' : ' <span class="skm-required" aria-hidden="true">*</span>' );
		}
		echo '<th scope="col" class="skm-repeater__actions"><span class="screen-reader-text">' . esc_html__( 'Actions', 'skm-events' ) . '</span></th></tr></thead><tbody>';
		$i = 0;
		foreach ( $rows as $row ) {
			self::repeater_row( $field, $id, (string) $i, is_array( $row ) ? $row : [], false, $raw[ $i ] ?? [] );
			++$i;
		}
		for ( $blank = 0; $blank < 2; $blank++ ) {
			self::repeater_row( $field, $id, (string) $i++, [], true, [] );
		}
		echo '</tbody></table><template class="skm-repeater__tpl">';
		self::repeater_row( $field, $id, '__i__', [], false, [] );
		echo '</template>';
		printf( '<p class="skm-js-only"><button type="button" class="button skm-repeater__add">%s</button></p>', esc_html( (string) ( $field['button_label'] ?? __( 'Add row', 'skm-events' ) ) ) );
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $field
	 * @param array<string,mixed> $row as FieldStore reads it
	 * @param array<string,mixed> $raw the same row as stored
	 */
	private static function repeater_row( array $field, string $id, string $i, array $row, bool $blank, array $raw ): void {
		$name = (string) $field['name'];
		$n    = is_numeric( $i ) ? (string) ( (int) $i + 1 ) : '';
		echo '<tr class="skm-repeater__row"' . ( $blank ? ' data-blank' : '' ) . '><td class="skm-repeater__num">' . esc_html( $n ) . '</td>';
		foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
			$sub_id = $id . '-' . $i . '-' . $sub['name'];
			$value  = array_key_exists( $sub['name'], $row ) ? $row[ $sub['name'] ] : self::initial( $sub );
			$shown  = self::legacy( $sub, $value, $raw[ $sub['name'] ] ?? null );
			$aria   = [
				'aria-describedby' => trim( ( empty( $sub['instructions'] ) ? '' : $sub_id . '-desc' ) . ( $shown === null ? '' : ' ' . $sub_id . '-note' ) ),
				'aria-required'    => empty( $sub['required'] ) ? '' : 'true',
			];
			printf( '<td><div class="skm-field skm-field--%1$s" data-type="%1$s" data-key="%2$s"%3$s>', esc_attr( (string) $sub['type'] ), esc_attr( (string) $sub['key'] ), self::conditions( $sub ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			printf( '<label class="screen-reader-text" for="%s">%s</label>', esc_attr( $sub_id ), esc_html( (string) $sub['label'] ) );
			self::control( $sub, $shown ?? $value, self::INPUT . '[' . $name . '][' . $i . '][' . $sub['name'] . ']', $sub_id, $aria, $shown !== null );
			if ( ! empty( $sub['instructions'] ) ) {
				printf( '<p class="description" id="%s">%s</p>', esc_attr( $sub_id . '-desc' ), wp_kses_post( (string) $sub['instructions'] ) );
			}
			if ( $shown !== null ) {
				self::note( $sub_id, $shown );
			}
			echo '</div></td>';
		}
		echo '<td class="skm-repeater__actions">';
		// Same strings as SKM_ADMIN.i18n: skm-admin.js renumbers them as rows move.
		printf(
			'<span class="skm-js-only"><button type="button" class="button-link skm-repeater__up" aria-label="%s"><span aria-hidden="true">↑</span></button> <button type="button" class="button-link skm-repeater__down" aria-label="%s"><span aria-hidden="true">↓</span></button> <button type="button" class="button-link button-link-delete skm-repeater__remove" aria-label="%s">%s</button></span>',
			/* translators: %d: row number */
			esc_attr( sprintf( __( 'Move row %d up', 'skm-events' ), (int) $n ) ),
			/* translators: %d: row number */
			esc_attr( sprintf( __( 'Move row %d down', 'skm-events' ), (int) $n ) ),
			/* translators: %d: row number */
			esc_attr( sprintf( __( 'Remove row %d', 'skm-events' ), (int) $n ) ),
			esc_html__( 'Remove', 'skm-events' )
		);
		printf(
			'<label class="skm-nojs-only"><input type="checkbox" name="%s" value="1"> %s</label>',
			esc_attr( self::INPUT . '[' . $name . '][' . $i . '][_remove]' ),
			/* translators: %d: row number */
			esc_html( sprintf( __( 'Remove row %d', 'skm-events' ), (int) $n ) )
		);
		echo '</td></tr>';
	}

	/**
	 * One submitted (non-repeater) value, cleaned for its type. Scalars come
	 * back as strings, lists as arrays, true/false as bool.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $in
	 * @return mixed
	 */
	private static function sanitize( array $field, $in ) {
		$type = (string) $field['type'];
		switch ( $type ) {
			case 'true_false':
				return is_scalar( $in ) && (string) $in === '1';
			case 'checkbox':
				return array_values( array_unique( array_map( 'sanitize_text_field', array_filter( is_array( $in ) ? $in : [], 'is_scalar' ) ) ) );
			case 'post_object':
				if ( ! empty( $field['multiple'] ) ) {
					return array_values( array_unique( array_filter( array_map( 'absint', array_filter( is_array( $in ) ? $in : [], 'is_scalar' ) ) ) ) );
				}
				break;
		}
		$s = is_scalar( $in ) ? (string) $in : '';
		switch ( $type ) {
			case 'textarea':
				if ( empty( $field['html'] ) ) {
					return sanitize_textarea_field( $s );
				}
				// Shown as HTML on the front end (through wp_kses_post): links and
				// formatting are kept. Filtered here only for users without
				// unfiltered_html, as WordPress does for post content, so staff
				// do not find "&" turned into "&amp;" in their notes.
				return current_user_can( 'unfiltered_html' ) ? $s : wp_kses_post( $s );
			case 'wysiwyg':
				return wp_kses_post( $s );
			case 'url':
				$s = trim( $s );
				$u = esc_url_raw( $s );
				// An address esc_url_raw() refuses (an app link such as zoommtg://)
				// is returned as typed so check() refuses it with a message (it is
				// never stored), rather than silently saved blank.
				return $u === '' ? $s : $u;
			case 'email':
				$s = trim( sanitize_text_field( $s ) );
				return is_email( $s ) ? sanitize_email( $s ) : $s; // an invalid address fails validation
			case 'date_picker':
				$s = trim( sanitize_text_field( $s ) );
				$d = FieldStore::date( $s );
				return $d !== '' ? $d : $s;
			case 'date_time_picker':
				$s = trim( sanitize_text_field( $s ) );
				$d = FieldStore::datetime( $s );
				return $d !== '' ? $d : $s;
			case 'post_object':
			case 'image':
				$s = trim( $s );
				return $s === '' ? '' : (string) absint( $s );
			default: // text, select, number, color_picker
				return trim( sanitize_text_field( $s ) );
		}
	}

	/**
	 * Submitted repeater rows, in submitted order, without rows marked Remove
	 * and without rows left blank (the no-JS spare rows). A sub-value left as
	 * stored is kept exactly as stored.
	 *
	 * @param array<string,mixed>       $field
	 * @param mixed                     $in
	 * @param list<array<string,mixed>> $old the stored rows (stored_rows())
	 * @return list<array<string,mixed>>
	 */
	private static function sanitize_rows( array $field, $in, array $old ): array {
		$rows = [];
		foreach ( is_array( $in ) ? $in : [] as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['_remove'] ) ) {
				continue;
			}
			$clean = [];
			$blank = true;
			foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
				$raw                   = $row[ $sub['name'] ] ?? null;
				$value                 = self::kept( $raw, array_column( $old, $sub['name'] ) ) ?? self::sanitize( $sub, $raw );
				$clean[ $sub['name'] ] = $value;
				if ( ! in_array( $sub['type'], self::NOT_CONTENT, true ) && $value !== '' && $value !== [] ) {
					$blank = false;
				}
			}
			if ( ! $blank ) {
				$rows[] = $clean;
			}
		}
		return $rows;
	}

	/**
	 * '' when $value may be saved, else a message. FieldStore::validate() holds
	 * the per-type rules; this adds the relation checks and walks repeater rows.
	 *
	 * @param array<string,mixed> $field
	 * @param mixed               $value  sanitized
	 * @param mixed               $stored the raw stored value (null when none); a repeater's stored rows
	 */
	private static function check( array $field, $value, $stored ): string {
		$type  = (string) $field['type'];
		$label = (string) $field['label'];

		if ( $type === 'repeater' ) {
			$old = is_array( $stored ) ? $stored : [];
			foreach ( $value as $i => $row ) {
				foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
					$v = $row[ $sub['name'] ] ?? '';
					if ( self::kept( $v, array_column( $old, $sub['name'] ) ) !== null ) {
						continue; // already stored in this list (e.g. a question type no longer offered): kept
					}
					$error = self::check( $sub, $v, null );
					if ( $error !== '' ) {
						/* translators: 1: field label, 2: row number, 3: problem */
						return sprintf( __( '%1$s, row %2$d: %3$s', 'skm-events' ), $label, $i + 1, $error );
					}
				}
			}
			return '';
		}

		$check = $value;
		if ( is_array( $value ) ) {
			// Items already stored stay acceptable: an imported choice no longer
			// offered, or a venue since deleted, is kept rather than refused.
			$old   = array_map( 'strval', is_array( $stored ) ? $stored : ( is_scalar( $stored ) && $stored !== '' ? [ $stored ] : [] ) );
			$check = array_values( array_filter( $value, static fn( $v ) => ! in_array( (string) $v, $old, true ) ) );
		}

		if ( $type === 'post_object' || $type === 'image' ) {
			foreach ( (array) $check as $id ) {
				if ( $id === '' ) {
					continue;
				}
				// A relation must be of the field's type and readable by this
				// user: a new link to someone else's draft or private post (a
				// crafted ID) would publish its title and details with the event.
				$ok = $type === 'image'
					? wp_attachment_is_image( (int) $id )
					: in_array( get_post_type( (int) $id ), (array) ( $field['post_type'] ?? [] ), true ) && current_user_can( 'read_post', (int) $id );
				if ( ! $ok ) {
					/* translators: %s: field label */
					return sprintf( __( '%s: the selected item is not available.', 'skm-events' ), $label );
				}
			}
		}
		if ( $type === 'url' && is_string( $value ) && $value !== '' && esc_url_raw( $value ) === '' ) {
			/* translators: %s: field label */
			return sprintf( __( '%s is not a valid web address.', 'skm-events' ), $label );
		}
		return FieldStore::validate( $field, $type === 'checkbox' ? $check : $value );
	}

	private static function notice_key( string $context ): string {
		return 'skm_events_notice_' . get_current_user_id() . '_' . $context;
	}
}
