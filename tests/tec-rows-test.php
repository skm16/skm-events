<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/tec-rows-test.php
require __DIR__ . '/../src/Migrate/TecRows.php';

use SkmEvents\Migrate\TecRows;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

// --- post_row: post columns under the CSV-era names the mappers read ---
$post = [
	'ID' => 101, 'post_title' => 'Gala', 'post_content' => 'Body', 'post_excerpt' => 'Short',
	'post_date' => '2026-01-02 03:04:05', 'post_date_gmt' => '2026-01-02 08:04:05', 'post_status' => 'draft',
	'post_name' => 'gala', 'post_modified_gmt' => '2026-09-22 15:04:34', 'menu_order' => -1,
];
$meta = [
	'_EventStartDate'   => [ '2030-05-01 10:00:00' ],
	'_EventOrganizerID' => [ '7', '', '9' ],            // repeated rows: keep every value
	'_EventVenueID'     => [ '5' ],
	'_tribe_featured'   => [ '', '1' ],                 // first NON-EMPTY value
	'Title'             => [ 'meta must not win' ],
];
$row = TecRows::post_row( $post, $meta, [ 12, 13 ], [ 40 ], '2026/09/my logo.png', 'https://example.org/wp-content/uploads' );
check( 'ID', $row['ID'] === '101', $fail );
check( 'Title from the post, not a same-named meta key', $row['Title'] === 'Gala', $fail );
check( 'Content / Excerpt / Date / Status', $row['Content'] === 'Body' && $row['Excerpt'] === 'Short' && $row['Date'] === '2026-01-02 03:04:05' && $row['Status'] === 'draft', $fail );
check( 'GMT date carried', $row['date_gmt'] === '2026-01-02 08:04:05', $fail );
check( 'Menu Order carries sticky -1', $row['Menu Order'] === '-1', $fail );
check( 'post_name + modified_gmt', $row['post_name'] === 'gala' && $row['modified_gmt'] === '2026-09-22 15:04:34', $fail );
check( 'meta under its own key', $row['_EventStartDate'] === '2030-05-01 10:00:00', $fail );
check( 'repeated organizer rows joined, blanks dropped', $row['_EventOrganizerID'] === '7|9', $fail );
check( 'single-value meta takes first non-empty', $row['_tribe_featured'] === '1', $fail );
check( 'category / tag term ids', $row['category_term_ids'] === '12|13' && $row['tag_term_ids'] === '40', $fail );
check( 'thumbnail file', $row['thumbnail_file'] === '2026/09/my logo.png', $fail );
check( 'image URL encoded per segment', $row['Image URL'] === 'https://example.org/wp-content/uploads/2026/09/my%20logo.png', $fail );
$bare = TecRows::post_row( [ 'ID' => 5 ], [] );
check( 'missing parts become empty strings', $bare['Title'] === '' && $bare['Image URL'] === '' && $bare['date_gmt'] === '' && $bare['category_term_ids'] === '', $fail );

// --- uploads base ---
check( 'upload_url_path wins', TecRows::uploads_base( 'https://a.org', 'https://cdn.a.org/up/' ) === 'https://cdn.a.org/up', $fail );
check( 'default under siteurl', TecRows::uploads_base( 'https://a.org/', '' ) === 'https://a.org/wp-content/uploads', $fail );
check( 'no siteurl -> empty', TecRows::uploads_base( '', '' ) === '', $fail );
check( 'image_url empty when no base', TecRows::image_url( '', '2026/09/x.png' ) === '', $fail );

// --- needs_update ---
check( 'source newer than stamp -> update', TecRows::needs_update( '2026-09-22 10:00:00', '2026-09-21 10:00:00', '2026-09-30 00:00:00' ), $fail );
check( 'source equal to stamp -> no update', ! TecRows::needs_update( '2026-09-22 10:00:00', '2026-09-22 10:00:00', '2020-01-01 00:00:00' ), $fail );
check( 'no stamp (old importer): falls back to SKM modified', TecRows::needs_update( '2026-09-22 10:00:00', '', '2026-09-21 10:00:00' ), $fail );
check( 'no stamp, SKM newer -> no update', ! TecRows::needs_update( '2026-09-20 10:00:00', '', '2026-09-21 10:00:00' ), $fail );
check( 'zero source date never updates', ! TecRows::needs_update( '0000-00-00 00:00:00', '', '2026-09-21 10:00:00' ), $fail );
check( 'retry state always updates, even when nothing changed', TecRows::needs_update( '2026-09-22 10:00:00', '2026-09-22 10:00:00', '2026-09-30 00:00:00', true ), $fail );

