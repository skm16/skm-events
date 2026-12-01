<?php
/**
 * TermMirror: TEC categories/tags -> SKM terms with slug, parent, description
 * and every term meta value (scalar, serialized, nested, repeated); adoption of
 * pre-existing terms; dry run writes nothing. Runs in an isolated destination.
 *
 * Run: wp eval-file app/public/wp-content/plugins/skm-events/tests/term-mirror-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

require_once __DIR__ . '/support/TecFixtureDb.php';
require_once __DIR__ . '/support/TecDestination.php';

use SkmEvents\Migrate\TermMirror;
use SkmTest\TecDestination;
use SkmTest\TecFixtureDb;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

$dest = TecDestination::isolate();
try {
	$u      = bin2hex( random_bytes( 3 ) );
	$base   = TecFixtureDb::ID_BASE;
	$parent = [ 'term_id' => $base + 101, 'taxonomy' => 'tribe_events_cat', 'name' => "FX Parent $u", 'slug' => "skm-fx-parent-$u", 'parent' => 0, 'description' => 'Top level',
		'meta' => [
			'category_color'  => [ '#ff6b18' ],
			'_category_color' => [ 'field_6776c55749962' ],
			'note'            => [ 'a\\b' ],
			'palette'         => [ 'a:2:{i:0;s:3:"red";i:1;s:4:"blue";}' ],
			'opts'            => [ 'a:1:{s:4:"opts";a:1:{s:5:"shade";s:4:"dark";}}' ],
			'multi'           => [ 'one', 'two' ],
		] ];
	$child  = [ 'term_id' => $base + 102, 'taxonomy' => 'tribe_events_cat', 'name' => "FX Child $u", 'slug' => "skm-fx-child-$u", 'parent' => $base + 101, 'description' => '', 'meta' => [] ];
	$tag    = [ 'term_id' => $base + 103, 'taxonomy' => 'post_tag', 'name' => "FX Tag $u", 'slug' => "skm-fx-tag-$u", 'parent' => 0, 'description' => '', 'meta' => [] ];
	$adopt  = [ 'term_id' => $base + 104, 'taxonomy' => 'tribe_events_cat', 'name' => "FX Adopt $u", 'slug' => "skm-fx-adopt-$u", 'parent' => 0, 'description' => '', 'meta' => [] ];
	$pre    = wp_insert_term( "FX Adopt $u", 'skm_event_category', [ 'slug' => "skm-fx-adopt-$u" ] );
	$preId  = (int) $pre['term_id'];

	$m = new TermMirror( 'https://source.example' );

	echo "=== dry run writes nothing ===\n";
	$dry = [ $m->sync( $parent, false ), $m->sync( $child, false ), $m->sync( $tag, false ), $m->sync( $adopt, false ) ];
	$check( 'new terms reported as created', $dry[0]['action'] === 'created' && $dry[1]['action'] === 'created' && $dry[2]['action'] === 'created' );
	$check( 'pre-existing same-slug term reported unchanged (adopted)', $dry[3]['action'] === 'unchanged' && $dry[3]['term_id'] === $preId );
	$check( 'no term created', get_term_by( 'slug', "skm-fx-parent-$u", 'skm_event_category' ) === false );
	$check( 'no stamp written on the adoptable term', get_term_meta( $preId, TermMirror::SOURCE_KEY, true ) === '' );

	echo "\n=== apply ===\n";
	$p  = $m->sync( $parent, true );
	$c  = $m->sync( $child, true );
	$t  = $m->sync( $tag, true );
	$a  = $m->sync( $adopt, true );
	$pt = get_term( $p['term_id'], 'skm_event_category' );
	$check( 'parent created with TEC slug + description', $p['action'] === 'created' && $pt->slug === "skm-fx-parent-$u" && $pt->description === 'Top level' );
	$check( 'child keeps its parent', (int) get_term( $c['term_id'], 'skm_event_category' )->parent === $p['term_id'] );
	$check( 'tag lands in skm_event_tag', get_term( $t['term_id'], 'skm_event_tag' ) instanceof WP_Term );
	$check( 'scalar term meta copied', get_term_meta( $p['term_id'], 'category_color', true ) === '#ff6b18' );
	$check( 'ACF reference meta copied', get_term_meta( $p['term_id'], '_category_color', true ) === 'field_6776c55749962' );
	$check( 'backslash in term meta survives', get_term_meta( $p['term_id'], 'note', true ) === 'a\\b' );
	$check( 'serialized array reads back as an array (not double-serialized)', get_term_meta( $p['term_id'], 'palette', true ) === [ 'red', 'blue' ] );
	$check( 'nested array reads back intact', get_term_meta( $p['term_id'], 'opts', true ) === [ 'opts' => [ 'shade' => 'dark' ] ] );
	$check( 'repeated meta rows all copied, in order', get_term_meta( $p['term_id'], 'multi', false ) === [ 'one', 'two' ] );
	$check( 'adopted the existing term (same id) and stamped it', $a['term_id'] === $preId && get_term_meta( $preId, TermMirror::SOURCE_KEY, true ) === (string) ( $base + 104 ) );
	$check( 'provenance recorded on every term written or adopted', get_term_meta( $p['term_id'], TermMirror::PROVENANCE_KEY, true ) === 'https://source.example'
		&& get_term_meta( $preId, TermMirror::PROVENANCE_KEY, true ) === 'https://source.example' );

	echo "\n=== another source never changes these terms ===\n";
	$foreign = ( new TermMirror( 'https://another-source.example' ) )->sync( [ 'name' => "Hijacked $u" ] + $child, true );
	$check( 'skipped, naming the source that wrote it', $foreign['action'] === 'skipped' && $foreign['term_id'] === $c['term_id'] && strpos( $foreign['warnings'][0], 'last written from https://source.example' ) !== false );
	$check( 'not renamed, provenance kept', get_term( $c['term_id'] )->name === "FX Child $u" && get_term_meta( $c['term_id'], TermMirror::PROVENANCE_KEY, true ) === 'https://source.example' );

	echo "\n=== re-run and change ===\n";
	$again = [ $m->sync( $parent, true ), $m->sync( $child, true ), $m->sync( $tag, true ) ];
	$check( 're-run changes nothing (serialized values compare equal)', array_column( $again, 'action' ) === [ 'unchanged', 'unchanged', 'unchanged' ] );
	$parent['name']                   = "FX Parent renamed $u";
	$parent['meta']['category_color'] = [ '#024686' ];
	$r = $m->sync( $parent, true );
	$check( 'rename + meta change -> updated', $r['action'] === 'updated' && get_term( $p['term_id'] )->name === "FX Parent renamed $u" && get_term_meta( $p['term_id'], 'category_color', true ) === '#024686' );

	echo "\n=== find and bad input ===\n";
	$check( 'source term ids resolve to SKM ids; unknown ones to 0', $m->find( $base + 102, 'skm_event_category' ) === $c['term_id'] && $m->find( 999999999, 'skm_event_category' ) === 0 );
	// Reject the identity lookup itself (a SELECT, not a write). It must throw,
	// never read as "not migrated yet", which would report or create a second copy.
	$needle = "'" . ( $base + 101 ) . "'";
	$reject = static fn( $q ) => stripos( ltrim( (string) $q ), 'SELECT' ) === 0 && strpos( (string) $q, TermMirror::SOURCE_KEY ) !== false
		&& strpos( (string) $q, $needle ) !== false ? 'SELECT * FROM skm_no_such_table' : $q;
	add_filter( 'query', $reject );
	$lookupError = '';
	try {
		( new TermMirror() )->sync( $parent, true );
	} catch ( \RuntimeException $e ) {
		$lookupError = $e->getMessage();
	}
	remove_filter( 'query', $reject );
	$check( 'a failed lookup throws instead of creating a duplicate', strpos( $lookupError, "Reading this site's database failed" ) !== false
		&& count( get_terms( [ 'taxonomy' => 'skm_event_category', 'hide_empty' => false, 'name' => "FX Parent renamed $u" ] ) ) === 1 );
	$check( 'unsupported taxonomy is an error, not a crash', $m->sync( [ 'taxonomy' => 'category' ] + $tag, true )['action'] === 'error' );

	echo "\n=== adoption is a checked read ===\n";
	$mk       = static fn( int $n, string $slug, string $name ): array => [ 'term_id' => $base + $n, 'taxonomy' => 'tribe_events_cat', 'name' => $name, 'slug' => $slug, 'parent' => 0, 'description' => '', 'meta' => [] ];
	$byName   = wp_insert_term( "FX AdoptName $u", 'skm_event_category', [ 'slug' => "skm-fx-had-another-slug-$u" ] );
	$claimed  = wp_insert_term( "FX Claimed $u", 'skm_event_category', [ 'slug' => "skm-fx-claimed-$u" ] );
	update_term_meta( $claimed['term_id'], TermMirror::SOURCE_KEY, (string) ( $base + 998 ) );
	$notAdopted = ( new TermMirror( 'https://source.example' ) )->sync( $mk( 201, "skm-fx-claimed-$u", "FX Claimed $u" ), false );
	$check( 'a term claimed by another source term is not adopted', $notAdopted['action'] === 'created' && $notAdopted['term_id'] === 0 );
	$byNameR = ( new TermMirror( 'https://source.example' ) )->sync( $mk( 202, "skm-fx-new-slug-$u", "FX AdoptName $u" ), false );
	$check( 'an unclaimed term with the same name is adopted when the slug differs', $byNameR['action'] === 'updated' && $byNameR['term_id'] === (int) $byName['term_id'] );
	// Reject the adoption SELECT itself, found by the not-yet-mirrored term's slug or
	// name (the identity lookup carries neither). A fresh mirror and source term make
	// lookup() return null, so adopt() really runs. A failed read must throw: read as
	// "nothing to adopt" it would create a duplicate, and read as "unclaimed" it would
	// steal a term from another source term.
	$adoptionFails = static function ( array $src, string $needle ): string {
		$reject = static fn( $q ) => stripos( ltrim( (string) $q ), 'SELECT' ) === 0 && strpos( (string) $q, $needle ) !== false ? 'SELECT * FROM skm_no_such_table' : $q;
		add_filter( 'query', $reject );
		$error = 'did not throw';
		try {
			( new TermMirror( 'https://source.example' ) )->sync( $src, false );
		} catch ( \RuntimeException $e ) {
			$error = $e->getMessage();
		}
		remove_filter( 'query', $reject );
		return $error;
	};
	$check( 'a failed adoption read by slug throws', strpos( $adoptionFails( $mk( 203, "skm-fx-reject-slug-$u", "FX RejectSlug $u" ), "skm-fx-reject-slug-$u" ), "Reading this site's database failed" ) !== false );
	$check( 'a failed adoption read by name throws', strpos( $adoptionFails( $mk( 204, "skm-fx-reject-name-$u", "FX RejectName $u" ), "FX RejectName $u" ), "Reading this site's database failed" ) !== false );
} finally {
	$dest->restore();
}

echo $fail === 0 ? "\nALL TERM MIRROR CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
