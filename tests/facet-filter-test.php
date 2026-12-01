<?php
/**
 * Facet filtering: Host (organizer), Topics (tag), Event Type (category).
 *
 * These replace The Events Calendar's Filter Bar, which had no SKM equivalent.
 * The organizer facet is the one with real machinery behind it: ACF stores
 * `organizers` as a single serialized array that meta_query cannot match
 * safely, so MetaSync mirrors it to flat `_skm_organizer_id` rows and the
 * repository queries those.
 *
 * Runs against live content, so exact counts are not asserted — the invariants
 * are. Creates and changes nothing.
 *
 * Run: wp eval-file wp-content/plugins/skm-events/tests/facet-filter-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "
" );
	exit( 1 );
}

$repo = new \SkmEvents\Events\EventRepository();
$fail = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

// Wide window so past events count too — makes the numbers deterministic.
$win = [ 'from' => '2023-01-01', 'to' => '2028-01-01', 'limit' => 2000 ];
$total = $repo->query( $win )['total'];
printf( "baseline (all events in window): %d\n\n", $total );

echo "=== Event Type (category) ===\n";
foreach ( [ 'in-person', 'online', 'hybrid' ] as $slug ) {
	$n = $repo->query( $win + [ 'category' => $slug ] )['total'];
	printf( "  %-12s %d\n", $slug, $n );
	$check( "category '{$slug}' narrows the set", $n > 0 && $n < $total );
}

echo "\n=== multi-select ORs within a facet ===\n";
$inPerson = $repo->query( $win + [ 'category' => 'in-person' ] )['total'];
$online   = $repo->query( $win + [ 'category' => 'online' ] )['total'];
$either   = $repo->query( $win + [ 'category' => 'in-person,online' ] )['total'];
printf( "  in-person=%d online=%d either=%d\n", $inPerson, $online, $either );
$check( 'OR is at least the larger single facet', $either >= max( $inPerson, $online ) );
$check( 'OR is at most the sum (overlap allowed)', $either <= $inPerson + $online );

echo "\n=== Topics (tag) ===\n";
$tagged = $repo->query( $win + [ 'tag' => 'arbitration' ] )['total'];
printf( "  tag 'arbitration': %d\n", $tagged );
$check( 'tag facet narrows the set', $tagged > 0 && $tagged < $total );

echo "\n=== Host (organizer) — the net-new facet ===\n";
global $wpdb;
$orgId = (int) $wpdb->get_var(
	"SELECT meta_value FROM {$wpdb->postmeta} m
	 JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type='skm_event'
	 WHERE m.meta_key='_skm_organizer_id'
	 GROUP BY meta_value ORDER BY COUNT(*) DESC LIMIT 1"
);
// Published only — the front end never shows drafts, so the index count alone
// would overstate the expectation.
$expected = (int) $wpdb->get_var( $wpdb->prepare(
	"SELECT COUNT(DISTINCT m.post_id) FROM {$wpdb->postmeta} m
	 JOIN {$wpdb->posts} p ON p.ID = m.post_id
	 AND p.post_type='skm_event' AND p.post_status='publish'
	 WHERE m.meta_key='_skm_organizer_id' AND m.meta_value=%d",
	$orgId
) );
$got = $repo->query( $win + [ 'organizer' => (string) $orgId ] )['total'];
printf( "  organizer #%d (%s): indexed on %d events, query returns %d\n",
	$orgId, substr( (string) get_the_title( $orgId ), 0, 34 ), $expected, $got );
$check( 'organizer facet works at all', $got > 0 );
$check( 'organizer facet matches the index', $got === $expected );

echo "\n=== facets AND together ===\n";
$combo = $repo->query( $win + [ 'category' => 'in-person', 'organizer' => (string) $orgId ] )['total'];
printf( "  in-person AND organizer #%d: %d\n", $orgId, $combo );
$check( 'combination is no larger than either facet alone', $combo <= min( $inPerson, $got ) );

echo "\n=== a co-hosted event is findable by EITHER host ===\n";
$multi = $wpdb->get_var(
	"SELECT post_id FROM {$wpdb->postmeta} m
	 JOIN {$wpdb->posts} p ON p.ID=m.post_id AND p.post_type='skm_event'
	 WHERE m.meta_key='_skm_organizer_id'
	 GROUP BY post_id HAVING COUNT(*) >= 3 LIMIT 1"
);
$hosts = array_map( 'intval', get_post_meta( (int) $multi, '_skm_organizer_id', false ) );
printf( "  event #%s has %d hosts\n", $multi, count( $hosts ) );
$foundByAll = true;
foreach ( $hosts as $h ) {
	$ids = array_map( static fn( $o ) => (int) $o->post_id, $repo->query( $win + [ 'organizer' => (string) $h, 'limit' => 2000 ] )['occurrences'] );
	$in  = in_array( (int) $multi, $ids, true );
	printf( "    host #%-6s -> event found: %s\n", $h, $in ? 'yes' : 'NO' );
	$foundByAll = $foundByAll && $in;
}
$check( 'co-hosted event found under every one of its hosts', $foundByAll );

echo "\n=== nonsense input is rejected, not fatal ===\n";
$bogus = $repo->query( $win + [ 'category' => 'no-such-slug' ] )['total'];
$check( 'unknown slug returns 0, no error', $bogus === 0 );
$inject = $repo->query( $win + [ 'organizer' => "1 OR 1=1" ] )['total'];
$check( 'non-numeric organizer is sanitized', $inject === 0 || $inject < $total );

echo "\n=== no facet offers a dead end ===\n";
// Every option the sidebar renders must return at least one event. An option
// that yields "no events found" is worse than no option: it reads as broken.
$html = \SkmEvents\Frontend\TemplateLoader::render(
	'partials/toolbar.php',
	[ 'state' => \SkmEvents\Frontend\ViewState::fromRequest( [], [], home_url( '/events/' ) ) ]
);

$dead = [];
foreach ( [ 'skm_org' => 'organizer', 'skm_tag' => 'tag', 'skm_cat' => 'category' ] as $param => $arg ) {
	preg_match_all(
		'/name="' . preg_quote( $param, '/' ) . '\[\]"\s+value="([^"]+)"/',
		$html,
		$m
	);
	$checked = 0;
	foreach ( $m[1] as $value ) {
		// Query without a date window: an option is only dead if it matches
		// nothing at all, not merely nothing upcoming.
		$n = $repo->query( [ $arg => $value, 'limit' => 1, 'from' => '2000-01-01', 'to' => '2099-01-01' ] )['total'];
		if ( $n === 0 ) { $dead[] = "{$param}={$value}"; }
		$checked++;
	}
	printf( "  %-10s %d option(s) checked\n", $param, $checked );
}
$check( 'every rendered facet option matches at least one event', $dead === [],
	$dead ? count( $dead ) . ' dead: ' . implode( ', ', array_slice( $dead, 0, 3 ) ) : 'none' );

echo "\n" . ( $fail ? "{$fail} CHECK(S) FAILED\n" : "ALL FACET CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
