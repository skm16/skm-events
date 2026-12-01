<?php
/**
 * Migrator integration: TEC fixtures (a throwaway source DB) -> SKM Events in a
 * throwaway CLONE of the site database. Nothing reaches the real site.
 * Every batch builds a fresh Migrator, as CLI runs and AJAX requests do.
 *
 * Run: wp eval-file app/public/wp-content/plugins/skm-events/tests/tec-migration-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

require_once __DIR__ . '/support/TecFixtureDb.php';
require_once __DIR__ . '/support/TecDestination.php';

use SkmEvents\Migrate\Migrator;
use SkmEvents\Migrate\TecSource;
use SkmEvents\Migrate\TermMirror;
use SkmTest\TecDestination;
use SkmTest\TecFixtureDb;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};

/**
 * A fresh Migrator, as every CLI run and AJAX batch builds. Only its TecSource (a database connection) is shared per database:
 * a wpdb connection is not released until the process ends (not even by gc_collect_cycles()), the server allows 151 at a time,
 * and one connection per batch ran this test out of them once it had enough multi-batch runs.
 */
$sources = [];
$make    = static function ( string $db ) use ( &$sources ): Migrator {
	return new Migrator( $sources[ $db ] ??= TecSource::for_database( $db ) );
};

/**
 * Run the phases (all by default) to completion, a fresh Migrator per batch. Every Migrator opens its own source connection, so a
 * small $limit is for ONE phase: a run of every phase at limit 1 would exhaust the database's connections.
 * @return array per-phase totals + rows + notices
 */
$runAll = static function ( string $db, bool $commit, int $limit = 25, array $phases = Migrator::PHASES ) use ( $make ): array {
	$out = [ 'rows' => [], 'notices' => [] ];
	foreach ( $phases as $phase ) {
		$t      = [ 'created' => 0, 'updated' => 0, 'trashed' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0 ];
		$offset = 0;
		do {
			$r = $make( $db )->process( $phase, $offset, $limit, $commit );
			foreach ( $t as $k => $v ) {
				$t[ $k ] += $r[ $k ];
			}
			foreach ( $r['rows'] as $row ) {
				$out['rows'][] = $row + [ 'phase' => $phase ];
			}
			$out['notices'] = array_merge( $out['notices'], $r['notices'] );
			$offset        += $r['processed'];
		} while ( ! $r['done'] && $r['processed'] > 0 );
		$out[ $phase ] = $t;
	}
	return $out;
};
/** The report row for one source item, or []. */
$rowFor = static function ( array $run, string $kind, int $tecId, string $phase = '' ): array {
	foreach ( $run['rows'] as $r ) {
		if ( $r['kind'] === $kind && (int) $r['tec_id'] === $tecId && ( $phase === '' || $r['phase'] === $phase ) ) {
			return $r;
		}
	}
	return [];
};
$warned  = static fn( array $row, string $needle ): bool => (bool) array_filter( $row['warnings'] ?? [], static fn( $w ) => strpos( (string) $w, $needle ) !== false );
$byTitle = static fn( string $title ): array => get_posts( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'title' => $title, 'fields' => 'ids', 'numberposts' => -1 ] );
/** Make the database reject every query $match accepts: wpdb returns false and nothing throws. Remove with remove_filter( 'query', … ). */
$failWhen = static function ( callable $match ): callable {
	$filter = static fn( $query ) => $match( (string) $query ) ? 'SELECT * FROM skm_no_such_table' : $query;
	add_filter( 'query', $filter );
	return $filter;
};
$failQuery = static fn( string $needle ): callable => $failWhen( static fn( string $q ): bool => strpos( $q, $needle ) !== false );

$fx     = TecFixtureDb::create();
$other  = TecFixtureDb::create(); // a different "site": its own slugs and dates
$dest   = TecDestination::isolate(); // from here on WordPress writes to a throwaway clone
$hooked = [];
add_action( 'skm_events_tec_migrated', static function ( $skmId, $tecId, $kind, $action ) use ( &$hooked ) {
	$hooked[] = "$kind:$tecId:$action";
}, 10, 4 );

