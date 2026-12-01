<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * Maps one raw TEC Series CSV row into a prepared-series array the Migrator can
 * write to a skm_event_series post. WordPress-free and unit-tested.
 */
require_once __DIR__ . '/ImportStatus.php';

final class SeriesMapper {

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
			$title                = 'Series ' . $tecId . ' (imported)';
			$result['warnings'][] = 'Series ' . $tecId . ' had no title; used a placeholder.';
		}
		$result['post'] = [ 'post_title' => $title, 'post_status' => $this->importStatus( $get( 'Status' ) ) ];

		$fields  = [];
		$content = $get( 'Content' );
		if ( $content !== '' ) {
			$fields['series_description'] = $content;
		}
		// Suspended/closed series are recorded as canceled so the front end can
		// distinguish dormant groups from active ones.
		$haystack  = strtolower( $title );
		$isDormant = ( strpos( $haystack, 'suspended' ) !== false ) || ( strpos( $haystack, 'closed' ) !== false );
		$fields['series_status'] = $isDormant ? 'canceled' : 'active';

		$result['fields'] = $fields;

		return $result;
	}
}
