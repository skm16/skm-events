<?php
/**
 * Post-cutover URL verification: do the OLD TEC urls still resolve?
 * Resolves internally via url_to_postid (no HTTP), so it can check hundreds fast.
 * READ-ONLY.
 */
global $wpdb;
$fail = 0;

// Rebuild each TEC url from the TEC post itself, then ask WP to resolve it.
$cases = [
	[ 'tribe_events',    'skm_event',           '_skm_import_tec_id',       'event' ],
	[ 'tribe_venue',     'skm_event_venue',     '_skm_import_tec_venue_id', 'venue' ],
	[ 'tribe_organizer', 'skm_event_organizer', '_skm_import_tec_org_id',   'organizer' ],
];

foreach ( $cases as [ $tec_pt, $skm_pt, $key, $base ] ) {
	printf( "=== /%s/<slug>/ ===\n", $base );

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT t.post_name tec_slug, s.ID skm_id, s.post_status
		 FROM {$wpdb->posts} t
		 JOIN {$wpdb->postmeta} m ON m.meta_key = %s AND m.meta_value = t.ID
		 JOIN {$wpdb->posts} s ON s.ID = m.post_id AND s.post_type = %s
		 WHERE t.post_type = %s AND t.post_status = 'publish'
		   AND s.post_status = 'publish' AND t.post_name <> ''",
		$key, $skm_pt, $tec_pt
	) );

	$ok = 0; $broken = [];
	foreach ( $rows as $r ) {
		$url = home_url( '/' . $base . '/' . $r->tec_slug . '/' );
		$id  = url_to_postid( $url );
		if ( $id === (int) $r->skm_id ) {
			$ok++;
		} else {
			$broken[] = [ $url, $id, (int) $r->skm_id ];
		}
	}

	printf( "  checked: %d\n", count( $rows ) );
	printf( "  resolve to the right post: %d\n", $ok );
	printf( "  broken: %d\n", count( $broken ) );
	foreach ( array_slice( $broken, 0, 6 ) as $b ) {
		printf( "    %s\n      resolved to %d, expected %d\n",
			str_replace( home_url(), '', $b[0] ), $b[1], $b[2] );
	}
	if ( count( $rows ) ) {
		printf( "  => %.1f%% of published %s URLs preserved\n",
			100 * $ok / count( $rows ), $tec_pt );
	}
	$fail += count( $broken );
	echo "\n";
}

echo "=== archive + category ===\n";
printf( "  /events/ archive link: %s\n", get_post_type_archive_link( 'skm_event' ) );
foreach ( get_terms( [ 'taxonomy' => 'skm_event_category', 'hide_empty' => false ] ) as $t ) {
	printf( "    %-22s %s\n", $t->slug, get_term_link( $t ) );
}

echo "\n" . ( $fail ? "{$fail} URL(S) BROKEN\n" : "ALL SAMPLED URLS RESOLVE\n" );
