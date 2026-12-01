<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Normalizes monthly-ordinal input into a clean list of valid ordinal keys.
 * Shared by RecurrenceRule (reading stored ACF values) and the importer
 * (translating TEC "number" tokens), so both agree on what a valid ordinal is.
 */
final class OrdinalHelper {

	public const VALID = [ 'first', 'second', 'third', 'fourth', 'last' ];

	/**
	 * Accepts a single string, an array of strings, or null/''.
	 * Returns a de-duplicated, order-preserving list of valid keys.
	 *
	 * @param mixed $raw
	 * @return string[]
	 */
	public static function normalize( mixed $raw ): array {
		$items = is_array( $raw ) ? $raw : [ $raw ];
		$out   = [];
		foreach ( $items as $item ) {
			$key = strtolower( trim( (string) $item ) );
			if ( in_array( $key, self::VALID, true ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}
}
