<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/series-map-test.php
require __DIR__ . '/../src/Import/SeriesMap.php';

use SkmEvents\Import\SeriesMap;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$map = SeriesMap::from_pairs( [ [ '3865', '4351' ], [ 3848, 4354 ], [ '', '9' ], [ '7', '' ] ] );
check( 'hit 3865 -> 4351', $map->series_id_for_event( '3865' ) === '4351', $fail );
check( 'int ids normalised to strings', $map->series_id_for_event( '3848' ) === '4354', $fail );
check( 'miss unknown -> empty', $map->series_id_for_event( '999' ) === '', $fail );
check( 'blank halves skipped', $map->series_id_for_event( '7' ) === '', $fail );
check( 'no conflicts', $map->conflict_count() === 0, $fail );

$refs = $map->referenced_series_ids( [ '3865' => true, '999' => true ] );
check( 'referenced includes 4351', isset( $refs['4351'] ), $fail );
check( 'referenced excludes 4354 (event not imported)', ! isset( $refs['4354'] ), $fail );
check( 'referenced ignores unmapped event', ! isset( $refs['999'] ), $fail );

$empty = SeriesMap::from_pairs( [] );
check( 'empty map is empty', $empty->is_empty(), $fail );
check( 'empty map misses', $empty->series_id_for_event( '3865' ) === '', $fail );
check( 'loaded map is not empty', ! $map->is_empty(), $fail );

$dup = SeriesMap::from_pairs( [ [ '4461', '4464' ], [ '4461', '4362' ] ] );
check( 'duplicate: last wins', $dup->series_id_for_event( '4461' ) === '4362', $fail );
check( 'conflict counted', $dup->conflict_count() === 1, $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
