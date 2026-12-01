<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Maps one raw TEC Venues CSV row into a prepared-venue array the Migrator can
 * write to a skm_event_venue post. WordPress-free and unit-tested.
 */
require_once __DIR__ . '/ImportStatus.php';

final class VenueMapper {

	use ImportStatus;

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$get   = static fn( string $k ): string => trim( (string) ( $row[ $k ] ?? '' ) );
		$tecId = (int) $get( 'ID' );

		$result = [
			'tec_id'      => $tecId,
			'importable'  => true,
			'skip_reason' => '',
			'post'        => [],
			'fields'      => [],
			'warnings'    => [],
		];

		// Drafts migrate and keep their status; only trashed rows are skipped.
		if ( ! $this->statusImportable( $get( 'Status' ) ) ) {
			$result['importable']  = false;
			$result['skip_reason'] = 'non-importable (' . $get( 'Status' ) . ')';
			return $result;
		}

		$title = $get( 'Title' );
		if ( $title === '' ) {
			$title              = 'Venue ' . $tecId . ' (imported)';
			$result['warnings'][] = 'Venue ' . $tecId . ' had no title; used a placeholder.';
		}
		$result['post'] = [ 'post_title' => $title, 'post_status' => $this->importStatus( $get( 'Status' ) ) ];

		$fields = [];
		$map    = [
			'_VenueAddress' => 'address_1',
			'_VenueCity'    => 'city',
			'_VenueState'   => 'state',
			'_VenueZip'     => 'postal_code',
			'_VenueCountry' => 'country',
			'_VenuePhone'   => 'phone',
			'_VenueURL'     => 'website',
			'_VenueLat'     => 'lat',
			'_VenueLng'     => 'lng',
		];
		foreach ( $map as $src => $dst ) {
			$v = $get( $src );
			if ( $v !== '' ) {
				$fields[ $dst ] = $v;
			}
		}
		$result['fields'] = $fields;

		return $result;
	}
}
