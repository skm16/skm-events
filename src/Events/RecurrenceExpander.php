<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

// The shared strict date parser; loaded explicitly for the standalone tests.
require_once __DIR__ . '/../Fields/FieldStore.php';

use DateTimeImmutable;
use DateTimeZone;
use DateInterval;
use SkmEvents\Fields\FieldStore;

/**
 * Expands a RecurrenceRule into concrete Occurrence objects intersecting a
 * window. All date math uses DateTimeImmutable. The requested window is the
 * primary bound; a safety horizon (max months from an injectable "now") only
 * caps walks for windows that reach beyond it, so open-ended rules stay bounded
 * without ever truncating a window the caller explicitly asked for.
 */
final class RecurrenceExpander {

	private const WEEKDAY_MAP = [ 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7 ];
	private const ORDINAL_MAP = [ 'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4 ];

	/**
	 * @param int                    $maxMonths Safety cap (months from "now") on how
	 *                                          far an expansion will walk. Protects
	 *                                          against an absurdly distant window bound;
	 *                                          it does NOT shrink a window the caller
	 *                                          explicitly requested that ends sooner.
	 * @param DateTimeImmutable|null $now       Injected clock. Defaults to the real
	 *                                          current time. Tests pass a fixed instant
	 *                                          so expansion is deterministic regardless
	 *                                          of the system clock.
	 */
	public function __construct(
		private readonly int $maxMonths = 12,
		private readonly ?DateTimeImmutable $now = null
	) {}

	private function now( DateTimeZone $tz ): DateTimeImmutable {
		return $this->now !== null
			? $this->now->setTimezone( $tz )
			: new DateTimeImmutable( 'now', $tz );
	}

	/**
	 * Never throws. Stored rules come from editors, imports and older versions;
	 * an unusable value (an impossible end or inclusion date, a day of month
	 * of 0, an interval too large to represent) is skipped where it can be,
	 * and anything date math still rejects drops only this event's
	 * occurrences — one corrupt event must not take a calendar page down.
	 *
	 * @return Occurrence[] sorted by start
	 */
	public function expand(
		int $postId,
		string $title,
		string $permalink,
		string $status,
		DateTimeZone $tz,
		DateTimeImmutable $start,
		DateTimeImmutable $end,
		bool $allDay,
		RecurrenceRule $rule,
		DateRange $window
	): array {
		try {
			return $this->expandRule( $postId, $title, $permalink, $status, $tz, $start, $end, $allDay, $rule, $window );
		} catch ( \Exception | \ValueError $e ) {
			return [];
		}
	}

	/** @return Occurrence[] */
	private function expandRule(
		int $postId,
		string $title,
		string $permalink,
		string $status,
		DateTimeZone $tz,
		DateTimeImmutable $start,
		DateTimeImmutable $end,
		bool $allDay,
		RecurrenceRule $rule,
		DateRange $window
	): array {
		$duration = $start->diff( $end );

		// Non-recurring: the base start plus any inclusion dates (TEC "irregular
		// schedule" events carry no repeating rule, only a hand-picked date list),
		// minus exclusions. Without honoring inclusions here, those extra dates —
		// which the parser stores in recurrence_inclusions — would be silently lost.
		if ( ! $rule->enabled || $rule->frequency === 'none' ) {
			$byDay = [ $start->format( 'Y-m-d' ) => $start ];
			foreach ( $rule->inclusions as $incl ) {
				$d = $this->atTime( $incl, $start, $tz );
				if ( $d !== null ) {
					$byDay[ $d->format( 'Y-m-d' ) ] = $d;
				}
			}
			foreach ( $rule->exclusions as $excl ) {
				unset( $byDay[ $excl ] );
			}
			return $this->buildWindowed( $byDay, $duration, $window, $postId, $allDay, $tz, $title, $permalink, $status );
		}

		// Bound the walk. The requested WINDOW is the authoritative bound: we walk
		// exactly to $window->end and never past it. Open-ended ("never") rules stay
		// bounded because the window itself is always finite — callers either pass an
		// explicit `to`, or EventRepository::resolve_window defaults it to
		// now + maxMonths. That is where maxMonths does its job: it sizes the DEFAULT
		// window. We deliberately do NOT re-clamp the walk to now + maxMonths here —
		// doing so silently truncated windows a caller explicitly requested further
		// out (e.g. viewing July 2027 in 2026) and made expansion clock-dependent.
		// A pathological window such as ?to=9999 is bounded at the entry point:
		// EventRepository::resolve_window clamps any caller-supplied `to` to a sane
		// hard ceiling (now + MAX_WINDOW_YEARS) before it ever reaches the expander.
		// An end date that is not a real date is ignored (the window still bounds
		// the walk) rather than guessed at or allowed to throw.
		$hardEnd = $window->end;
		$endDate = FieldStore::date( $rule->endDate );
		if ( $rule->endMode === 'on_date' && $endDate !== '' ) {
			$ruleEnd = new DateTimeImmutable( $endDate . ' 23:59:59', $tz );
			if ( $ruleEnd < $hardEnd ) { $hardEnd = $ruleEnd; }
		}

		$dates = match ( $rule->frequency ) {
			'daily'   => $this->walkDaily( $start, $hardEnd, $rule ),
			'weekly'  => $this->walkWeekly( $start, $hardEnd, $rule ),
			'monthly' => $this->walkMonthly( $start, $hardEnd, $rule ),
			'yearly'  => $this->walkYearly( $start, $hardEnd, $rule ),
			default   => [],
		};

		// Apply after_count cap (count is over generated pattern dates, pre-window-filter).
		if ( $rule->endMode === 'after_count' && $rule->count !== null ) {
			$dates = array_slice( $dates, 0, max( 0, $rule->count ) );
		}

		// Merge inclusions (forced dates), keyed by Y-m-d to dedupe.
		$byDay = [];
		foreach ( $dates as $d ) {
			$byDay[ $d->format( 'Y-m-d' ) ] = $d;
		}
		foreach ( $rule->inclusions as $incl ) {
			$d = $this->atTime( $incl, $start, $tz );
			if ( $d !== null ) {
				$byDay[ $d->format( 'Y-m-d' ) ] = $d;
			}
		}

		// Remove exclusions.
		foreach ( $rule->exclusions as $excl ) {
			unset( $byDay[ $excl ] );
		}

		return $this->buildWindowed( $byDay, $duration, $window, $postId, $allDay, $tz, $title, $permalink, $status );
	}

	/**
	 * Turn a Y-m-d-keyed map of occurrence starts into window-filtered, sorted
	 * Occurrences, applying the event's duration. Shared by the recurring and
	 * non-recurring paths so inclusion/exclusion/window handling lives in one place.
	 *
	 * @param array<string, DateTimeImmutable> $byDay
	 * @return Occurrence[]
	 */
	private function buildWindowed( array $byDay, \DateInterval $duration, DateRange $window, int $postId, bool $allDay, DateTimeZone $tz, string $title, string $permalink, string $status ): array {
		$out = [];
		foreach ( $byDay as $d ) {
			$occEnd = $d->add( $duration );
			if ( $d <= $window->end && $occEnd >= $window->start ) {
				$out[] = $this->make( $postId, $d, $occEnd, $allDay, $tz, $title, $permalink, $status );
			}
		}
		usort( $out, fn( Occurrence $a, Occurrence $b ) => $a->start <=> $b->start );
		return $out;
	}

	/** @return DateTimeImmutable[] */
	private function walkDaily( DateTimeImmutable $start, DateTimeImmutable $hardEnd, RecurrenceRule $rule ): array {
		$out  = [];
		$step = new DateInterval( 'P' . $rule->interval . 'D' );
		for ( $d = $start; $d <= $hardEnd; $d = $d->add( $step ) ) {
			$out[] = $d;
		}
		return $out;
	}

	/** @return DateTimeImmutable[] */
	private function walkWeekly( DateTimeImmutable $start, DateTimeImmutable $hardEnd, RecurrenceRule $rule ): array {
		$days = array_filter( array_map(
			fn( $w ) => self::WEEKDAY_MAP[ $w ] ?? null,
			$rule->weekdays
		) );
		// Default to the start day if no weekday selected.
		if ( empty( $days ) ) {
			$days = [ (int) $start->format( 'N' ) ];
		}
		sort( $days );

		$out  = [];
		// Anchor to the Monday of the start's week, then step interval weeks.
		$weekStart = $start->modify( '-' . ( (int) $start->format( 'N' ) - 1 ) . ' days' )->setTime(
			(int) $start->format( 'H' ), (int) $start->format( 'i' ), (int) $start->format( 's' )
		);
		$weekStep = new DateInterval( 'P' . ( 7 * $rule->interval ) . 'D' );

		for ( $w = $weekStart; $w <= $hardEnd; $w = $w->add( $weekStep ) ) {
			foreach ( $days as $n ) {
				$candidate = $w->add( new DateInterval( 'P' . ( $n - 1 ) . 'D' ) );
				if ( $candidate >= $start && $candidate <= $hardEnd ) {
					$out[] = $candidate;
				}
			}
		}
		usort( $out, fn( $a, $b ) => $a <=> $b );
		return $out;
	}

	/** @return DateTimeImmutable[] */
	private function walkMonthly( DateTimeImmutable $start, DateTimeImmutable $hardEnd, RecurrenceRule $rule ): array {
		$out  = [];
		$step = $rule->interval;
		$h    = (int) $start->format( 'H' );
		$i    = (int) $start->format( 'i' );
		$s    = (int) $start->format( 's' );
		// The event's own day-of-month, used as the day_of_month fallback when no
		// explicit monthly day is configured. (The cursor is always pinned to the
		// 1st, so it can NOT supply this — a 15th-of-month event would collapse to
		// the 1st if we read the day from the cursor.)
		$startDay = (int) $start->format( 'd' );

		// Iterate months from the start month.
		$cursor = $start->modify( 'first day of this month' )->setTime( $h, $i, $s );
		$guard  = 0;
		while ( $cursor <= $hardEnd && $guard < 600 ) {
			foreach ( $this->monthlyCandidates( $cursor, $rule, $h, $i, $s, $startDay ) as $candidate ) {
				if ( $candidate >= $start && $candidate <= $hardEnd ) {
					// Key by Y-m-d so two ordinals resolving to the same date dedupe.
					$out[ $candidate->format( 'Y-m-d' ) ] = $candidate;
				}
			}
			$cursor = $cursor->modify( 'first day of this month' )->add( new DateInterval( 'P' . $step . 'M' ) )->setTime( $h, $i, $s );
			$guard++;
		}
		ksort( $out );
		return array_values( $out );
	}

	/** @return DateTimeImmutable[] one date per matching ordinal (0..n) */
	private function monthlyCandidates( DateTimeImmutable $monthCursor, RecurrenceRule $rule, int $h, int $i, int $s, int $startDay ): array {
		if ( $rule->monthlyMode === 'day_of_month' ) {
			// Fall back to the EVENT's day-of-month, not the cursor's (which is
			// always the 1st). An event on the 15th with no explicit monthly day
			// must recur on the 15th.
			$day = $rule->monthlyDay ?? $startDay;
			$daysInMonth = (int) $monthCursor->format( 't' );
			if ( $day < 1 || $day > $daysInMonth ) {
				return []; // skip months without this day (e.g. 31st in Feb; a stored 0)
			}
			return [ $monthCursor->setDate(
				(int) $monthCursor->format( 'Y' ),
				(int) $monthCursor->format( 'm' ),
				$day
			)->setTime( $h, $i, $s ) ];
		}

		// nth_weekday: resolve each selected ordinal independently (e.g. 2nd & 4th).
		$target   = self::WEEKDAY_MAP[ $rule->monthlyWeekday ] ?? 1;
		$ordinals = $rule->monthlyOrdinals !== [] ? $rule->monthlyOrdinals : [ 'first' ];
		$out      = [];
		foreach ( $ordinals as $ordinal ) {
			$d = $this->nthWeekdayOfMonth( $monthCursor, $target, $ordinal, $h, $i, $s );
			if ( $d !== null ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/** Resolve one ordinal (first..fourth|last) of $target weekday within the cursor's month, or null. */
	private function nthWeekdayOfMonth( DateTimeImmutable $monthCursor, int $target, string $ordinal, int $h, int $i, int $s ): ?DateTimeImmutable {
		$year  = (int) $monthCursor->format( 'Y' );
		$month = (int) $monthCursor->format( 'm' );

		if ( $ordinal === 'last' ) {
			$d = $monthCursor->modify( 'last day of this month' )->setTime( $h, $i, $s );
			while ( (int) $d->format( 'N' ) !== $target ) {
				$d = $d->sub( new DateInterval( 'P1D' ) );
			}
			return $d;
		}

		$nth = self::ORDINAL_MAP[ $ordinal ] ?? 1;
		$d   = $monthCursor->setDate( $year, $month, 1 )->setTime( $h, $i, $s );
		// Advance to first occurrence of target weekday.
		while ( (int) $d->format( 'N' ) !== $target ) {
			$d = $d->add( new DateInterval( 'P1D' ) );
		}
		$d = $d->add( new DateInterval( 'P' . ( 7 * ( $nth - 1 ) ) . 'D' ) );
		// If we overflowed into the next month, this ordinal does not exist.
		if ( (int) $d->format( 'm' ) !== $month ) {
			return null;
		}
		return $d;
	}

	/** @return DateTimeImmutable[] */
	private function walkYearly( DateTimeImmutable $start, DateTimeImmutable $hardEnd, RecurrenceRule $rule ): array {
		$out  = [];
		$step = new DateInterval( 'P' . $rule->interval . 'Y' );
		for ( $d = $start; $d <= $hardEnd; $d = $d->add( $step ) ) {
			$out[] = $d;
		}
		return $out;
	}

	/** An inclusion date at the event's start time; null when it is not a real date (2026-02-30 is skipped, not rolled into March). */
	private function atTime( string $ymd, DateTimeImmutable $start, DateTimeZone $tz ): ?DateTimeImmutable {
		$ymd = FieldStore::date( $ymd );
		if ( $ymd === '' ) {
			return null;
		}
		try {
			return new DateTimeImmutable(
				$ymd . ' ' . $start->format( 'H:i:s' ),
				$tz
			);
		} catch ( \Exception $e ) {
			return null;
		}
	}

	private function make( int $postId, DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay, DateTimeZone $tz, string $title, string $permalink, string $status ): Occurrence {
		return new Occurrence( $postId, $start, $end, $allDay, $tz->getName(), $title, $permalink, $status );
	}
}
