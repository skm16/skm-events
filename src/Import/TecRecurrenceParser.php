<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

require_once __DIR__ . '/../Events/OrdinalHelper.php';

use SkmEvents\Events\OrdinalHelper;

/**
 * Translates The Events Calendar Pro's serialized _EventRecurrence blob into
 * the SKM Events recurrence field set. WordPress-free and unit-tested.
 *
 * TEC weekday index: 1=Sun .. 7=Sat. TEC "number" ordinal tokens:
 * First/Second/Third/Fourth/Last (Fifth/5th degrade to Last with a warning).
 */
final class TecRecurrenceParser {

	// TEC weekday index is ISO-8601 (1=Mon .. 7=Sun), same as PHP's date('N').
	// Verified against real exports: a rule storing day=1 starts on a Monday,
	// day=4 on a Thursday, etc. (An earlier 1=Sunday assumption shifted every
	// weekly/monthly-nth event one day early.)
	private const WEEKDAY = [ '1' => 'mon', '2' => 'tue', '3' => 'wed', '4' => 'thu', '5' => 'fri', '6' => 'sat', '7' => 'sun' ];
	private const ORDINAL = [ 'First' => 'first', 'Second' => 'second', 'Third' => 'third', 'Fourth' => 'fourth', 'Last' => 'last' ];

	/**
	 * @return array{fields: array<string,mixed>, warnings: string[]}
	 */
	public function parse( string $serialized, string $eventStart ): array {
		$warnings     = [];
		$notRecurring = [ 'fields' => [ 'recurrence_enabled' => '0', 'recurrence_frequency' => 'none' ], 'warnings' => $warnings ];

		$serialized = trim( $serialized );
		if ( $serialized === '' ) {
			return $notRecurring;
		}

		$data = @unserialize( $serialized, [ 'allowed_classes' => false ] );
		// Some WP All Export rows double-serialize the blob (a serialized string
		// wrapping the real serialized array). Unwrap one extra layer if so.
		if ( is_string( $data ) ) {
			$data = @unserialize( $data, [ 'allowed_classes' => false ] );
		}
		if ( ! is_array( $data ) || empty( $data['rules'] ) || ! is_array( $data['rules'] ) ) {
			return $notRecurring;
		}

		// Partition rules: recurrence rules vs one-off Date rules. TEC marks a
		// one-off date with custom.type == 'Date' (the top-level 'type' is the
		// generic 'Custom' for every entry, so it must NOT be consulted here).
		$recurrenceRules = [];
		$dateInclusions  = [];
		foreach ( $data['rules'] as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			if ( $this->isDateRule( $rule ) ) {
				$d = $this->ruleDate( $rule );
				if ( $d !== '' ) {
					$dateInclusions[] = [ 'date' => $d ];
				}
				continue;
			}
			$recurrenceRules[] = $rule;
		}

		if ( $recurrenceRules === [] ) {
			$fields = [ 'recurrence_enabled' => '0', 'recurrence_frequency' => 'none' ];
			if ( $dateInclusions !== [] ) {
				$fields['recurrence_inclusions'] = $dateInclusions;
			}
			return [ 'fields' => $fields, 'warnings' => $warnings ];
		}

		$first  = $recurrenceRules[0];
		$freq   = strtolower( (string) ( $first['custom']['type'] ?? '' ) );
		$fields = [
			'recurrence_enabled'   => '1',
			'recurrence_frequency' => in_array( $freq, [ 'daily', 'weekly', 'monthly', 'yearly' ], true ) ? $freq : 'none',
			'recurrence_interval'  => max( 1, (int) ( $first['custom']['interval'] ?? 1 ) ),
		];

		if ( $fields['recurrence_frequency'] === 'none' ) {
			$warnings[]                   = 'Unrecognized recurrence type "' . ( $first['custom']['type'] ?? '?' ) . '"; imported as a single event.';
			$fields['recurrence_enabled'] = '0';
			if ( $dateInclusions !== [] ) {
				$fields['recurrence_inclusions'] = $dateInclusions;
			}
			return [ 'fields' => $fields, 'warnings' => $warnings ];
		}

		if ( $freq === 'weekly' ) {
			$days = $this->weekdays( $first );
			foreach ( array_slice( $recurrenceRules, 1 ) as $extra ) {
				if ( strtolower( (string) ( $extra['custom']['type'] ?? '' ) ) === 'weekly' ) {
					$days = array_merge( $days, $this->weekdays( $extra ) );
				} else {
					$warnings[] = 'A non-weekly extra rule was dropped from a weekly event.';
				}
			}
			$fields['recurrence_weekly_days'] = array_values( array_unique( $days ) );
		} elseif ( $freq === 'monthly' ) {
			[ $mode, $ordinals, $weekday, $warn ] = $this->monthly( $first );
			$warnings                             = array_merge( $warnings, $warn );
			$fields['recurrence_monthly_mode']    = $mode;
			if ( $mode === 'nth_weekday' ) {
				$fields['recurrence_monthly_weekday'] = $weekday;
				foreach ( array_slice( $recurrenceRules, 1 ) as $extra ) {
					if ( strtolower( (string) ( $extra['custom']['type'] ?? '' ) ) === 'monthly' ) {
						[ $m2, $o2, $w2, $warn2 ] = $this->monthly( $extra );
						$warnings                 = array_merge( $warnings, $warn2 );
						if ( $m2 === 'nth_weekday' && $w2 === $weekday ) {
							$ordinals = array_merge( $ordinals, $o2 );
						} else {
							$warnings[] = 'A second monthly rule with a different weekday/mode was dropped; imported the first.';
						}
					} else {
						$warnings[] = 'A non-monthly extra rule was dropped from a monthly event.';
					}
				}
				$fields['recurrence_monthly_ordinal'] = OrdinalHelper::normalize( $ordinals );
			} else {
				// day_of_month: use the event's day. Prefer the row's start; fall
				// back to the rule's own EventStartDate. Never feed '' to
				// DateTimeImmutable (that silently resolves to "now" -> wrong day).
				$dayFrom = $eventStart !== '' ? $eventStart : (string) ( $first['EventStartDate'] ?? '' );
				$day     = $this->dayOfMonth( $dayFrom );
				if ( $day === null ) {
					$warnings[] = 'Monthly (day-of-month) event has no usable start date; day-of-month not set.';
				} else {
					$fields['recurrence_monthly_day'] = $day;
				}
			}
		} elseif ( count( $recurrenceRules ) > 1 ) {
			$warnings[] = 'Multiple ' . $freq . ' rules found; imported the first, dropped ' . ( count( $recurrenceRules ) - 1 ) . '.';
		}

		[ $endMode, $endDate, $count ] = $this->endRule( $first );
		$fields['recurrence_end_mode'] = $endMode;
		if ( $endMode === 'on_date' && $endDate !== '' ) {
			$fields['recurrence_end_date'] = $endDate;
		}
		if ( $endMode === 'after_count' && $count !== null ) {
			$fields['recurrence_count'] = $count;
		}

		// Exclusions are TEC "Date" entries: the excluded day is at custom.date.date,
		// NOT EventStartDate (which holds the recurrence's own first occurrence).
		$excl = [];
		foreach ( (array) ( $data['exclusions'] ?? [] ) as $ex ) {
			$d = is_array( $ex ) ? $this->ruleDate( $ex ) : '';
			if ( $d !== '' ) {
				$excl[] = [ 'date' => $d ];
			}
		}
		if ( $excl !== [] ) {
			$fields['recurrence_exclusions'] = $excl;
		}
		if ( $dateInclusions !== [] ) {
			$fields['recurrence_inclusions'] = $dateInclusions;
		}

		return [ 'fields' => $fields, 'warnings' => $warnings ];
	}

