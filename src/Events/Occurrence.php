<?php
declare( strict_types = 1 );

namespace SkmEvents\Events;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

use DateTimeImmutable;

/**
 * A single concrete instance of an event in time. Not a WP post. Lightweight —
 * carries only what list/grid rendering and REST need. Full event meta is read
 * lazily from the post via $post_id when a single view needs it.
 */
final class Occurrence {

	public function __construct(
		public readonly int $post_id,
		public readonly DateTimeImmutable $start,
		public readonly DateTimeImmutable $end,
		public readonly bool $all_day,
		public readonly string $timezone,
		public readonly string $title,
		public readonly string $permalink,
		public readonly string $status
	) {}

	/** Deterministic key: "{post_id}:{Y-m-d of start}". Stable across requests. */
	public function key(): string {
		return $this->post_id . ':' . $this->start->format( 'Y-m-d' );
	}
}
