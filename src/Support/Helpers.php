<?php
declare( strict_types = 1 );

namespace SkmEvents\Support;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

use DateTimeImmutable;
use DateTimeZone;
use SkmEvents\Fields\FieldStore;

/**
 * Stateless helpers. Field reads go through FieldStore (WordPress metadata and
 * options); ACF is never needed.
 */
final class Helpers {

	/**
	 * A plugin setting, or $default when it was never saved. A saved false/0
	 * stays false/0 — see FieldStore.
	 */
	public static function get_option( string $key, $default = '' ) {
		return FieldStore::get_option( $key, $default );
	}

	/** A field on an event, venue, organizer or series, or $default when missing. */
	public static function get_field( string $key, int $post_id, $default = '' ) {
		return FieldStore::get( $post_id, $key, $default );
	}

	/** An integer setting clamped to [$min, $max]; $default when never saved. */
	public static function int_option( string $key, int $default, int $min, int $max ): int {
		$value = self::get_option( $key, $default );
		$value = is_numeric( $value ) ? (int) $value : $default;
		return max( $min, min( $max, $value ) );
	}

	/**
	 * Resolve timezone in priority order:
	 *   1. explicit $tz_string (an event's own timezone)
	 *   2. the plugin's default_timezone setting
	 *   3. the WordPress site timezone — a named zone, or a fixed UTC offset
	 *      when Settings → General uses one (wp_timezone_string() gives "+05:30")
	 *   4. America/New_York
	 * A value PHP cannot parse (some imports carry "UTC+1") is skipped.
	 */
	public static function tz( string $tz_string = '' ): DateTimeZone {
		$candidates = [
			$tz_string,
			(string) self::get_option( 'default_timezone', '' ),
			function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : (string) get_option( 'timezone_string', '' ),
			'America/New_York',
		];
		foreach ( $candidates as $candidate ) {
			if ( $candidate === '' ) {
				continue;
			}
			try {
				return new DateTimeZone( $candidate );
			} catch ( \Exception $e ) {
				continue;
			}
		}
		return new DateTimeZone( 'America/New_York' );
	}

	/** Parse 'Y-m-d H:i:s' or 'Y-m-d' into DateTimeImmutable in $tz; null on empty/invalid. */
	public static function parse( string $value, DateTimeZone $tz ): ?DateTimeImmutable {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		try {
			return new DateTimeImmutable( $value, $tz );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * The event's category colour: the first of its categories that HAS one
	 * (term meta `category_color`, edited on the Event Categories screen), or ''.
	 */
	public static function category_color( int $post_id ): string {
		$terms = get_the_terms( $post_id, 'skm_event_category' );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		return self::pick_color( array_map( static fn( $t ) => (string) FieldStore::get_term( (int) $t->term_id, 'category_color', '' ), $terms ) );
	}

	/** ` style="--skm-cat:…"` for an event's category colour, or '' when it has none. */
	public static function category_style( int $post_id ): string {
		$vars = self::color_vars( self::category_color( $post_id ) );
		return $vars === '' ? '' : ' style="' . esc_attr( $vars ) . '"';
	}

	/** First value that is a bare #rgb / #rrggbb hex, lowercased; '' if none. */
	public static function pick_color( array $values ): string {
		foreach ( $values as $value ) {
			if ( is_string( $value ) && preg_match( '/^#([0-9a-f]{3}){1,2}$/iD', $value ) ) {
				return strtolower( $value );
			}
		}
		return '';
	}

	/** Black or white, whichever contrasts more with $hex (WCAG relative luminance). */
	public static function ink( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( strlen( $hex ) === 3 ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$lum = 0.0;
		foreach ( [ 0.2126, 0.7152, 0.0722 ] as $i => $weight ) {
			$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4 );
		}
		// Contrast vs black is (L+.05)/.05; vs white is 1.05/(L+.05).
		return ( $lum + 0.05 ) / 0.05 >= 1.05 / ( $lum + 0.05 ) ? '#000' : '#fff';
	}

	/** CSS custom properties for a category colour, or '' if $hex is not a bare hex. */
	public static function color_vars( string $hex ): string {
		$hex = self::pick_color( [ $hex ] );
		return $hex === '' ? '' : '--skm-cat:' . $hex . ';--skm-cat-ink:' . self::ink( $hex );
	}

	/**
	 * Whether a private join URL may be shown. NEVER call from REST output.
	 *   always_visible -> true; logged_in_only -> is_user_logged_in();
	 *   visible_before_start -> true until start passed; manually_hidden -> false.
	 */
	public static function join_url_is_visible( int $post_id ): bool {
		$rule = (string) self::get_field( 'join_url_visibility', $post_id, 'manually_hidden' );
		switch ( $rule ) {
			case 'always_visible':
				return true;
			case 'logged_in_only':
				return is_user_logged_in();
			case 'visible_before_start':
				$ts = (int) get_post_meta( $post_id, '_skm_start_ts', true );
				return $ts === 0 || time() < $ts;
			case 'manually_hidden':
			default:
				return false;
		}
	}
}
