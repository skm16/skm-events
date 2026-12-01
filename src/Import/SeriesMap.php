<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Authoritative event->series lookup, built from TEC Pro's
 * tec_series_relationships rows (TecSource::series_pairs()). WordPress-free.
 * An empty map is valid: events then migrate without series links.
 */
final class SeriesMap {

	/** @var array<string,string> event tec id => series tec id */
	private array $byEvent = [];

	private int $conflicts = 0;

	private function __construct() {}

	/**
	 * @param iterable<array{0:string|int,1:string|int}> $pairs [event_post_id, series_post_id]
	 */
	public static function from_pairs( iterable $pairs ): self {
		$map = new self();
		foreach ( $pairs as [ $event, $series ] ) {
			$map->add( (string) $event, (string) $series );
		}
		return $map;
	}

	/** Series tec id for an event tec id, or '' if unmapped. */
	public function series_id_for_event( string $eventTecId ): string {
		return $this->byEvent[ $eventTecId ] ?? '';
	}

	/**
	 * Set of series ids referenced by the given set of event ids.
	 *
	 * @param array<string,true> $eventTecIds
	 * @return array<string,true>
	 */
	public function referenced_series_ids( array $eventTecIds ): array {
		$out = [];
		foreach ( $this->byEvent as $event => $series ) {
			if ( isset( $eventTecIds[ $event ] ) ) {
				$out[ $series ] = true;
			}
		}
		return $out;
	}

	/** Number of duplicate event rows collapsed (last wins). */
	public function conflict_count(): int {
		return $this->conflicts;
	}

	/** True when no pairs were loaded. */
	public function is_empty(): bool {
		return $this->byEvent === [];
	}

	private function add( string $event, string $series ): void {
		$event  = trim( $event );
		$series = trim( $series );
		if ( $event === '' || $series === '' ) {
			return;
		}
		if ( isset( $this->byEvent[ $event ] ) && $this->byEvent[ $event ] !== $series ) {
			$this->conflicts++;
		}
		$this->byEvent[ $event ] = $series; // last row wins
	}
}