// --- allow_missing_removals: per kind, 10%, NO absolute floor ---
check( 'nothing missing is fine', TecRows::allow_missing_removals( 0, 5 ), $fail );
check( '25 of 25 refused', ! TecRows::allow_missing_removals( 25, 25 ), $fail );
check( '1 of 8 refused (small collections are never auto-trashed)', ! TecRows::allow_missing_removals( 1, 8 ), $fail );
check( '1 of 10 allowed', TecRows::allow_missing_removals( 1, 10 ), $fail );
check( '100 of 1000 allowed', TecRows::allow_missing_removals( 100, 1000 ), $fail );
check( '101 of 1000 refused', ! TecRows::allow_missing_removals( 101, 1000 ), $fail );

// --- same_origin: 80% of already-migrated items must match the source ---
check( 'first run (nothing migrated) is allowed', TecRows::same_origin( 0, 0 ), $fail );
check( '80 of 100 matches', TecRows::same_origin( 80, 100 ), $fail );
check( '79 of 100 refused', ! TecRows::same_origin( 79, 100 ), $fail );
check( '4 of 5 matches', TecRows::same_origin( 4, 5 ), $fail );
check( 'unrelated source refused', ! TecRows::same_origin( 0, 2240 ), $fail );

// --- same_item (legacy bootstrap): title, or slug AND publish date ---
$here = [ 'title' => 'Annual Gala', 'slug' => 'annual-gala', 'date_gmt' => '2025-03-01 15:00:00' ];
check( 'same title', TecRows::same_item( $here, [ 'title' => 'Annual  GALA', 'slug' => 'x', 'date_gmt' => '2020-01-01 00:00:00' ] ), $fail );
check( 'renamed in TEC: slug and date still match', TecRows::same_item( $here, [ 'title' => 'Annual Gala 2025', 'slug' => 'annual-gala', 'date_gmt' => '2025-03-01 15:00:00' ] ), $fail );
check( 'a common slug alone is not a match', ! TecRows::same_item( $here, [ 'title' => 'Board Meeting', 'slug' => 'annual-gala', 'date_gmt' => '2019-06-01 13:00:00' ] ), $fail );
check( 'a date alone is not a match', ! TecRows::same_item( $here, [ 'title' => 'Gala 2025', 'slug' => 'gala-2025', 'date_gmt' => '2025-03-01 15:00:00' ] ), $fail );
$blank = [ 'title' => '', 'slug' => '', 'date_gmt' => '0000-00-00 00:00:00' ];
check( 'empty titles, empty slugs and zero dates never count as a match', ! TecRows::same_item( $blank, $blank ), $fail );

// --- is_origin_of: recorded provenance decides; content only for legacy items ---
$board = [ 'title' => 'Board Meeting', 'slug' => 'board-meeting', 'date_gmt' => '2025-03-01 15:00:00' ];
check( 'same recorded site, renamed and re-slugged: still the origin', TecRows::is_origin_of( 'http://A.example/', 'https://a.example', $board, [ 'title' => 'Board', 'slug' => 'board', 'date_gmt' => '2020-01-01 00:00:00' ] ), $fail );
check( 'another recorded site is never the origin, even with identical content', ! TecRows::is_origin_of( 'https://b.example', 'https://a.example', $board, $board ), $fail );
check( 'legacy item: bootstrapped by title', TecRows::is_origin_of( 'https://b.example', '', $board, [ 'title' => 'Board Meeting', 'slug' => 'x', 'date_gmt' => '2020-01-01 00:00:00' ] ), $fail );
check( 'legacy item: a common slug alone does not bootstrap', ! TecRows::is_origin_of( 'https://b.example', '', $board, [ 'title' => 'AGM', 'slug' => 'board-meeting', 'date_gmt' => '2020-01-01 00:00:00' ] ), $fail );
check( 'no record of that ID and type in the source: not the origin', ! TecRows::is_origin_of( 'https://a.example', 'https://a.example', $board, null ), $fail );

