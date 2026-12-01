<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

require_once __DIR__ . '/OrdinalHelper.php';

/**
 * Immutable representation of an event's recurrence configuration. No expansion
 * logic lives here — see RecurrenceExpander. Built either directly (tests) or
 * via fromReader() which pulls ACF fields through an injected reader.
 */
final class RecurrenceRule {

	/**
	 * Highest interval honored from stored data. No real rule repeats less
	 * often than every 1000 days/weeks/months/years; a corrupt or imported
	 * value beyond that (99999999999999999999) cannot be represented as a date
	 * step, and without this cap the event lost even its own first date.
	 */
	public const MAX_INTERVAL = 1000;

	/**
	 * @param string   $frequency      none|daily|weekly|monthly|yearly
	 * @param int      $interval       >= 1
	 * @param string[] $weekdays       subset of mon..sun
	 * @param string   $monthlyMode    day_of_month|nth_weekday
	 * @param int|null $monthlyDay     1..31
	 * @param string[] $monthlyOrdinals subset of first,second,third,fourth,last
	 * @param string   $monthlyWeekday mon..sun
	 * @param string   $endMode        never|on_date|after_count
	 * @param string   $endDate        Y-m-d or ''
	 * @param int|null $count          occurrence cap when endMode=after_count
	 * @param string[] $inclusions     extra Y-m-d dates to force-include
	 * @param string[] $exclusions     Y-m-d dates to skip
	 */
	public function __construct(
		public readonly bool $enabled,
		public readonly string $frequency,
		public readonly int $interval,
		public readonly array $weekdays,
		public readonly string $monthlyMode,
		public readonly ?int $monthlyDay,
		public readonly array $monthlyOrdinals,
		public readonly string $monthlyWeekday,
		public readonly string $endMode,
		public readonly string $endDate,
		public readonly ?int $count,
		public readonly array $inclusions,
		public readonly array $exclusions
	) {}

	/**
	 * Build from a reader callable: fn(string $field, mixed $default): mixed.
	 * In WP this wraps Helpers::get_field($field, $postId, $default); in tests
	 * it is a closure over a fixture array. Keeps this class WP-free.
	 *
	 * @param callable $read fn(string,mixed):mixed
	 */
	public static function fromReader( callable $read ): self {
		$incl = [];
		foreach ( (array) $read( 'recurrence_inclusions', [] ) as $row ) {
			$d = is_array( $row ) ? ( $row['date'] ?? '' ) : (string) $row;
			if ( $d !== '' ) { $incl[] = (string) $d; }
		}
		$excl = [];
		foreach ( (array) $read( 'recurrence_exclusions', [] ) as $row ) {
			$d = is_array( $row ) ? ( $row['date'] ?? '' ) : (string) $row;
			if ( $d !== '' ) { $excl[] = (string) $d; }
		}

		$count = $read( 'recurrence_count', null );

		return new self(
			(bool) $read( 'recurrence_enabled', 0 ),
			(string) $read( 'recurrence_frequency', 'none' ),
			min( self::MAX_INTERVAL, max( 1, (int) $read( 'recurrence_interval', 1 ) ) ),
			array_values( (array) $read( 'recurrence_weekly_days', [] ) ),
			(string) $read( 'recurrence_monthly_mode', 'day_of_month' ),
			( $read( 'recurrence_monthly_day', null ) !== null && $read( 'recurrence_monthly_day', null ) !== '' ) ? (int) $read( 'recurrence_monthly_day', null ) : null,
			OrdinalHelper::normalize( $read( 'recurrence_monthly_ordinal', [] ) ),
			(string) $read( 'recurrence_monthly_weekday', 'mon' ),
			(string) $read( 'recurrence_end_mode', 'never' ),
			(string) $read( 'recurrence_end_date', '' ),
			( $count !== null && $count !== '' ) ? (int) $count : null,
			$incl,
			$excl
		);
	}
}