try {
	$u = bin2hex( random_bytes( 3 ) );

	// --- source fixtures ---
	$parent  = $fx->term( 'tribe_events_cat', "FX Parent $u", "skm-fx-parent-$u", 0, [
		'category_color' => '#ff6b18', '_category_color' => 'field_6776c55749962', 'note' => 'a\\b',
		'palette'        => 'a:2:{i:0;s:3:"red";i:1;s:4:"blue";}',
	] );
	$child   = $fx->term( 'tribe_events_cat', "FX Child $u", "skm-fx-child-$u", $parent );
	$tag     = $fx->term( 'post_tag', "FX Tag $u", "skm-fx-tag-$u" );
	$blogTag = $fx->term( 'post_tag', "FX Blog Tag $u", "skm-fx-blogtag-$u" );
	$venue   = $fx->post( 'tribe_venue', [ 'post_title' => "FX Venue $u", 'post_name' => "skm-fx-venue-$u" ], [ '_VenueCity' => 'New York' ] );
	$org1    = $fx->post( 'tribe_organizer', [ 'post_title' => "FX Org A $u" ], [ '_OrganizerEmail' => 'a@example.org' ] );
	$org2    = $fx->post( 'tribe_organizer', [ 'post_title' => "FX Org B $u" ] );
	$series  = $fx->post( 'tribe_event_series', [ 'post_title' => "FX Series $u" ] );

	// An attachment that exists HERE (the clone) and in the source at the same ID, same file: reusable.
	$localFile = "2026/09/fx-logo-$u.png";
	$localAtt  = (int) wp_insert_attachment( [ 'post_title' => "FX Logo $u", 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], $localFile );
	$fx->post( 'attachment', [ 'ID' => $localAtt ], [ '_wp_attached_file' => $localFile ] );
	// A source attachment whose file this site does not have.
	$otherAtt = $fx->post( 'attachment', [], [ '_wp_attached_file' => '2099/01/not-on-this-site.png' ] );

	$dates = [ '_EventStartDate' => '2030-05-01 10:00:00', '_EventEndDate' => '2030-05-01 11:00:00', '_EventTimezone' => 'America/New_York' ];
	$embed = '<iframe src="https://www.youtube.com/embed/abc" width="560" height="315"></iframe>';
	$event = $fx->post( 'tribe_events', [ 'post_title' => "FX Event $u", 'post_name' => "skm-fx-event-$u", 'post_content' => "Path C:\\temp\\x and $embed" ], $dates + [
		'_EventCost'        => 'Free \\ Members',
		'_EventVenueID'     => $venue,
		'_EventOrganizerID' => [ $org1, $org2 ],
		'_tribe_featured'   => '1',
		'_thumbnail_id'     => $localAtt,
	] );
	$fx->relate( $event, $child );
	$fx->relate( $event, $tag );
	$fx->series( $event, $series );
	$blogPost = $fx->post( 'post' );
	$fx->relate( $blogPost, $blogTag );
	$noDate   = $fx->post( 'tribe_events', [ 'post_title' => "FX Draft $u", 'post_status' => 'draft', 'post_name' => '', 'post_date_gmt' => '0000-00-00 00:00:00' ] );
	$imgMiss  = $fx->post( 'tribe_events', [ 'post_title' => "FX Img $u" ], $dates + [ '_thumbnail_id' => $otherAtt ] );
	$dangling = $fx->post( 'tribe_events', [ 'post_title' => "FX Dangling $u" ], $dates + [ '_EventOrganizerID' => '900999999' ] );
	wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made $u", 'post_name' => "skm-fx-taken-$u" ] );
	$taken = $fx->post( 'tribe_events', [ 'post_title' => "FX Taken $u", 'post_name' => "skm-fx-taken-$u" ], $dates );

	$m = $make( $fx->name ); // for find() lookups; every run below builds its own

	echo "=== first run into an empty destination ===\n";
	$check( 'nothing migrated yet, so the origin check passes', $m->origin_match() === [ 0, 0 ] );
	// WP-CLI without --user removes kses at init (priority 11); a web request by a
	// user without unfiltered_html has it. Restore it so the embed and restore
	// checks below test the Migrator, not WP-CLI.
	kses_init_filters();
	$check( 'precondition: kses is active for this request (no logged-in user)', has_filter( 'content_save_pre', 'wp_filter_post_kses' ) !== false );

	echo "\n=== dry run ===\n";
	$dry = $runAll( $fx->name, false );
	$check( 'terms: parent, child, event tag would be created (blog-only tag excluded)', $dry['terms']['created'] === 3 );
	$check( 'relations: venue, 2 organizers, series would be created', $dry['relations']['created'] === 4 );
	$check( 'events: 5 would be created', $dry['events']['created'] === 5 );
	$check( 'dry run creates no event', $m->find( 'event', $event ) === 0 );
	$check( 'dry run creates no term', ( new TermMirror() )->find( $parent, 'skm_event_category' ) === 0 );

	echo "\n=== apply ===\n";
	// Mid-item, wpdb must not reconnect: the new connection would autocommit the rest of the item.
	$retriesBefore = $GLOBALS['wpdb']->reconnect_retries;
	$retriesDuring = null;
	$probe         = static function ( $skmId, $tecId ) use ( $event, &$retriesDuring ): void {
		if ( (int) $tecId === $event ) {
			$retriesDuring = $GLOBALS['wpdb']->reconnect_retries;
		}
	};
	add_action( 'skm_events_tec_migrated', $probe, 10, 2 );
	$run = $runAll( $fx->name, true );
	remove_action( 'skm_events_tec_migrated', $probe, 10 );
	$check( 'no reconnecting mid-item: wpdb reconnect retries are 0 while it is written, restored afterwards', $retriesBefore > 0 && $retriesDuring === 0 && $GLOBALS['wpdb']->reconnect_retries === $retriesBefore );
	$check( 'no errors in any phase', $run['terms']['errors'] + $run['relations']['errors'] + $run['events']['errors'] === 0 );
	$sid = $m->find( 'event', $event );
	$p   = get_post( $sid );
	$check( 'event created', $sid > 0 );
	$check( 'published, not accidentally future', $p->post_status === 'publish' );
	$check( 'GMT date carried from the source', $p->post_date_gmt === $fx->postDateGmt );
	$check( 'keeps the TEC slug', $p->post_name === "skm-fx-event-$u" );
	$check( 'backslash in content survives', strpos( $p->post_content, 'C:\\temp\\x' ) !== false );
	$check( 'embed survives with no logged-in user', strpos( $p->post_content, '<iframe' ) !== false );
	$check( 'kses filters are restored afterwards', has_filter( 'content_save_pre', 'wp_filter_post_kses' ) !== false );
	$check( 'backslash in a field survives', get_post_meta( $sid, 'cost', true ) === 'Free \\ Members' );
	$check( 'featured from _tribe_featured', (string) get_post_meta( $sid, 'featured', true ) === '1' );
	$check( 'venue linked', array_map( 'intval', (array) get_post_meta( $sid, 'venues', true ) ) === [ $m->find( 'venue', $venue ) ] );
	$check( 'both organizers linked, in order', array_map( 'intval', (array) get_post_meta( $sid, 'organizers', true ) ) === [ $m->find( 'organizer', $org1 ), $m->find( 'organizer', $org2 ) ] );
	$check( 'series linked', (int) get_post_meta( $sid, 'series', true ) === $m->find( 'series', $series ) );
	$tm       = new TermMirror();
	$skmChild = $tm->find( $child, 'skm_event_category' );
	$check( 'category assigned by source term id', wp_get_object_terms( $sid, 'skm_event_category', [ 'fields' => 'ids' ] ) === [ $skmChild ] );
	$check( 'tag assigned', wp_get_object_terms( $sid, 'skm_event_tag', [ 'fields' => 'ids' ] ) === [ $tm->find( $tag, 'skm_event_tag' ) ] );
	$check( 'blog-only tag not mirrored', $tm->find( $blogTag, 'skm_event_tag' ) === 0 );
	$skmParent = $tm->find( $parent, 'skm_event_category' );
	$check( 'category colour carried by term meta', get_term_meta( $skmParent, 'category_color', true ) === '#ff6b18' );
	$check( 'serialized term meta reads back as an array', get_term_meta( $skmParent, 'palette', true ) === [ 'red', 'blue' ] );
	$check( 'marked complete, with source stamp and provenance', get_post_meta( $sid, Migrator::STATE_KEY, true ) === 'complete'
		&& get_post_meta( $sid, Migrator::MODIFIED_KEY, true ) !== '' && get_post_meta( $sid, Migrator::PROVENANCE_KEY, true ) === $fx->siteUrl );
	$check( 'same-file attachment reused, not downloaded', (int) get_post_thumbnail_id( $sid ) === $localAtt );
	$img = $m->find( 'event', $imgMiss );
	$check( 'a different file is never reused by ID', (int) get_post_thumbnail_id( $img ) === 0 );
	$check( 'the failed image is reported', $warned( $rowFor( $run, 'event', $imgMiss ), 'Featured image could not be attached' ) );
	$check( 'and leaves the item marked for retry', get_post_meta( $img, Migrator::STATE_KEY, true ) === 'retry' );
	$draft = $m->find( 'event', $noDate );
	$check( 'an event with no dates imports as a draft without error', $draft > 0 && get_post_status( $draft ) === 'draft' );
	$check( 'an organizer the source does not have is a warning, not a retry', ( $rowFor( $run, 'event', $dangling )['action'] ?? '' ) === 'created'
		&& $warned( $rowFor( $run, 'event', $dangling ), 'is not in the source' ) && get_post_meta( $m->find( 'event', $dangling ), Migrator::STATE_KEY, true ) === 'complete' );
	$check( 'slug collision is reported, not silent', $warned( $rowFor( $run, 'event', $taken ), "Slug 'skm-fx-taken-$u' was taken" ) );
	$check( 'venue keeps the TEC slug and its field', get_post_field( 'post_name', $m->find( 'venue', $venue ) ) === "skm-fx-venue-$u" && get_post_meta( $m->find( 'venue', $venue ), 'city', true ) === 'New York' );
	$check( 'hook fired for the created event', in_array( "event:$event:created", $hooked, true ) );
	[ $matched, $migrated ] = $make( $fx->name )->origin_match();
	$check( 'a fresh Migrator sees every migrated item match its origin', $migrated === 9 && $matched === 9 );

	echo "\n=== a migration-hook failure rolls the whole item back ===\n";
	$boomTitle = "FX Boom $u";
	$boom      = $fx->post( 'tribe_events', [ 'post_title' => $boomTitle ], $dates );
	$explode   = static function ( $skmId, $tecId ) use ( $boom ): void {
		if ( (int) $tecId === $boom ) {
			throw new \RuntimeException( 'boom' );
		}
	};
	add_action( 'skm_events_tec_migrated', $explode, 10, 2 ); // fires mid-item: after the insert, fields and links
	$failed = $runAll( $fx->name, true );
	remove_action( 'skm_events_tec_migrated', $explode, 10 );
	$retriesAfterThrow = $GLOBALS['wpdb']->reconnect_retries;
	$check( 'reported as an error, batch carried on', ( $rowFor( $failed, 'event', $boom )['action'] ?? '' ) === 'error' && $failed['events']['errors'] === 1 );
	$check( 'nothing of it left behind: no orphan, no untagged post', $byTitle( $boomTitle ) === [] );
	$runAll( $fx->name, true );
	$check( 'the next run completes it, exactly once', count( $byTitle( $boomTitle ) ) === 1 );

	echo "\n=== a write the database rejects, with no exception anywhere, rolls the item back ===\n";
	$silent = $fx->post( 'tribe_events', [ 'post_title' => "FX Silent $u" ], $dates + [ '_EventCost' => "Silent cost $u" ] );
	$reject = $failQuery( "Silent cost $u" ); // update_metadata() just returns false, as it does for "unchanged"
	$quiet  = $runAll( $fx->name, true );
	remove_filter( 'query', $reject );
	$check( 'reported as a database error', ( $rowFor( $quiet, 'event', $silent )['action'] ?? '' ) === 'error'
		&& strpos( (string) ( $rowFor( $quiet, 'event', $silent )['error'] ?? '' ), 'Database error' ) !== false );
	$check( 'nothing of it left behind', $byTitle( "FX Silent $u" ) === [] );
	$runAll( $fx->name, true );
	$silentId = $m->find( 'event', $silent );
	$check( 'the next run writes it whole', $silentId > 0 && get_post_meta( $silentId, 'cost', true ) === "Silent cost $u" );

	echo "\n=== a failed COMMIT rolls the item back ===\n";
	$commitless = $fx->post( 'tribe_events', [ 'post_title' => "FX Commit $u" ], $dates ); // highest event ID: the last batch of 1
	$last       = $make( $fx->name )->process( 'events', 0, 1, false )['total'] - 1;
	$noCommit   = $failQuery( 'COMMIT' );
	$res        = $make( $fx->name )->process( 'events', $last, 1, true );
	remove_filter( 'query', $noCommit );
	$check( 'reported as an error', $res['errors'] === 1 && strpos( (string) ( $res['rows'][0]['error'] ?? '' ), 'Could not commit' ) !== false );
	$check( 'reconnect retries are restored after a thrown write and after a failed commit', $retriesAfterThrow === $retriesBefore && $GLOBALS['wpdb']->reconnect_retries === $retriesBefore );
	$check( 'nothing of it left behind', $byTitle( "FX Commit $u" ) === [] );
	$runAll( $fx->name, true );
	$check( 'the next run writes it, exactly once', count( $byTitle( "FX Commit $u" ) ) === 1 );

	echo "\n=== a failed write outside the item's tables is a warning, not an item failure ===\n";
	// Another plugin writing its own table on every save, as SiteGround Security logs "Updated Skm_event - <title>" to a
	// VARCHAR(255). Two ways it fails: the server rejects the query, or wpdb refuses an over-long value before running any
	// query (what SiteGround's long titles hit: wpdb runs without strict mode, so MySQL itself would just truncate).
	$logTable = $GLOBALS['wpdb']->prefix . 'skm_test_log';
	$GLOBALS['wpdb']->query( "CREATE TABLE `$logTable` ( note VARCHAR(10) NOT NULL ) DEFAULT CHARSET=utf8mb4" ); // before any item: DDL commits
	$pluginBefore = $make( $fx->name )->origin_match();
	$logged       = $fx->post( 'tribe_events', [ 'post_title' => "FX Logged $u" ], $dates );
	$badMeta      = $fx->post( 'tribe_events', [ 'post_title' => "FX Bad Meta $u" ], $dates );
	$plugin       = static function ( $skmId, $tecId ) use ( $logged, $badMeta, $logTable ): void {
		$db = $GLOBALS['wpdb'];
		if ( (int) $tecId === $logged ) {
			$db->query( "INSERT INTO `{$db->prefix}skm_no_such_log` (note) VALUES ('x')" ); // the server rejects it
			$db->insert( $logTable, [ 'note' => str_repeat( 'x', 20 ) ] );                  // wpdb refuses it: no query runs
			$db->insert( $logTable, [ 'note' => str_repeat( 'y', 20 ) ] );                  // the same failure again
		} elseif ( (int) $tecId === $badMeta ) {
			$db->insert( $db->postmeta, [ 'post_id' => (int) $skmId, 'meta_key' => str_repeat( 'k', 300 ), 'meta_value' => 'x' ] ); // that refusal, in an item table
		}
	};
	add_action( 'skm_events_tec_migrated', $plugin, 10, 2 );
	$plugged = $runAll( $fx->name, true );
	remove_action( 'skm_events_tec_migrated', $plugin, 10 );
	$logRow  = $rowFor( $plugged, 'event', $logged, 'events' );
	$check( 'the event is created, and complete', ( $logRow['action'] ?? '' ) === 'created' && get_post_meta( $m->find( 'event', $logged ), Migrator::STATE_KEY, true ) === 'complete' );
	$check( 'both failures are reported on its row, once each', count( array_filter( $logRow['warnings'] ?? [], static fn( $w ) => strpos( (string) $w, "outside the item's tables" ) !== false ) ) === 2
		&& $warned( $logRow, 'skm_no_such_log' ) && $warned( $logRow, 'Processing the value' ) );
	$badRow = $rowFor( $plugged, 'event', $badMeta, 'events' );
	$check( "wpdb refusing a value for one of the item's own tables still fails the item", ( $badRow['action'] ?? '' ) === 'error'
		&& strpos( (string) ( $badRow['error'] ?? '' ), 'Processing the value' ) !== false && $byTitle( "FX Bad Meta $u" ) === [] );
	// Later sections expect none of this on either side.
	wp_delete_post( $m->find( 'event', $logged ), true );
	$fx->delete_post( $logged );
	$fx->delete_post( $badMeta );
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS `$logTable`" );
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $pluginBefore );

	echo "\n=== an error that can't be placed, or that ended the transaction, fails the item ===\n";
	// 1) a failing statement that names no table; 2) an error wpdb reports before the item's first insert or update, so no
	// table is known; 3) a real InnoDB deadlock on a table that isn't the item's. A deadlock rolls back the whole transaction:
	// every later statement would autocommit as an orphan of a post that no longer exists.
	$db         = $GLOBALS['wpdb'];
	$lockTable  = $db->prefix . 'skm_test_lock';
	$heavyTable = $db->prefix . 'skm_test_heavy';
	$db->query( "CREATE TABLE `$lockTable` ( id INT PRIMARY KEY, v INT NOT NULL ) ENGINE=InnoDB" ); // before any item: DDL commits
	$db->query( "CREATE TABLE `$heavyTable` ( id INT PRIMARY KEY, v INT NOT NULL ) ENGINE=InnoDB" );
	$db->query( "INSERT INTO `$lockTable` VALUES (1, 0), (2, 0)" );
	$db->query( "INSERT INTO `$heavyTable` VALUES " . implode( ',', array_map( static fn( int $i ): string => "($i, 0)", range( 1, 5000 ) ) ) );
	// A second connection holds row 2 and has changed 5000 rows, so InnoDB picks the item (far fewer rows) as the deadlock victim.
	$lockHolder = ( new \wpdb( DB_USER, DB_PASSWORD, $dest->name, DB_HOST ) )->dbh;
	mysqli_query( $lockHolder, 'START TRANSACTION' );
	mysqli_query( $lockHolder, "UPDATE `$heavyTable` SET v = v + 1" );
	mysqli_query( $lockHolder, "UPDATE `$lockTable` SET v = v + 1 WHERE id = 2" );
	$orphans    = static fn(): int => (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} m LEFT JOIN {$GLOBALS['wpdb']->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL" );
	$failBefore = $make( $fx->name )->origin_match();
	$orphansBefore = $orphans();
	$tableless  = $fx->post( 'tribe_events', [ 'post_title' => "FX Tableless $u" ], $dates );
	$unplaced   = $fx->post( 'tribe_events', [ 'post_title' => "FX Unplaced $u" ], $dates );
	$deadlocked = $fx->post( 'tribe_events', [ 'post_title' => "FX Deadlock $u" ], $dates );
	$sentAsync  = false;
	$reached    = false;
	$failing    = static function ( $skmId, $tecId ) use ( $tableless, $deadlocked, $lockTable, $lockHolder, &$sentAsync, &$reached ): void {
		$db = $GLOBALS['wpdb'];
		if ( (int) $tecId === $tableless ) {
			$db->query( 'SELECT NO_SUCH_FUNCTION_SKM()' );
		} elseif ( (int) $tecId === $deadlocked ) {
			$db->query( "UPDATE `$lockTable` SET v = v + 1 WHERE id = 1" );
			mysqli_query( $lockHolder, "UPDATE `$lockTable` SET v = v + 1 WHERE id = 1", MYSQLI_ASYNC ); // waits for the item's row 1
			$sentAsync = true;
			usleep( 200000 );
			$db->query( "UPDATE `$lockTable` SET v = v + 1 WHERE id = 2" ); // waits for row 2: deadlock, the item is the victim
			$db->query( "INSERT INTO `$lockTable` VALUES (3, 0)" );          // must never run
			$reached = true;
		}
	};
	$unknown = static function ( $title ) use ( $u ) {
		if ( $title === "FX Unplaced $u" ) {
			$GLOBALS['wpdb']->last_error = 'skm simulated refusal'; // as wpdb sets it when it refuses a value, here before any insert or update
		}
		return $title;
	};
	add_action( 'skm_events_tec_migrated', $failing, 10, 2 );
	add_filter( 'pre_post_title', $unknown );
	$failRun = $runAll( $fx->name, true );
	remove_filter( 'pre_post_title', $unknown );
	remove_action( 'skm_events_tec_migrated', $failing, 10 );
	if ( $sentAsync ) {
		mysqli_reap_async_query( $lockHolder );
	}
	mysqli_query( $lockHolder, 'ROLLBACK' );
	$failRow = static fn( int $tecId ): array => $rowFor( $failRun, 'event', $tecId, 'events' );
	$check( 'a failing statement that names no table fails the item, leaving nothing', ( $failRow( $tableless )['action'] ?? '' ) === 'error'
		&& strpos( (string) ( $failRow( $tableless )['error'] ?? '' ), 'NO_SUCH_FUNCTION_SKM' ) !== false && $byTitle( "FX Tableless $u" ) === [] );
	$check( 'an error reported before any table is known fails the item, leaving nothing', ( $failRow( $unplaced )['action'] ?? '' ) === 'error'
		&& strpos( (string) ( $failRow( $unplaced )['error'] ?? '' ), 'skm simulated refusal' ) !== false && $byTitle( "FX Unplaced $u" ) === [] );
	$check( 'a deadlock on another table fails the item at once', ( $failRow( $deadlocked )['action'] ?? '' ) === 'error'
		&& strpos( (string) ( $failRow( $deadlocked )['error'] ?? '' ), 'Deadlock' ) !== false );
	$check( 'no statement after the deadlock ran: nothing autocommitted, no orphan meta', ! $reached
		&& (int) $db->get_var( "SELECT COUNT(*) FROM `$lockTable` WHERE id = 3" ) === 0 && $orphans() === $orphansBefore && $byTitle( "FX Deadlock $u" ) === [] );
	$failAgain = $runAll( $fx->name, true );
	$check( 'the next run writes all three', count( $byTitle( "FX Tableless $u" ) ) === 1 && count( $byTitle( "FX Unplaced $u" ) ) === 1 && count( $byTitle( "FX Deadlock $u" ) ) === 1 );
	// Later sections expect none of this on either side.
	foreach ( [ $tableless, $unplaced, $deadlocked ] as $id ) {
		wp_delete_post( $m->find( 'event', $id ), true );
		$fx->delete_post( $id );
	}
	$db->query( "DROP TABLE IF EXISTS `$lockTable`, `$heavyTable`" );
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $failBefore );

	echo "\n=== only one migration writes at a time ===\n";
	// Two runs at once (admin and CLI, two tabs, a re-click while a timed-out batch still runs) could both find no copy of an
	// item and both create it. Another run holds the lock here: a second connection, as in the deadlock section.
	$lockBefore = $make( $fx->name )->origin_match();
	$lockName   = 'skm_tec_migrate_' . substr( md5( DB_NAME . '|' . $GLOBALS['wpdb']->prefix ), 0, 16 );
	$busy       = $fx->post( 'tribe_events', [ 'post_title' => "FX Busy $u" ], $dates );
	$rival      = new \wpdb( DB_USER, DB_PASSWORD, $dest->name, DB_HOST );
	try {
		$held    = (string) $rival->get_var( $rival->prepare( 'SELECT GET_LOCK(%s, 0)', $lockName ) );
		$busyErr = '';
		try {
			$runAll( $fx->name, true );
		} catch ( \RuntimeException $e ) {
			$busyErr = $e->getMessage();
		}
		$check( 'precondition: another connection holds the migration lock', $held === '1' );
		$check( 'a committing run is refused, saying why', $busyErr === 'Another migration is running on this site. Nothing was changed; try again when it finishes.' );
		$check( 'and writes nothing', $byTitle( "FX Busy $u" ) === [] );
		$check( 'a preview still runs', ( $rowFor( $runAll( $fx->name, false, 25, [ 'events' ] ), 'event', $busy, 'events' )['action'] ?? '' ) === 'created' );
	} finally {
		$rival->query( $rival->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
		$rival->close();
	}
	$runAll( $fx->name, true, 25, [ 'events' ] );
	$check( 'once the lock is free the run writes, and releases the lock when done', count( $byTitle( "FX Busy $u" ) ) === 1
		&& (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT IS_FREE_LOCK(%s)', $lockName ) ) === '1' );
	// Later sections expect none of this on either side.
	wp_delete_post( $m->find( 'event', $busy ), true );
	$fx->delete_post( $busy );
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $lockBefore );

	echo "\n=== a batch whose connection is replaced between items loses the lock, and stops before it writes again ===\n";
	// The batch's connection drops while Y's lookup runs between items, in autocommit where wpdb may reconnect: it reconnects on
	// a fresh connection that holds no lock. Another run then takes the lock and creates Y between this batch's lookup of Y and
	// its insert. Here a second connection KILLs the batch's connection as Y's lookup is issued (wpdb reconnects and reruns it),
	// then, as Y's transaction starts, takes the lock and writes its own copy of Y.
	$lostBefore = $make( $fx->name )->origin_match();
	$lostX      = $fx->post( 'tribe_events', [ 'post_title' => "FX Lost X $u" ], $dates );
	$lostY      = $fx->post( 'tribe_events', [ 'post_title' => "FX Lost Y $u" ], $dates ); // X and Y: the two highest event IDs, one batch of 2
	$lostTotal  = $make( $fx->name )->process( 'events', 0, 1, false )['total'];
	$takeover   = new \wpdb( DB_USER, DB_PASSWORD, $dest->name, DB_HOST );
	$connId     = static fn( $dbh ): int => (int) mysqli_fetch_row( mysqli_query( $dbh, 'SELECT CONNECTION_ID()' ) )[0]; // mysqli: no 'query' filter
	$batchConn  = $connId( $GLOBALS['wpdb']->dbh );
	$stage      = 'lookup';
	$inFilter   = false;
	$rivalCopy  = 0;
	$hijack     = static function ( $query ) use ( $lostY, $lockName, $takeover, $batchConn, $u, &$stage, &$inFilter, &$rivalCopy ) {
		$q = (string) $query;
		if ( $inFilter ) {
			return $query;
		}
		$inFilter = true;
		try {
			if ( $stage === 'lookup' && stripos( ltrim( $q ), 'SELECT' ) === 0 && strpos( $q, Migrator::STATE_KEY ) !== false && strpos( $q, "'$lostY'" ) !== false ) {
				mysqli_query( $takeover->dbh, "KILL $batchConn" );
				for ( $i = 0; $i < 50 && (int) mysqli_fetch_row( mysqli_query( $takeover->dbh, "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = $batchConn" ) )[0] > 0; $i++ ) {
					usleep( 100000 ); // until the server has closed it
				}
				$stage = 'start';
			} elseif ( $stage === 'start' && trim( $q ) === 'START TRANSACTION' ) {
				// Another migration: it takes the free lock and creates Y, as its own batch would.
				mysqli_query( $takeover->dbh, $takeover->prepare( 'SELECT GET_LOCK(%s, 0)', $lockName ) );
				mysqli_query( $takeover->dbh, $takeover->prepare( "INSERT INTO {$GLOBALS['wpdb']->posts} (post_type, post_status, post_title, post_name, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_date, post_date_gmt, post_modified, post_modified_gmt) VALUES ('skm_event', 'publish', %s, %s, '', '', '', '', '', NOW(), UTC_TIMESTAMP(), NOW(), UTC_TIMESTAMP())", "FX Lost Y $u", "fx-lost-y-rival-$u" ) );
				$rivalCopy = (int) mysqli_insert_id( $takeover->dbh );
				mysqli_query( $takeover->dbh, $takeover->prepare( "INSERT INTO {$GLOBALS['wpdb']->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $rivalCopy, Migrator::KINDS['event']['key'], (string) $lostY ) );
				$stage = 'done';
			}
		} finally {
			$inFilter = false;
		}
		return $query;
	};
	$lostErr = '';
	$lostRes = [];
	try {
		add_filter( 'query', $hijack );
		try {
			$lostRes = $make( $fx->name )->process( 'events', $lostTotal - 2, 2, true );
		} catch ( \RuntimeException $e ) {
			$lostErr = $e->getMessage();
		}
		remove_filter( 'query', $hijack );
		$afterConn = $connId( $GLOBALS['wpdb']->dbh );
		clean_post_cache( $rivalCopy );
		$yCopies = $byTitle( "FX Lost Y $u" );
		$check( 'precondition: the batch connection was killed after X, and wpdb reconnected on a new one', $stage === 'done' && $rivalCopy > 0 && $afterConn !== $batchConn && count( $byTitle( "FX Lost X $u" ) ) === 1 );
		$check( "this test's own connection works again, on the clone", (string) $GLOBALS['wpdb']->get_var( 'SELECT DATABASE()' ) === $dest->name );
		$check( 'the batch stopped, saying the lock was lost', strpos( $lostErr, 'The migration lock was lost' ) !== false );
		$check( 'exactly one copy of Y: the other run\'s; the batch wrote nothing after the check', $yCopies === [ $rivalCopy ] );
		$check( 'reconnect retries are restored', $GLOBALS['wpdb']->reconnect_retries === $retriesBefore );
		if ( $lostErr === '' ) {
			printf( "  (the batch reported %d error(s); Y: %s)\n", $lostRes['errors'] ?? -1, $rowFor( [ 'rows' => array_map( static fn( $r ) => $r + [ 'phase' => 'events' ], $lostRes['rows'] ?? [] ) ], 'event', $lostY )['action'] ?? '?' );
		}
	} finally {
		remove_filter( 'query', $hijack );
		mysqli_query( $takeover->dbh, $takeover->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
		$takeover->close();
	}
	// Later sections expect none of this on either side.
	foreach ( array_merge( $byTitle( "FX Lost X $u" ), $byTitle( "FX Lost Y $u" ) ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	$fx->delete_post( $lostX );
	$fx->delete_post( $lostY );
	$check( 'cleaned up: the migrated set is as this section found it, and the lock is free', $make( $fx->name )->origin_match() === $lostBefore
		&& (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT IS_FREE_LOCK(%s)', $lockName ) ) === '1' );
	// The terms phase has its own catch: a lost lock must stop it too, not become an error row per term. Every term is synced in
	// a transaction on a committing run; the lock is released on the batch's own connection as the first one starts.
	$released = false;
	$release  = static function ( $query ) use ( $lockName, &$released ) {
		if ( ! $released && trim( (string) $query ) === 'START TRANSACTION' ) {
			$released = true;
			mysqli_query( $GLOBALS['wpdb']->dbh, "SELECT RELEASE_LOCK('" . esc_sql( $lockName ) . "')" );
		}
		return $query;
	};
	$termsErr = '';
	add_filter( 'query', $release );
	try {
		$make( $fx->name )->process( 'terms', 0, 25, true );
	} catch ( \RuntimeException $e ) {
		$termsErr = $e->getMessage();
	} finally {
		remove_filter( 'query', $release );
	}
	$check( 'a lost lock stops the terms phase too', $released && strpos( $termsErr, 'The migration lock was lost' ) !== false );

	echo "\n=== a link to a venue trashed in TEC is a warning, not a retry ===\n";
	// The trashed venue is never migrated, so no later run can link it: the event is complete, not 'retry' for ever.
	$trashBefore = $make( $fx->name )->origin_match();
	$trVenue     = $fx->post( 'tribe_venue', [ 'post_title' => "FX Trashed Venue $u", 'post_status' => 'trash' ] );
	$atTrashed   = $fx->post( 'tribe_events', [ 'post_title' => "FX At Trashed $u" ], $dates + [ '_EventVenueID' => $trVenue ] );
	$trRun       = $runAll( $fx->name, true );
	$trRow       = $rowFor( $trRun, 'event', $atTrashed, 'events' );
	$check( 'the trashed venue is not migrated', $m->find( 'venue', $trVenue ) === 0 );
	$check( 'the event is created complete, with a "not in the source" warning', ( $trRow['action'] ?? '' ) === 'created'
		&& $warned( $trRow, "Venue $trVenue is not in the source" ) && get_post_meta( $m->find( 'event', $atTrashed ), Migrator::STATE_KEY, true ) === 'complete' );
	// Later sections expect none of this on either side.
	wp_delete_post( $m->find( 'event', $atTrashed ), true );
	$fx->delete_post( $atTrashed );
	$fx->delete_post( $trVenue );
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $trashBefore );

	echo "\n=== a venue, series or category that another source wrote is never linked ===\n";
	$fVenue  = $fx->post( 'tribe_venue', [ 'post_title' => "FX Foreign Venue $u" ] );
	$fSeries = $fx->post( 'tribe_event_series', [ 'post_title' => "FX Foreign Series $u" ] );
	$fCat    = $fx->term( 'tribe_events_cat', "FX Foreign Cat $u", "skm-fx-foreigncat-$u" );
	$holder  = $fx->post( 'tribe_events', [ 'post_title' => "FX Holder $u" ], $dates + [ '_EventVenueID' => $fVenue ] ); // gets the venue and series migrated
	$fx->series( $holder, $fSeries );
	$runAll( $fx->name, true );
	// Now say another source wrote those three here last.
	update_post_meta( $m->find( 'venue', $fVenue ), Migrator::PROVENANCE_KEY, 'https://another-source.example' );
	update_post_meta( $m->find( 'series', $fSeries ), Migrator::PROVENANCE_KEY, 'https://another-source.example' );
	update_term_meta( ( new TermMirror() )->find( $fCat, 'skm_event_category' ), TermMirror::PROVENANCE_KEY, 'https://another-source.example' );
	$linker = $fx->post( 'tribe_events', [ 'post_title' => "FX Linker $u" ], $dates + [ '_EventVenueID' => $fVenue ] );
	$fx->series( $linker, $fSeries );
	$fx->relate( $linker, $fCat );
	[ $matched, $migrated ] = $make( $fx->name )->origin_match();
	$check( 'precondition: the overall origin check still passes', \SkmEvents\Migrate\TecRows::same_origin( $matched, $migrated ) && $matched < $migrated );
	$linked = $runAll( $fx->name, true );
	$lid    = $m->find( 'event', $linker );
	$lrow   = $rowFor( $linked, 'event', $linker, 'events' );
	$check( 'the event is written', $lid > 0 && ( $lrow['action'] ?? '' ) === 'created' );
	$check( 'but nothing foreign is linked', array_filter( (array) get_post_meta( $lid, 'venues', true ) ) === [] && (string) get_post_meta( $lid, 'series', true ) === ''
		&& wp_get_object_terms( $lid, 'skm_event_category', [ 'fields' => 'ids' ] ) === [] );
	$check( 'each conflict is reported, naming the other source', $warned( $lrow, "Venue $fVenue here was last written from https://another-source.example" )
		&& $warned( $lrow, "Series $fSeries here was last written from https://another-source.example" ) && $warned( $lrow, "Category $fCat here was last written from https://another-source.example" ) );
	$check( 'and the event is left retry, not complete', get_post_meta( $lid, Migrator::STATE_KEY, true ) === 'retry' );
	$check( 'the foreign category itself was skipped, not overwritten', ( $rowFor( $linked, 'category', $fCat )['action'] ?? '' ) === 'skipped' );
	// Task 6 hands the three back to this source and checks that the next run completes the event.

	echo "\n=== a venue with no recorded source is linked only when it matches the source's venue with that ID ===\n";
	// Legacy SKM venues (the old CSV importer recorded no provenance) claiming two source venue IDs.
	$originBefore = $make( $fx->name )->origin_match();
	$lvOther  =$fx->post( 'tribe_venue', [ 'post_title' => "FX Legacy Venue $u" ] );
	$lvSame   = $fx->post( 'tribe_venue', [ 'post_title' => "FX Legacy Same $u" ] );
	$skmOther = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Venue $u", // title, slug and date all differ
		'meta_input' => [ Migrator::KINDS['venue']['key'] => (string) $lvOther ] ] );
	$skmSame  = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => 'publish', 'post_title' => "FX Legacy Same $u",
		'meta_input' => [ Migrator::KINDS['venue']['key'] => (string) $lvSame ] ] );
	$atOther  = $fx->post( 'tribe_events', [ 'post_title' => "FX At Other $u" ], $dates + [ '_EventVenueID' => $lvOther ] );
	$atSame   = $fx->post( 'tribe_events', [ 'post_title' => "FX At Same $u" ], $dates + [ '_EventVenueID' => $lvSame ] );
	$legacy   = $runAll( $fx->name, true );
	$oid      = $m->find( 'event', $atOther );
	$orow     = $rowFor( $legacy, 'event', $atOther, 'events' );
	$check( 'an event at a legacy venue that does not match is written', $oid > 0 && ( $orow['action'] ?? '' ) === 'created' );
	$check( 'but that venue is not linked', array_filter( (array) get_post_meta( $oid, 'venues', true ) ) === [] );
	$check( 'the mismatch is reported', $warned( $orow, "Venue $lvOther here has no recorded source and does not match" ) );
	$check( 'and the event is left retry', get_post_meta( $oid, Migrator::STATE_KEY, true ) === 'retry' );
	$sid2 = $m->find( 'event', $atSame );
	$check( 'a legacy venue that matches its source venue is linked, and that event is complete', array_map( 'intval', (array) get_post_meta( $sid2, 'venues', true ) ) === [ $skmSame ]
		&& get_post_meta( $sid2, Migrator::STATE_KEY, true ) === 'complete' );
	// Later sections expect none of this on either side.
	foreach ( [ $oid, $sid2, $skmOther, $skmSame ] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( [ $atOther, $atSame, $lvOther, $lvSame ] as $id ) {
		$fx->delete_post( $id );
	}
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $originBefore );

	echo "\n=== a failed lookup of an existing item never creates a duplicate ===\n";
	// Reject the SELECT that finds $event's SKM copy, not a write. Read as "not migrated yet", it would create a second copy.
	$copies   = static fn(): int => count( get_posts( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'meta_key' => '_skm_import_tec_id', 'meta_value' => (string) $event, 'fields' => 'ids' ] ) );
	$noLookup = $failWhen( static fn( string $q ): bool => stripos( ltrim( $q ), 'SELECT' ) === 0 && strpos( $q, Migrator::STATE_KEY ) !== false && strpos( $q, "'$event'" ) !== false );
	$preview  = $runAll( $fx->name, false );
	$applied  = $runAll( $fx->name, true );
	remove_filter( 'query', $noLookup );
	$check( 'the preview reports an error, not a new event', ( $rowFor( $preview, 'event', $event, 'events' )['action'] ?? '' ) === 'error' );
	$check( 'the run reports an error and writes no second copy', ( $rowFor( $applied, 'event', $event, 'events' )['action'] ?? '' ) === 'error' && $copies() === 1 );
	$check( 'once the lookup works again the item is simply unchanged', ( $rowFor( $runAll( $fx->name, true ), 'event', $event, 'events' )['action'] ?? '' ) === 'unchanged' && $copies() === 1 );

	echo "\n=== an unrelated source with the same IDs, types and slugs is refused before anything is read or written ===\n";
	// Content can't tell these apart by slug; the recorded provenance can.
	$other->post( 'tribe_events', [ 'ID' => $event, 'post_title' => "FX Other $u", 'post_name' => "skm-fx-event-$u" ], $dates );
	$other->post( 'tribe_venue', [ 'ID' => $venue, 'post_title' => "FX Other Venue $u", 'post_name' => "skm-fx-venue-$u" ] );
	$refusal = '';
	try {
		$make( $other->name )->process( 'events', 0, 25, false );
	} catch ( \RuntimeException $e ) {
		$refusal = $e->getMessage();
	}
	$check( 'refused, even as a dry run, naming the match rate', strpos( $refusal, 'does not look like the origin' ) !== false );
	$check( 'nothing written; the colliding event is untouched', $byTitle( "FX Other $u" ) === [] && get_the_title( $sid ) === "FX Event $u" );

	echo "\n=== a source read failure aborts the batch with nothing written ===\n";
	$stampBefore  = get_post_meta( $sid, Migrator::MODIFIED_KEY, true );
	$origModified = (string) $fx->db->get_var( $fx->db->prepare( "SELECT post_modified_gmt FROM {$fx->prefix}posts WHERE ID = %d", $event ) );
	$fx->update_post( $event, [ 'post_title' => "FX Event unread edit $u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ] );
	$fx->rename_table( 'postmeta', 'postmeta_off' );
	$readError = '';
	try {
		$make( $fx->name )->process( 'events', 0, 25, true );
	} catch ( \RuntimeException $e ) {
		$readError = $e->getMessage();
	}
	$fx->rename_table( 'postmeta_off', 'postmeta' );
	$fx->update_post( $event, [ 'post_title' => "FX Event $u", 'post_modified_gmt' => $origModified ] ); // back to unchanged, for Task 6
	clean_post_cache( $sid );
	$check( 'the read failure throws (it is not read as "no meta")', strpos( $readError, 'Reading the source database failed' ) !== false );
	$check( 'the event was not touched', get_the_title( $sid ) === "FX Event $u" && get_post_meta( $sid, Migrator::MODIFIED_KEY, true ) === $stampBefore );
	echo "\n=== the conflicted event is completed once its links are this source's again ===\n";
	update_post_meta( $m->find( 'venue', $fVenue ), Migrator::PROVENANCE_KEY, $fx->siteUrl );
	update_post_meta( $m->find( 'series', $fSeries ), Migrator::PROVENANCE_KEY, $fx->siteUrl );
	update_term_meta( ( new TermMirror() )->find( $fCat, 'skm_event_category' ), TermMirror::PROVENANCE_KEY, $fx->siteUrl );
	$relink = $runAll( $fx->name, true );
	$lid    = $m->find( 'event', $linker );
	$check( 'the event is retried', ( $rowFor( $relink, 'event', $linker, 'events' )['reason'] ?? '' ) === 'retry an incomplete write' );
	$check( 'and now linked to the venue, series and category', array_map( 'intval', (array) get_post_meta( $lid, 'venues', true ) ) === [ $m->find( 'venue', $fVenue ) ]
		&& (int) get_post_meta( $lid, 'series', true ) === $m->find( 'series', $fSeries )
		&& wp_get_object_terms( $lid, 'skm_event_category', [ 'fields' => 'ids' ] ) === [ ( new TermMirror() )->find( $fCat, 'skm_event_category' ) ] );
	$check( 'and complete', get_post_meta( $lid, Migrator::STATE_KEY, true ) === 'complete' );

	echo "\n=== re-run: only the item still waiting for its image is retried ===\n";
	$again    = $runAll( $fx->name, true );
	$retryRow = $rowFor( $again, 'event', $imgMiss, 'events' );
	$check( 'second run creates nothing', $again['terms']['created'] + $again['relations']['created'] + $again['events']['created'] === 0 );
	$check( 'the image-failed event is retried', ( $retryRow['action'] ?? '' ) === 'updated' && ( $retryRow['reason'] ?? '' ) === 'retry an incomplete write' );
	$check( 'nothing else is updated', $again['terms']['updated'] + $again['relations']['updated'] + $again['events']['updated'] === 1 );
	$check( 'still marked retry while the image keeps failing', get_post_meta( $m->find( 'event', $imgMiss ), Migrator::STATE_KEY, true ) === 'retry' );

	echo "\n=== edits in TEC update in place ===\n";
	$later = gmdate( 'Y-m-d H:i:s', time() + 120 );
	$fx->update_post( $event, [ 'post_title' => "FX Event renamed $u", 'post_modified_gmt' => $later ] );
	$fx->delete_meta( $event, '_EventCost' );
	$fx->update_post( $venue, [ 'post_title' => "FX Venue renamed $u", 'post_modified_gmt' => $later ] );
	$fx->set_meta( $venue, '_VenueCity', 'Brooklyn' );
	[ $matched, $migrated ] = $make( $fx->name )->origin_match();
	$check( 'renamed items still match their origin (recorded provenance)', $matched === $migrated );
	$edit = $runAll( $fx->name, true );
	$check( 'event reported updated', ( $rowFor( $edit, 'event', $event, 'events' )['reason'] ?? '' ) === 'changed in TEC' );
	$check( 'same SKM post ID', $m->find( 'event', $event ) === $sid );
	$check( 'title updated', get_the_title( $sid ) === "FX Event renamed $u" );
	$check( 'a field removed in TEC is cleared', (string) get_post_meta( $sid, 'cost', true ) === '' );
	$check( 'venue renamed and its field updated', get_the_title( $m->find( 'venue', $venue ) ) === "FX Venue renamed $u" && get_post_meta( $m->find( 'venue', $venue ), 'city', true ) === 'Brooklyn' );
	$check( 'links survive an update', array_map( 'intval', (array) get_post_meta( $sid, 'organizers', true ) ) === [ $m->find( 'organizer', $org1 ), $m->find( 'organizer', $org2 ) ] );
	$check( 'stamp advanced to the new source time', get_post_meta( $sid, Migrator::MODIFIED_KEY, true ) === $later );
	$check( 'hook fired for the update', in_array( "event:$event:updated", $hooked, true ) );

	echo "\n=== an item another source wrote last is never updated from this one ===\n";
	$takenId = $m->find( 'event', $taken );
	update_post_meta( $takenId, Migrator::PROVENANCE_KEY, 'https://another-source.example' );
	$fx->update_post( $taken, [ 'post_title' => "FX Taken edited $u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 120 ) ] );
	$foreign    = $runAll( $fx->name, true );
	$foreignRow = $rowFor( $foreign, 'event', $taken, 'events' );
	$check( 'skipped, naming the other source', ( $foreignRow['action'] ?? '' ) === 'skipped' && strpos( (string) ( $foreignRow['reason'] ?? '' ), 'last written from https://another-source.example' ) !== false );
	$check( 'not overwritten, provenance kept', get_the_title( $takenId ) === "FX Taken $u" && get_post_meta( $takenId, Migrator::PROVENANCE_KEY, true ) === 'https://another-source.example' );
	update_post_meta( $takenId, Migrator::PROVENANCE_KEY, $fx->siteUrl ); // hand it back for the checks below

	echo "\n=== an item with no recorded source is updated only when it matches the source's record with that ID ===\n";
	// Legacy SKM events (the old CSV importer recorded no provenance) claiming three source event IDs. Two are stale; the third is not.
	$legacyBefore = $make( $fx->name )->origin_match();
	$leOther      = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Event $u" ], $dates );
	$leSame       = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Match $u" ], $dates );
	$leQuiet      = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Quiet $u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ], $dates );
	$skmLeQuiet   = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Quiet $u", // does not match, and TEC has not changed it
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $leQuiet ] ] );
	$skmLeOther   = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Event $u", // title, slug and date all differ
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $leOther ] ] );
	$skmLeSame    = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Legacy Match $u",
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $leSame ] ] );
	$fx->set_meta( $leSame, '_EventCost', "Legacy cost $u" );
	$legacyStale = gmdate( 'Y-m-d H:i:s', time() + 180 );
	$fx->update_post( $leOther, [ 'post_modified_gmt' => $legacyStale ] );
	$fx->update_post( $leSame, [ 'post_modified_gmt' => $legacyStale ] );
	$check( 'precondition: the legacy events have no recorded source', get_post_meta( $skmLeOther, Migrator::PROVENANCE_KEY, true ) === '' && get_post_meta( $skmLeSame, Migrator::PROVENANCE_KEY, true ) === ''
		&& get_post_meta( $skmLeQuiet, Migrator::PROVENANCE_KEY, true ) === '' );
	$leDry    = $runAll( $fx->name, false );
	$leDryRow = $rowFor( $leDry, 'event', $leOther, 'events' );
	$check( 'preview: the one that does not match is skipped, with the reason', ( $leDryRow['action'] ?? '' ) === 'skipped' && strpos( (string) ( $leDryRow['reason'] ?? '' ), 'no recorded source' ) !== false );
	$check( 'preview: the one that matches would be updated', ( $rowFor( $leDry, 'event', $leSame, 'events' )['reason'] ?? '' ) === 'changed in TEC' );
	$check( 'preview: a non-matching one TEC has not changed is simply unchanged', ( $rowFor( $leDry, 'event', $leQuiet, 'events' )['action'] ?? '' ) === 'unchanged' );
	[ $matched, $migrated ] = $make( $fx->name )->origin_match();
	$check( 'precondition: the origin check still passes with the unmatched ones present', \SkmEvents\Migrate\TecRows::same_origin( $matched, $migrated ) && $matched === $migrated - 2 );
	$leRun    = $runAll( $fx->name, true );
	$leRow    = $rowFor( $leRun, 'event', $leOther, 'events' );
	$check( 'the event that does not match is skipped, with the reason', ( $leRow['action'] ?? '' ) === 'skipped' && strpos( (string) ( $leRow['reason'] ?? '' ), 'no recorded source' ) !== false && ( $leRow['post_id'] ?? 0 ) === $skmLeOther );
	clean_post_cache( $skmLeOther );
	$check( 'its title is unchanged and it still has no provenance', get_the_title( $skmLeOther ) === "Hand-made Legacy Event $u"
		&& get_post_meta( $skmLeOther, Migrator::PROVENANCE_KEY, true ) === '' && get_post_meta( $skmLeOther, Migrator::MODIFIED_KEY, true ) === '' );
	$check( 'a non-matching one TEC has not changed reports unchanged and is untouched', ( $rowFor( $leRun, 'event', $leQuiet, 'events' )['action'] ?? '' ) === 'unchanged'
		&& get_the_title( $skmLeQuiet ) === "Hand-made Legacy Quiet $u" && get_post_meta( $skmLeQuiet, Migrator::PROVENANCE_KEY, true ) === '' && get_post_meta( $skmLeQuiet, Migrator::MODIFIED_KEY, true ) === '' );
	$leSameRow = $rowFor( $leRun, 'event', $leSame, 'events' );
	clean_post_cache( $skmLeSame );
	$check( 'the event that matches is updated in place', ( $leSameRow['action'] ?? '' ) === 'updated' && ( $leSameRow['reason'] ?? '' ) === 'changed in TEC' && $m->find( 'event', $leSame ) === $skmLeSame );
	$check( 'and now carries this source as provenance, with the source stamp', get_post_meta( $skmLeSame, Migrator::PROVENANCE_KEY, true ) === $fx->siteUrl
		&& get_post_meta( $skmLeSame, Migrator::MODIFIED_KEY, true ) === $legacyStale && get_post_meta( $skmLeSame, 'cost', true ) === "Legacy cost $u" );
	// Later sections expect none of this on either side.
	foreach ( [ $skmLeOther, $skmLeSame, $skmLeQuiet ] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( [ $leOther, $leSame, $leQuiet ] as $id ) {
		$fx->delete_post( $id );
	}
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $legacyBefore );

	echo "\n=== a sideloaded featured image is recognised on the next update, not downloaded again ===\n";
	// Attachments created here put real files in wp-content/uploads. The clone starts with no content, so every attachment in it
	// but the ones that existed before this section is ours; they are deleted (files included) before the section ends, and
	// by the outer finally if a check dies first.
	// Image optimizers hooked to wp_generate_attachment_metadata (SiteGround Optimizer calls exif_imagetype(), absent from this
	// PHP-CLI) fatal on every upload here. They are not under test: set them aside until the section ends.
	$attIds          = static fn(): array => get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1 ] );
	$attBefore       = $attIds();
	$metaHooks       = $GLOBALS['wp_filter']['wp_generate_attachment_metadata'] ?? null;
	$purgeSideloaded = static function () use ( &$attBefore, &$metaHooks, $attIds ): void {
		if ( $metaHooks !== null ) {
			$GLOBALS['wp_filter']['wp_generate_attachment_metadata'] = $metaHooks;
			$metaHooks = null;
		}
		foreach ( array_diff( $attIds(), (array) $attBefore ) as $attId ) {
			wp_delete_attachment( (int) $attId, true );
		}
	};
	unset( $GLOBALS['wp_filter']['wp_generate_attachment_metadata'] );
	$sideBefore = $make( $fx->name )->origin_match();
	$pngName    = "fx-sideload-$u.png";
	$srcFile    = "2099/01/$pngName"; // the source's upload path; a sideloaded copy lands in the event's own date folder instead
	$png        = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
	$serveImage = static function ( $pre, $args, $url ) use ( $pngName, $png ) {
		if ( substr( (string) $url, -strlen( $pngName ) ) !== $pngName ) {
			return $pre;
		}
		file_put_contents( $args['filename'], $png ); // download_url() streams to this file
		return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => $args['filename'] ];
	};
	$srcAtt = $fx->post( 'attachment', [], [ '_wp_attached_file' => $srcFile ] ); // a file this site does not have
	$sideEv = $fx->post( 'tribe_events', [ 'post_title' => "FX Sideload $u" ], $dates + [ '_thumbnail_id' => $srcAtt ] );
	add_filter( 'pre_http_request', $serveImage, 10, 3 );
	$sideFirst = $runAll( $fx->name, true );
	$sideId    = $m->find( 'event', $sideEv );
	$thumb     = (int) get_post_thumbnail_id( $sideId );
	$withFile  = static fn(): array => get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => '_skm_import_tec_file', 'meta_value' => $srcFile ] );
	$check( 'first run: the image was sideloaded, under a different path than the source file', $thumb > 0 && $thumb !== $srcAtt && get_post_meta( $thumb, '_wp_attached_file', true ) !== $srcFile
		&& is_file( (string) get_attached_file( $thumb ) ) );
	$check( 'and the event is created complete', ( $rowFor( $sideFirst, 'event', $sideEv, 'events' )['action'] ?? '' ) === 'created' && get_post_meta( $sideId, Migrator::STATE_KEY, true ) === 'complete' );
	$check( 'and the attachment records the source file it came from', get_post_meta( $thumb, '_skm_import_tec_file', true ) === $srcFile );
	$fx->update_post( $sideEv, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 300 ) ] );
	$sideSecond = $runAll( $fx->name, true );
	remove_filter( 'pre_http_request', $serveImage, 10 );
	$check( 'second run: the event is updated', ( $rowFor( $sideSecond, 'event', $sideEv, 'events' )['reason'] ?? '' ) === 'changed in TEC' );
	$check( 'but the same thumbnail stays: nothing was downloaded again', (int) get_post_thumbnail_id( $sideId ) === $thumb && count( $withFile() ) === 1 );
	$check( 'and the event is still complete', get_post_meta( $sideId, Migrator::STATE_KEY, true ) === 'complete' );
	$purgeSideloaded();
	$check( 'cleaned up: every attachment this section created is gone, and its file', array_diff( $attIds(), $attBefore ) === [] && ! is_file( (string) wp_upload_dir( '2024/01' )['path'] . '/' . $pngName ) );
	wp_delete_post( $sideId, true );
	$fx->delete_post( $sideEv );
	$fx->delete_post( $srcAtt );
	$check( 'and the migrated set is as this section found it', $make( $fx->name )->origin_match() === $sideBefore );

	echo "\n=== a failure during an update rolls back to the previous version ===\n";
	$fx->update_post( $event, [ 'post_title' => "FX Event failed edit $u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 240 ) ] );
	$explodeOnUpdate = static function ( $skmId, $tecId, $kind, $action ) use ( $event ): void {
		if ( (int) $tecId === $event && $kind === 'event' && $action === 'updated' ) {
			throw new \RuntimeException( 'boom' );
		}
	};
	add_action( 'skm_events_tec_migrated', $explodeOnUpdate, 10, 4 );
	$failedEdit = $runAll( $fx->name, true );
	remove_action( 'skm_events_tec_migrated', $explodeOnUpdate, 10 );
	clean_post_cache( $sid );
	$check( 'reported as an error', ( $rowFor( $failedEdit, 'event', $event, 'events' )['action'] ?? '' ) === 'error' );
	$check( 'title and stamp rolled back to the last complete version', get_the_title( $sid ) === "FX Event renamed $u" && get_post_meta( $sid, Migrator::MODIFIED_KEY, true ) === $later );
	$runAll( $fx->name, true );
	$check( 'the next run applies the edit', get_the_title( $sid ) === "FX Event failed edit $u" );

	echo "\n=== a dependency whose own write failed: the event is completed on the next run ===\n";
	$depCat   = $fx->term( 'tribe_events_cat', "FX Dep Cat $u", "skm-fx-depcat-$u" );
	$depVenue = $fx->post( 'tribe_venue', [ 'post_title' => "FX Dep Venue $u" ] );
	$dep      = $fx->post( 'tribe_events', [ 'post_title' => "FX Dep $u" ], $dates + [ '_EventVenueID' => $depVenue ] );
	$fx->relate( $dep, $depCat );
	$noTerm = static fn( $term ) => $term === "FX Dep Cat $u" ? new \WP_Error( 'skm_test', 'term refused' ) : $term; // an API error, not an exception
	add_filter( 'pre_insert_term', $noTerm );
	$noVenue = $failQuery( "FX Dep Venue $u" ); // the database rejects the venue's insert
	$first   = $runAll( $fx->name, true );
	remove_filter( 'pre_insert_term', $noTerm );
	remove_filter( 'query', $noVenue );
	$depId = $m->find( 'event', $dep );
	$check( 'the category and the venue failed', ( $rowFor( $first, 'category', $depCat )['action'] ?? '' ) === 'error' && ( $rowFor( $first, 'venue', $depVenue )['action'] ?? '' ) === 'error' );
	$check( 'the event was written, marked retry', $depId > 0 && get_post_meta( $depId, Migrator::STATE_KEY, true ) === 'retry' );
	$check( 'with both missing links reported', $warned( $rowFor( $first, 'event', $dep ), "Venue $depVenue is not migrated yet" ) && $warned( $rowFor( $first, 'event', $dep ), "Category $depCat is not migrated yet" ) );
	$second = $runAll( $fx->name, true );
	$check( 'the next run retries it', ( $rowFor( $second, 'event', $dep, 'events' )['reason'] ?? '' ) === 'retry an incomplete write' );
	$check( 'and links the venue and the category', array_map( 'intval', (array) get_post_meta( $depId, 'venues', true ) ) === [ $m->find( 'venue', $depVenue ) ]
		&& wp_get_object_terms( $depId, 'skm_event_category', [ 'fields' => 'ids' ] ) === [ ( new TermMirror() )->find( $depCat, 'skm_event_category' ) ] );
	$check( 'and marks it complete', get_post_meta( $depId, Migrator::STATE_KEY, true ) === 'complete' );

	echo "\n=== a copy trashed in SKM stays trashed while TEC hasn't changed ===\n";
	// After cutover TEC's tables remain: a re-run must not undo a deletion made here with stale TEC content.
	wp_trash_post( $sid );
	$keptDry = $runAll( $fx->name, false );
	$kept    = $runAll( $fx->name, true );
	$check( 'preview reports it unchanged', ( $rowFor( $keptDry, 'event', $event, 'events' )['action'] ?? '' ) === 'unchanged' );
	$check( 'the run leaves it unchanged, in the trash', ( $rowFor( $kept, 'event', $event, 'events' )['action'] ?? '' ) === 'unchanged' && get_post_status( $sid ) === 'trash' );

	echo "\n=== a copy trashed with its TEC original is restored when TEC untrashes it ===\n";
	$fx->update_post( $event, [ 'post_status' => 'trash' ] );
	$runAll( $fx->name, true );
	$fx->update_post( $event, [ 'post_status' => 'publish', 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 600 ) ] ); // untrashing bumps post_modified_gmt
	$restore = $runAll( $fx->name, true );
	$check( 'reported as restore', ( $rowFor( $restore, 'event', $event, 'events' )['reason'] ?? '' ) === 'restore from trash' );
	$check( 'restored to publish', get_post_status( $sid ) === 'publish' );

	echo "\n=== a legacy copy matched by slug and date is restored too (its trashed slug ends in __trashed) ===\n";
	$lrBefore = $make( $fx->name )->origin_match();
	$lr       = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Restore $u", 'post_name' => "skm-fx-legacy-restore-$u" ], $dates );
	$skmLr    = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Restore $u", 'post_name' => "skm-fx-legacy-restore-$u",
		'post_date' => $fx->postDate, 'post_date_gmt' => $fx->postDateGmt, // the source's slug and publish date, a different title
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $lr ] ] );
	wp_trash_post( $skmLr );
	$fx->update_post( $lr, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 600 ) ] ); // untrashed in TEC since
	$check( 'precondition: the trashed copy has no recorded source and a __trashed slug', get_post_meta( $skmLr, Migrator::PROVENANCE_KEY, true ) === ''
		&& strpos( (string) get_post_field( 'post_name', $skmLr ), '__trashed' ) !== false );
	$lrRow = $rowFor( $runAll( $fx->name, true ), 'event', $lr, 'events' );
	clean_post_cache( $skmLr );
	$check( 'restored and updated in place', ( $lrRow['reason'] ?? '' ) === 'restore from trash' && get_post_status( $skmLr ) === 'publish'
		&& get_the_title( $skmLr ) === "FX Legacy Restore $u" && $m->find( 'event', $lr ) === $skmLr );
	// Later sections expect none of this on either side.
	wp_delete_post( $skmLr, true );
	$fx->delete_post( $lr );
	$check( 'cleaned up: the migrated set is as this section found it', $make( $fx->name )->origin_match() === $lrBefore );

	echo "\n=== an interrupted run leaves no duplicates ===\n";
	$late  = $fx->post( 'tribe_events', [ 'post_title' => "FX Late $u" ], $dates );
	$total = $make( $fx->name )->process( 'events', 0, 1, false )['total'];
	$make( $fx->name )->process( 'events', $total - 1, 1, true ); // only the batch holding $late, as if the browser then closed
	$runAll( $fx->name, true );
	$check( 'exactly one SKM copy', count( $byTitle( "FX Late $u" ) ) === 1 );
	echo "\n=== removals ===\n";
	// Ten more events so one deletion stays within the 10% per-kind limit.
	$bulk = [];
	for ( $i = 0; $i < 10; $i++ ) {
		$bulk[] = $fx->post( 'tribe_events', [ 'post_title' => "FX Bulk $i $u" ], $dates );
	}
	$runAll( $fx->name, true );
	$fx->update_post( $imgMiss, [ 'post_status' => 'trash' ] ); // trashed in TEC
	$fx->delete_post( $bulk[9] );                                 // deleted in TEC: the source's HIGHEST event ID; within 10%
	$fx->delete_post( $series );                                  // deleted in TEC: the only series, 1 of 1, over 10%
	$elsewhere = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Elsewhere $u",
		'meta_input' => [ '_skm_import_tec_id' => (string) ( TecFixtureDb::ID_BASE + 5000000 ), Migrator::PROVENANCE_KEY => 'https://another-source.example' ] ] );
	$preview = $runAll( $fx->name, false );
	$check( 'dry run reports both removals', ( $rowFor( $preview, 'event', $imgMiss, 'removals' )['action'] ?? '' ) === 'trashed' && ( $rowFor( $preview, 'event', $bulk[9], 'removals' )['action'] ?? '' ) === 'trashed' );
	$check( 'dry run trashes nothing', get_post_status( $m->find( 'event', $imgMiss ) ) !== 'trash' && get_post_status( $m->find( 'event', $bulk[9] ) ) === 'publish' );
	$applied = $runAll( $fx->name, true, 1, [ 'removals' ] ); // one item per batch: a later batch must still find what an earlier one left
	$notice  =static fn( string $needle ): bool => (bool) array_filter( $applied['notices'], static fn( $n ) => strpos( $n, $needle ) !== false );
	$check( 'trashed in TEC -> trashed here', get_post_status( $m->find( 'event', $imgMiss ) ) === 'trash' );
	$check( "deleting the source's highest-ID event is still a deletion -> trashed here", get_post_status( $m->find( 'event', $bulk[9] ) ) === 'trash' );
	$check( 'the only series, missing -> refused (1 of 1 is over 10%)', get_post_status( $m->find( 'series', $series ) ) === 'publish' && $notice( 'more than 10%' ) );
	$check( 'an item last written from another source is left alone, with a notice', get_post_status( $elsewhere ) === 'publish' && $notice( 'different source' ) );
	$third = $runAll( $fx->name, true );
	$check( 'already-trashed copies are unchanged on re-run', $third['removals']['trashed'] === 0 && ( $rowFor( $third, 'event', $imgMiss, 'removals' )['action'] ?? '' ) === 'unchanged' );
	// Trash-disabled (EMPTY_TRASH_DAYS = 0) is a constant and can't be toggled in-process:
	// it is pinned by TecRows::trash_is_reversible() in tests/tec-rows-test.php.

	echo "\n=== a legacy item (no recorded source) is trashed with its trashed source only when it matches that record ===\n";
	// Legacy SKM events (the old CSV importer recorded no provenance) claiming source events that are then trashed in TEC.
	// $skmLgSlug matches its source by slug and date only. WordPress renames a trashed post's slug to "...__trashed", so once it is
	// trashed it no longer matches by content: the plan must not re-check a copy that is already in the trash. It comes before
	// $skmLgMatch, and the run below takes one item per batch, so a plan that dropped it after trashing it would skip $skmLgMatch.
	$lgSlug     = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Trash Slug $u", 'post_name' => "skm-fx-legacy-slug-$u" ], $dates );
	$lgMatch    = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Trash Match $u" ], $dates );
	$lgOther    = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Trash Other $u" ], $dates );
	$skmLgSlug  = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Slug $u", 'post_name' => "skm-fx-legacy-slug-$u",
		'post_date' => $fx->postDate, 'post_date_gmt' => $fx->postDateGmt, // the source's slug and publish date, a different title
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $lgSlug ] ] );
	$skmLgMatch = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Legacy Trash Match $u",
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $lgMatch ] ] );
	$skmLgOther = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "Hand-made Legacy Trash $u", // title, slug and date all differ
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $lgOther ] ] );
	foreach ( [ $lgSlug, $lgMatch, $lgOther ] as $id ) {
		$fx->update_post( $id, [ 'post_status' => 'trash' ] );
	}
	$check( 'precondition: no legacy event has a recorded source', get_post_meta( $skmLgSlug, Migrator::PROVENANCE_KEY, true ) === '' && get_post_meta( $skmLgMatch, Migrator::PROVENANCE_KEY, true ) === ''
		&& get_post_meta( $skmLgOther, Migrator::PROVENANCE_KEY, true ) === '' );
	$legacyTrash = $runAll( $fx->name, true, 1, [ 'removals' ] );
	$lgNotice    = static fn( string $needle ): bool => (bool) array_filter( $legacyTrash['notices'], static fn( $n ) => strpos( $n, $needle ) !== false );
	$check( 'the legacy event that matches by slug and date is trashed (and WordPress renamed its slug)', get_post_status( $skmLgSlug ) === 'trash' && ( $rowFor( $legacyTrash, 'event', $lgSlug, 'removals' )['action'] ?? '' ) === 'trashed'
		&& strpos( (string) get_post_field( 'post_name', $skmLgSlug ), '__trashed' ) !== false );
	$check( 'the one after it, which matches by title, is trashed too: one item per batch skips nothing', get_post_status( $skmLgMatch ) === 'trash' && ( $rowFor( $legacyTrash, 'event', $lgMatch, 'removals' )['action'] ?? '' ) === 'trashed' );
	$check( 'the one that does not match is left published, with no removal row', get_post_status( $skmLgOther ) === 'publish' && $rowFor( $legacyTrash, 'event', $lgOther, 'removals' ) === [] );
	$check( 'and the mismatch is reported', $lgNotice( 'have no recorded source and could not be matched to the trashed source record' ) );
	$legacyAgain = $runAll( $fx->name, true );
	$check( 'a re-run reports both trashed legacy copies unchanged (they stay in the plan) and trashes nothing more', $legacyAgain['removals']['trashed'] === 0
		&& ( $rowFor( $legacyAgain, 'event', $lgSlug, 'removals' )['action'] ?? '' ) === 'unchanged' && ( $rowFor( $legacyAgain, 'event', $lgMatch, 'removals' )['action'] ?? '' ) === 'unchanged' );

	// The source record can only be missing here if it vanished between the status read and the content read; simulate that.
	// With no record to match, the copy must be left alone, not trashed as "trashed in TEC" past the 10% limit.
	$lgGone    = $fx->post( 'tribe_events', [ 'post_title' => "FX Legacy Trash Gone $u" ], $dates );
	$skmLgGone = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Legacy Trash Gone $u", // would match by title
		'meta_input' => [ Migrator::KINDS['event']['key'] => (string) $lgGone ] ] );
	$fx->update_post( $lgGone, [ 'post_status' => 'trash' ] );
	$vanish = static fn( $query ) => ( strpos( (string) $query, 'SELECT ID, post_title, post_name, post_date_gmt' ) === 0 && strpos( (string) $query, "ID IN ($lgGone)" ) !== false )
		? str_replace( "ID IN ($lgGone)", 'ID IN (0)', (string) $query ) : $query;
	add_filter( 'query', $vanish );
	$goneRun = $runAll( $fx->name, true );
	remove_filter( 'query', $vanish );
	$check( 'a legacy copy whose source record is gone at match time is left published, with no removal row', get_post_status( $skmLgGone ) === 'publish' && $rowFor( $goneRun, 'event', $lgGone, 'removals' ) === [] );
	// Later sections expect none of this on either side.
	foreach ( [ $skmLgSlug, $skmLgMatch, $skmLgOther, $skmLgGone ] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( [ $lgSlug, $lgMatch, $lgOther, $lgGone ] as $id ) {
		$fx->delete_post( $id );
	}

	echo "\n=== \"Delete all migrated events\": this source's events only, and never during a run ===\n";
	global $wpdb;
	$evKey     = Migrator::KINDS['event']['key'];
	$ownBefore = array_map( 'intval', get_posts( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
		'meta_query' => [ [ 'key' => Migrator::PROVENANCE_KEY, 'value' => $fx->siteUrl ] ] ] ) );
	$foreign   = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Del Foreign $u",
		'meta_input' => [ $evKey => '999999991', Migrator::PROVENANCE_KEY => 'http://other-site.example' ] ] );
	$legacyCsv = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Del Legacy $u",
		'meta_input' => [ $evKey => '999999992' ] ] ); // a CSV-era copy: source ID, no recorded source
	$handMade  = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => 'publish', 'post_title' => "FX Del Hand $u" ] );
	// Another connection holds the migration lock, as a running batch would.
	$holder = new \wpdb( DB_USER, DB_PASSWORD, (string) $wpdb->dbname, DB_HOST );
	$holder->get_var( $holder->prepare( 'SELECT GET_LOCK(%s, 0)', 'skm_tec_migrate_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 ) ) );
	$refused = '';
	try {
		$make( $fx->name )->delete_imported_batch( 25 );
	} catch ( \RuntimeException $e ) {
		$refused = $e->getMessage();
	}
	$holder->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
	$holder->close();
	$check( 'refused while another run holds the lock, nothing deleted', strpos( $refused, 'Another migration is running' ) !== false
		&& count( array_filter( $ownBefore, static fn( $id ) => get_post( $id ) !== null ) ) === count( $ownBefore ) );
	do {
		$del = $make( $fx->name )->delete_imported_batch( 25 );
	} while ( ! $del['done'] && $del['deleted'] > 0 );
	$check( "every event migrated from this source is deleted", $ownBefore !== [] && ! array_filter( $ownBefore, static fn( $id ) => get_post( $id ) !== null ) && $del['remaining'] === 0 );
	$check( "another source's event, a no-provenance legacy copy and a hand-made event survive",
		get_post( $foreign ) !== null && get_post( $legacyCsv ) !== null && get_post( $handMade ) !== null );
	foreach ( [ $foreign, $legacyCsv, $handMade ] as $id ) {
		wp_delete_post( $id, true );
	}
} finally {
	if ( isset( $purgeSideloaded ) ) {
		$purgeSideloaded(); // still on the clone: attachments (and files) a dying check left behind
	}
	$dest->restore();
	$fx->drop();
	$other->drop();
}

echo $fail === 0 ? "\nALL MIGRATION CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
