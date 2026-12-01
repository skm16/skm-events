<?php
/**
 * Status handling across all four mappers.
 *
 * The importer originally accepted published rows only, silently losing 49 draft
 * events, 8 organizers, 4 venues and 2 series on a migrated site — real editorial content,
 * one event with a future start date. Drafts now migrate and keep their status.
 * Publishing them by accident would be worse than skipping, so the status must
 * survive; an unrecognized status degrades to draft, never to publish.
 *
 * Standalone: php tests/import-status-test.php
 */

require_once __DIR__ . '/../src/Import/ImportStatus.php';
require_once __DIR__ . '/../src/Import/EventMapper.php';
require_once __DIR__ . '/../src/Import/VenueMapper.php';
require_once __DIR__ . '/../src/Import/OrganizerMapper.php';
require_once __DIR__ . '/../src/Import/SeriesMapper.php';

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ): void {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

$mappers = [
	'EventMapper'     => [ new \SkmEvents\Import\EventMapper(),     [ 'ID' => '1', 'Title' => 'T', 'Status' => '' ] ],
	'VenueMapper'     => [ new \SkmEvents\Import\VenueMapper(),     [ 'ID' => '1', 'Title' => 'T', 'Status' => '' ] ],
	'OrganizerMapper' => [ new \SkmEvents\Import\OrganizerMapper(), [ 'ID' => '1', 'Title' => 'T', 'Status' => '' ] ],
	'SeriesMapper'    => [ new \SkmEvents\Import\SeriesMapper(),    [ 'ID' => '1', 'Title' => 'T', 'Status' => '' ] ],
];

foreach ( $mappers as $name => [ $mapper, $base ] ) {
	echo "\n{$name}:\n";

	foreach ( [ 'publish', 'draft', 'pending', 'private', 'future' ] as $status ) {
		$r = $mapper->map( array_merge( $base, [ 'Status' => $status ] ) );
		$check( "{$status} is importable", ( $r['importable'] ?? false ) === true );
		$check( "{$status} keeps its status", ( $r['post']['post_status'] ?? '' ) === $status );
	}

	foreach ( [ 'trash', 'auto-draft', 'inherit' ] as $status ) {
		$r = $mapper->map( array_merge( $base, [ 'Status' => $status ] ) );
		$check( "{$status} is skipped", ( $r['importable'] ?? true ) === false );
	}

	$weird = $mapper->map( array_merge( $base, [ 'Status' => 'not-a-real-status' ] ) );
	$check( 'unknown status degrades to draft, never publish', ( $weird['post']['post_status'] ?? '' ) === 'draft' );

	$blank = $mapper->map( array_merge( $base, [ 'Status' => '' ] ) );
	$check( 'absent status defaults to publish', ( $blank['post']['post_status'] ?? '' ) === 'publish' );
}

echo "\n" . ( $fail ? "{$fail} CHECK(S) FAILED\n" : "ALL PASS\n" );
exit( $fail ? 1 : 0 );