// --- from_other_source ---
check( 'no recorded source (old CSV importer) is not "other"', ! TecRows::from_other_source( '', 'https://example.org' ), $fail );
check( 'same site, different scheme/case/trailing slash', ! TecRows::from_other_source( 'https://example.org', 'http://EXAMPLE.org/' ), $fail );
check( 'a different site is other', TecRows::from_other_source( 'https://example.org', 'https://example.local' ), $fail );

// --- trash_is_reversible ---
check( 'trash is reversible with EMPTY_TRASH_DAYS > 0', TecRows::trash_is_reversible( 30 ), $fail );
check( 'trash is permanent with EMPTY_TRASH_DAYS = 0', ! TecRows::trash_is_reversible( 0 ), $fail );

// --- meta_value: safe unserialize ---
check( 'plain string unchanged', TecRows::meta_value( '#ff6b18' ) === '#ff6b18', $fail );
check( 'serialized array -> array', TecRows::meta_value( 'a:2:{i:0;s:3:"red";i:1;s:4:"blue";}' ) === [ 'red', 'blue' ], $fail );
check( 'nested array', TecRows::meta_value( 'a:1:{s:4:"opts";a:1:{s:5:"shade";s:4:"dark";}}' ) === [ 'opts' => [ 'shade' => 'dark' ] ], $fail );
check( 'serialized string -> string', TecRows::meta_value( 's:5:"hello";' ) === 'hello', $fail );
check( 'serialized false -> false', TecRows::meta_value( 'b:0;' ) === false, $fail );
check( 'objects are never instantiated', TecRows::meta_value( 'O:8:"stdClass":0:{}' ) instanceof __PHP_Incomplete_Class, $fail );
check( 'broken serialization kept as the raw string', TecRows::meta_value( 'a:broken' ) === 'a:broken', $fail );

// --- norm_title ---
check( 'titles compare normalised', TecRows::norm_title( "  Ann &amp; Bob <b>Gala</b>\n " ) === 'ann & bob gala', $fail );

// --- detect_prefix ---
check( 'one options table -> its prefix', TecRows::detect_prefix( [ 'rws_options' ] ) === 'rws_', $fail );
check( 'two candidates -> ambiguous', TecRows::detect_prefix( [ 'wp_options', 'rws_options' ] ) === null, $fail );
check( 'none -> null', TecRows::detect_prefix( [] ) === null, $fail );

// --- identifiers ---
check( 'db name ok', TecRows::valid_db_name( 'prod_snapshot' ) && TecRows::valid_db_name( 'site-1' ), $fail );
check( 'db name with ; refused', ! TecRows::valid_db_name( 'x; DROP' ), $fail );
check( 'db name with backtick refused', ! TecRows::valid_db_name( 'x`y' ), $fail );
check( 'db name with dot refused', ! TecRows::valid_db_name( 'bad.name' ), $fail );
check( 'db name with trailing newline refused', ! TecRows::valid_db_name( "x\n" ), $fail );
check( 'prefix ok', TecRows::valid_prefix( 'rws_' ), $fail );
check( 'prefix with dash refused', ! TecRows::valid_prefix( 'wp-' ), $fail );
check( 'empty prefix refused', ! TecRows::valid_prefix( '' ), $fail );

// --- parents_first ---
$terms = [
	[ 'term_id' => 30, 'parent' => 0, 'taxonomy' => 'post_tag' ],
	[ 'term_id' => 21, 'parent' => 20, 'taxonomy' => 'tribe_events_cat' ],
	[ 'term_id' => 22, 'parent' => 21, 'taxonomy' => 'tribe_events_cat' ],
	[ 'term_id' => 20, 'parent' => 0, 'taxonomy' => 'tribe_events_cat' ],
	[ 'term_id' => 50, 'parent' => 51, 'taxonomy' => 'tribe_events_cat' ], // cycle 50 <-> 51
	[ 'term_id' => 51, 'parent' => 50, 'taxonomy' => 'tribe_events_cat' ],
];
$order = array_column( TecRows::parents_first( $terms ), 'term_id' );
check( 'grandparent, parent, child, then tags last', array_search( 20, $order, true ) < array_search( 21, $order, true ) && array_search( 21, $order, true ) < array_search( 22, $order, true ) && end( $order ) === 30, $fail );
check( 'a parent cycle does not hang and keeps every term', count( $order ) === 6, $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
