<?php
/**
 * TecSource reads TEC data with checked raw SQL from a database WordPress did
 * not boot on. Read-only: writes nothing to the site.
 *
 * Run: wp eval-file app/public/wp-content/plugins/skm-events/tests/tec-source-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

require_once __DIR__ . '/support/TecFixtureDb.php';

use SkmEvents\Migrate\TecSource;
use SkmTest\TecFixtureDb;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};
$threw = static function ( callable $f, string $needle = '' ): bool {
	try { $f(); return false; } catch ( \Throwable $e ) { return $needle === '' || strpos( $e->getMessage(), $needle ) !== false; }
};

$fx     = TecFixtureDb::create();
$empty  = TecFixtureDb::create();
$broken = TecFixtureDb::create();
try {
	$parent = $fx->term( 'tribe_events_cat', 'FX Parent', 'fx-parent', 0, [ 'category_color' => '#ff6b18', 'note' => 'a\\b' ] );
	$child  = $fx->term( 'tribe_events_cat', 'FX Child', 'fx-child', $parent );
	$tag    = $fx->term( 'post_tag', 'FX Tag', 'fx-tag' );
	$blog   = $fx->term( 'post_tag', 'FX Blog', 'fx-blog' );
	$venue  = $fx->post( 'tribe_venue', [ 'post_title' => 'FX Venue' ], [ '_VenueCity' => 'New York' ] );
	$orgA   = $fx->post( 'tribe_organizer', [ 'post_title' => 'FX Org A' ] );
	$orgB   = $fx->post( 'tribe_organizer', [ 'post_title' => 'FX Org B' ] );
	$unused = $fx->post( 'tribe_organizer', [ 'post_title' => 'FX Org only on a trashed event' ] );
	$series = $fx->post( 'tribe_event_series', [ 'post_title' => 'FX Series' ] );
	$att    = $fx->post( 'attachment', [], [ '_wp_attached_file' => '2026/09/my logo.png' ] );
	$event  = $fx->post( 'tribe_events', [ 'post_title' => 'FX Event', 'post_name' => 'fx-event', 'menu_order' => -1 ], [
		'_EventStartDate'   => '2030-05-01 10:00:00',
		'_EventVenueID'     => $venue,
		'_EventOrganizerID' => [ $orgA, $orgB ],
		'_thumbnail_id'     => $att,
	] );
	$fx->relate( $event, $child );
	$fx->relate( $event, $tag );
	$fx->series( $event, $series );
	$draft = $fx->post( 'tribe_events', [ 'post_status' => 'draft' ] );
	$trash = $fx->post( 'tribe_events', [ 'post_status' => 'trash' ], [ '_EventOrganizerID' => $unused ] );
	$post  = $fx->post( 'post' );
	$fx->relate( $post, $blog );

	// A plugin table that ends in "options" but is not a WordPress options table must not break prefix detection.
	$fx->db->query( 'CREATE TABLE `x_options` ( id INT NOT NULL )' );

	$src = TecSource::for_database( $fx->name ); // prefix auto-detected

	echo "=== availability ===\n";
	$check( 'fixture has TEC data', $src->is_available() );
	$check( 'a database without TEC events has none', ! TecSource::for_database( $empty->name )->is_available() );
	$check( 'site source constructs', TecSource::for_site() instanceof TecSource );
	$check( 'prefix detection ignores an *_options table without option_name', $src->site_url() === $fx->siteUrl && $src->count_events() === 2 );

	echo "\n=== events ===\n";
	$check( 'count excludes trash', $src->count_events() === 2 );
	$rows = $src->event_rows( 0, 10 );
	$row  = $rows[0];
	$check( 'ordered by ID, trash excluded', array_column( $rows, 'ID' ) === [ (string) $event, (string) $draft ] );
	$check( 'post columns under export names', $row['Title'] === 'FX Event' && $row['post_name'] === 'fx-event' && $row['Menu Order'] === '-1' );
	$check( 'local and GMT dates', $row['Date'] === $fx->postDate && $row['date_gmt'] === $fx->postDateGmt );
	$check( 'meta under its own key', $row['_EventStartDate'] === '2030-05-01 10:00:00' );
	$check( 'every co-organizer kept', $row['_EventOrganizerID'] === $orgA . '|' . $orgB );
	$check( 'category term ids', $row['category_term_ids'] === (string) $child );
	$check( 'tag term ids', $row['tag_term_ids'] === (string) $tag );
	$check( 'thumbnail file', $row['thumbnail_file'] === '2026/09/my logo.png' );
	$check( 'image URL from the SOURCE siteurl', $row['Image URL'] === $fx->siteUrl . '/wp-content/uploads/2026/09/my%20logo.png' );
	$check( 'paging', count( $src->event_rows( 1, 10 ) ) === 1 );

	echo "\n=== relations ===\n";
	$work = $src->relation_work();
	$check( 'referenced venue, organizers, series — trashed-event refs excluded', $work === [
		[ 'kind' => 'venue', 'id' => $venue ],
		[ 'kind' => 'organizer', 'id' => $orgA ],
		[ 'kind' => 'organizer', 'id' => $orgB ],
		[ 'kind' => 'series', 'id' => $series ],
	] );
	$rel = $src->relation_rows( $work );
	$check( 'relation rows carry their meta', $rel[0]['kind'] === 'venue' && $rel[0]['row']['_VenueCity'] === 'New York' );
	$check( 'series pairs', $src->series_pairs() === [ [ (string) $event, (string) $series ] ] );

	echo "\n=== terms ===\n";
	$terms = $src->terms();
	$ids   = array_column( $terms, 'term_id' );
	$byId  = array_column( $terms, null, 'term_id' );
	$check( 'blog-only tag excluded', ! isset( $byId[ $blog ] ) );
	$check( 'event tag included', isset( $byId[ $tag ] ) );
	$check( 'parent before child', array_search( $parent, $ids, true ) < array_search( $child, $ids, true ) );
	$check( 'term meta read, backslash intact', $byId[ $parent ]['meta']['category_color'] === [ '#ff6b18' ] && $byId[ $parent ]['meta']['note'] === [ 'a\\b' ] );
	$check( 'child knows its parent', $byId[ $child ]['parent'] === $parent );

	echo "\n=== statuses, titles, max id ===\n";
	$st = $src->statuses( 'event' );
	$check( 'statuses include trash and draft', ( $st[ $trash ] ?? '' ) === 'trash' && ( $st[ $draft ] ?? '' ) === 'draft' );
	$check( 'identities by kind and ID (other kinds ignored)', $src->identities( 'event', [ $event, $venue, 999 ] ) === [ $event => [ 'title' => 'FX Event', 'slug' => 'fx-event', 'date_gmt' => $fx->postDateGmt ] ] );
	$check( 'site url', $src->site_url() === $fx->siteUrl );
	$aliased = TecSource::for_database( $fx->name );
	$aliased->identify_as( 'https://renamed.example' );
	$check( 'identify_as changes the identity, not where files are downloaded from', $aliased->site_url() === 'https://renamed.example'
		&& $aliased->uploads_base() === $fx->siteUrl . '/wp-content/uploads' );

	echo "\n=== bad input ===\n";
	$check( 'rejects an unsafe database name', $threw( static fn() => TecSource::for_database( 'x`; DROP' ) ) );
	$check( 'rejects a missing database', $threw( static fn() => TecSource::for_database( 'skm_no_such_db_' . bin2hex( random_bytes( 3 ) ) ) ) );
	$check( 'rejects an unsafe prefix', $threw( static fn() => TecSource::for_database( $fx->name, 'wp_; --' ) ) );

	// An options table whose read fails (discarded tablespace) must stop prefix detection, not silently drop out of it.
	$empty->db->query( 'CREATE TABLE `y_options` ( option_name varchar(191) NOT NULL, option_value longtext )' );
	$empty->db->query( 'ALTER TABLE `y_options` DISCARD TABLESPACE' );
	$check( 'a failed read during prefix detection throws, never reads as no candidate', $threw( static fn() => TecSource::for_database( $empty->name ), 'Reading the source database failed' ) );
	$check( 'an explicit prefix bypasses detection', TecSource::for_database( $empty->name, 'wp_' ) instanceof TecSource );

	echo "\n=== read failures throw; they never read as empty data ===\n";
	$broken->post( 'tribe_events', [], [ '_EventStartDate' => '2030-01-01 10:00:00' ] );
	$broken->term( 'tribe_events_cat', 'Broken Cat', 'broken-cat' );
	$bsrc = TecSource::for_database( $broken->name );
	$broken->rename_table( 'postmeta', 'postmeta_off' );
	$check( 'event rows throw when postmeta cannot be read', $threw( static fn() => $bsrc->event_rows( 0, 10 ), 'Reading the source database failed' ) );
	$broken->rename_table( 'termmeta', 'termmeta_off' );
	$check( 'terms throw when termmeta cannot be read', $threw( static fn() => $bsrc->terms(), 'Reading the source database failed' ) );
	$broken->rename_table( 'posts', 'posts_off' );
	$check( 'statuses throw when posts cannot be read', $threw( static fn() => $bsrc->statuses( 'event' ), 'Reading the source database failed' ) );
	$check( 'identities throw when posts cannot be read', $threw( static fn() => $bsrc->identities( 'event', [ 1 ] ), 'Reading the source database failed' ) );
} finally {
	$fx->drop();
	$empty->drop();
	$broken->drop();
}

echo $fail === 0 ? "\nALL TEC SOURCE CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
