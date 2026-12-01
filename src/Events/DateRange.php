<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

use DateTimeImmutable;

/**
 * Immutable date window. Half-open semantics are avoided for clarity: contains()
 * is inclusive on both ends; intersects() treats touching ranges as intersecting.
 */
final class DateRange {

	public function __construct(
		public readonly DateTimeImmutable $start,
		public readonly DateTimeImmutable $end
	) {}

	public function contains( DateTimeImmutable $point ): bool {
		return $point >= $this->start && $point <= $this->end;
	}

	public function intersects( DateRange $other ): bool {
		return $this->start <= $other->end && $this->end >= $other->start;
	}
}
