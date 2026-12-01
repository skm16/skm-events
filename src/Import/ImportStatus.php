<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

// Matches EventMapper: loadable by the standalone CLI tests, which run without WP.
if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

/**
 * One rule for turning a source post_status into the status to import as.
 *
 * The importer originally accepted published records only, which silently lost
 * 49 draft events, 8 organizers, 4 venues and 2 series on this site — real
 * editorial content, one of them with a future start date. Drafts now migrate
 * and keep their status rather than being published by accident.
 *
 * The allow-list is deliberate: post_status comes from a CSV cell, and an
 * unexpected value should fall back to 'draft' (safe, invisible, editable)
 * rather than be written through. 'trash' is never resurrected.
 */
trait ImportStatus {

	// The status lists are written inline below, not as trait constants: a trait
	// cannot declare constants before PHP 8.2, and the plugin supports 8.1.

	/**
	 * Whether a source row should be imported at all. Skipped: trash,
	 * auto-draft and inherit (revisions/attachments).
	 */
	private function statusImportable( string $status ): bool {
		$status = strtolower( trim( $status ) );
		if ( $status === '' ) {
			return true; // absent status: treat as a normal record, default below
		}
		return ! in_array( $status, [ 'trash', 'auto-draft', 'inherit' ], true );
	}

	/**
	 * The post_status to create with. Unknown values degrade to 'draft' so a
	 * malformed export can never publish something unintended.
	 */
	private function importStatus( string $status ): string {
		$status = strtolower( trim( $status ) );
		if ( $status === '' ) {
			return 'publish';
		}
		// Carried across as-is; anything else becomes a draft.
		return in_array( $status, [ 'publish', 'draft', 'pending', 'private', 'future' ], true ) ? $status : 'draft';
	}
}
