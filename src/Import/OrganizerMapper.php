<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Maps one raw TEC Organizers CSV row into a prepared-organizer array the
 * Migrator can write to a skm_event_organizer post. WordPress-free and tested.
 */
require_once __DIR__ . '/ImportStatus.php';

final class OrganizerMapper {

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
			$title              = 'Organizer ' . $tecId . ' (imported)';
			$result['warnings'][] = 'Organizer ' . $tecId . ' had no title; used a placeholder.';
		}
		$result['post'] = [ 'post_title' => $title, 'post_status' => $this->importStatus( $get( 'Status' ) ) ];

		$fields = [];
		$map    = [
			'_OrganizerPhone'   => 'phone',
			'_OrganizerWebsite' => 'website',
			'_OrganizerEmail'   => 'email',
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