	/**
	 * Whether a rule/exclusion entry is a TEC one-off "Date". TEC stores the
	 * marker at custom.type; the top-level 'type' is the generic 'Custom'.
	 *
	 * @param array<string,mixed> $rule
	 */
	private function isDateRule( array $rule ): bool {
		return strtolower( (string) ( $rule['custom']['type'] ?? $rule['type'] ?? '' ) ) === 'date';
	}

	/**
	 * The canonical Y-m-d for a Date rule/exclusion. TEC keeps the real date at
	 * custom.date.date; EventStartDate holds the recurrence's own first
	 * occurrence and must only be a last-resort fallback.
	 *
	 * @param array<string,mixed> $rule
	 */
	private function ruleDate( array $rule ): string {
		$inner = $rule['custom']['date']['date'] ?? '';
		if ( is_string( $inner ) && $inner !== '' ) {
			return $this->datePart( $inner );
		}
		return $this->datePart( (string) ( $rule['EventStartDate'] ?? '' ) );
	}

	/** Day-of-month (1..31) for a date string, or null when unparseable/empty. */
	private function dayOfMonth( string $value ): ?int {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		try {
			return (int) ( new \DateTimeImmutable( $value ) )->format( 'd' );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * @param array<string,mixed> $rule
	 * @return string[] weekday keys for a weekly rule
	 */
	private function weekdays( array $rule ): array {
		$out = [];
		foreach ( (array) ( $rule['custom']['week']['day'] ?? [] ) as $n ) {
			$key = self::WEEKDAY[ (string) $n ] ?? null;
			if ( $key !== null ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $rule
	 * @return array{0:string,1:string[],2:string,3:string[]} [mode, ordinals, weekday, warnings]
	 */
	private function monthly( array $rule ): array {
		$month   = (array) ( $rule['custom']['month'] ?? [] );
		$sameDay = (string) ( $month['same-day'] ?? 'yes' );
		if ( $sameDay === 'no' ) {
			$number   = (string) ( $month['number'] ?? 'First' );
			$warnings = [];
			$ordinal  = self::ORDINAL[ $number ] ?? null;
			if ( $ordinal === null ) {
				$ordinal    = 'last';
				$warnings[] = 'Unsupported monthly ordinal "' . $number . '" mapped to "Last".';
			}
			$weekday = self::WEEKDAY[ (string) ( $month['day'] ?? '' ) ] ?? 'mon';
			return [ 'nth_weekday', [ $ordinal ], $weekday, $warnings ];
		}
		return [ 'day_of_month', [], '', [] ];
	}

	/**
	 * @param array<string,mixed> $rule
	 * @return array{0:string,1:string,2:?int} [endMode, endDate, count]
	 */
	private function endRule( array $rule ): array {
		$type = (string) ( $rule['end-type'] ?? 'Never' );
		if ( $type === 'On' ) {
			return [ 'on_date', $this->datePart( (string) ( $rule['end'] ?? '' ) ), null ];
		}
		if ( $type === 'After' ) {
			$c = (int) ( $rule['end-count'] ?? $rule['count'] ?? 0 );
			return [ 'after_count', '', $c > 0 ? $c : null ];
		}
		return [ 'never', '', null ];
	}

	/** Extract the Y-m-d part from a 'Y-m-d' or 'Y-m-d H:i:s' string. */
	private function datePart( string $value ): string {
		$value = trim( $value );
		if ( $value === '' ) {
			return '';
		}
		return substr( $value, 0, 10 );
	}
}
