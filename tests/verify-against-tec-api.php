<?php
declare( strict_types = 1 );

/**
 * Dev/QA verifier: diff what SKM Events shows against the live The Events
 * Calendar REST API (the "what the old site showed" oracle). NOT loaded by the plugin.
 *
 * Step 1 — fetch the live API pages (repeat page=N until total_pages is reached):
 *   mkdir -p /tmp/tecapi
 *   for p in 1 2 3 4; do
 *     curl -s "https://<site>/wp-json/tribe/events/v1/events?start_date=2026-07-01&end_date=2027-06-30&per_page=50&page=$p&status=publish" \
 *       -o /tmp/tecapi/tec_p$p.json
 *   done
 *
 * Step 2 — from the site root:
 *   wp eval-file wp-content/plugins/skm-events/tests/verify-against-tec-api.php /tmp/tecapi 2026-07-01 2027-06-30
 *
 * Reports per (title, Y-m-d H:i): matches, MISSING (TEC showed, SKM does not) and
 * EXTRA (SKM shows, TEC did not).
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . " <api-dir> <from Y-m-d> <to Y-m-d>\n" );
	exit( 1 );
}

[ $apiDir, $winStart, $winEnd ] = array_pad( (array) ( $args ?? [] ), 3, '' );
if ( $apiDir === '' || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $winStart ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $winEnd ) ) {
	WP_CLI::error( 'Usage: wp eval-file verify-against-tec-api.php <api-dir> <from Y-m-d> <to Y-m-d>' );
}

$norm = static fn( string $t ): string => \SkmEvents\Migrate\TecRows::norm_title( $t );

$tec = [];
foreach ( glob( rtrim( $apiDir, '/' ) . '/tec_p*.json' ) ?: [] as $page ) {
	$data = json_decode( (string) file_get_contents( $page ), true );
	foreach ( (array) ( $data['events'] ?? [] ) as $e ) {
		$title = (string) ( $e['title'] ?? '' );
		$start = (string) ( $e['start_date'] ?? '' );
		if ( $title !== '' && $start !== '' ) {
			$when                                 = substr( $start, 0, 16 );
			$tec[ $norm( $title ) . '@' . $when ] = [ 'title' => $title, 'when' => $when ];
		}
	}
}

$ours   = [];
$result = ( new \SkmEvents\Events\EventRepository() )->query( [ 'from' => $winStart, 'to' => $winEnd, 'paginate' => false ] );
foreach ( $result['occurrences'] as $o ) {
	$when                                     = $o->start->format( 'Y-m-d H:i' );
	$ours[ $norm( $o->title ) . '@' . $when ] = [ 'title' => $o->title, 'when' => $when ];
}

$missing = array_diff_key( $tec, $ours );
$extra   = array_diff_key( $ours, $tec );
printf( "Window: %s .. %s\nTEC occurrences: %d  |  SKM: %d  |  Match: %d\n\n", $winStart, $winEnd, count( $tec ), count( $ours ), count( array_intersect_key( $tec, $ours ) ) );
foreach ( [ 'MISSING — TEC showed, SKM does not' => $missing, 'EXTRA — SKM shows, TEC did not' => $extra ] as $label => $set ) {
	printf( "=== %s (%d) ===\n", $label, count( $set ) );
	$list = array_values( $set );
	usort( $list, static fn( $a, $b ) => $a['when'] <=> $b['when'] );
	foreach ( $list as $x ) {
		echo '  ' . $x['when'] . '  ' . $x['title'] . "\n";
	}
	echo "\n";
}
