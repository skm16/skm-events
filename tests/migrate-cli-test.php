<?php
/**
 * `wp skm-events migrate-tec`: dry run, apply, refusal of an unrelated source,
 * bad input. In-process, against an isolated destination clone.
 *
 * Run: wp eval-file app/public/wp-content/plugins/skm-events/tests/migrate-cli-test.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, 'Run via: wp eval-file ' . __FILE__ . "\n" );
	exit( 1 );
}

require_once __DIR__ . '/support/TecFixtureDb.php';
require_once __DIR__ . '/support/TecDestination.php';

use SkmTest\TecDestination;
use SkmTest\TecFixtureDb;

$fail  = 0;
$check = static function ( string $label, bool $ok ) use ( &$fail ) {
	printf( "  [%s] %s\n", $ok ? 'PASS' : 'FAIL', $label );
	if ( ! $ok ) { $fail++; }
};
$run    = static fn( string $flags ) => WP_CLI::runcommand( 'skm-events migrate-tec ' . $flags, [ 'return' => 'all', 'exit_error' => false, 'launch' => false ] );
// A failed command: non-zero exit AND the specific message (any other error would also exit non-zero).
$fails = static fn( $r, string $text ): bool => $r->return_code !== 0 && strpos( $r->stderr . $r->stdout, $text ) !== false;
// Error lines on stderr: one failure must print exactly one (a swallowed ExitException prints a second, empty one).
$errorLines = static fn( $r ): int => (int) preg_match_all( '/^Error:/m', $r->stderr );
$events = static fn( string $title ): array => get_posts( [ 'post_type' => 'skm_event', 'post_status' => 'any', 'title' => $title, 'fields' => 'ids' ] );

$fx    = TecFixtureDb::create();
$other = TecFixtureDb::create();                            // another site
$copy  = TecFixtureDb::create( 'https://renamed.example' ); // $fx's site under another address
$dest  = TecDestination::isolate();
try {
	$u        = bin2hex( random_bytes( 3 ) );
	$dates    = [ '_EventStartDate' => '2030-08-01 10:00:00', '_EventEndDate' => '2030-08-01 11:00:00' ];
	$cliEvent = $fx->post( 'tribe_events', [ 'post_title' => "FX CLI $u", 'post_name' => "fx-cli-$u" ], $dates );
	$other->post( 'tribe_events', [ 'ID' => $cliEvent, 'post_title' => "FX CLI other $u", 'post_name' => "fx-cli-$u" ], $dates ); // same ID, type and slug

	echo "=== this site's own TEC data, once TEC is inactive: a re-run warns before it runs ===\n";
	// After cutover TEC's tables stay behind. Migrating again would re-create events deleted here and overwrite edits made here.
	$warning = 'The Events Calendar is no longer active. Migrating again re-creates events that were deleted here and overwrites edits made here since with older Events Calendar data. Only run it if that\'s what you want.';
	$admin   = (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 );
	$screen  = static function () use ( $admin ): string {
		wp_set_current_user( $admin );
		ob_start();
		( new \SkmEvents\Admin\MigratePage() )->render();
		wp_set_current_user( 0 );
		return (string) ob_get_clean();
	};
	$check( 'precondition: The Events Calendar is inactive on this site, and an administrator exists', ! class_exists( 'Tribe__Events__Main' ) && $admin > 0 );
	$ownTec   = (int) wp_insert_post( [ 'post_type' => 'tribe_events', 'post_status' => 'publish', 'post_title' => "FX CLI own $u", 'meta_input' => $dates ] ); // this site's own TEC tables
	$ownFirst = $run( '--apply' );
	$ownCopy  = $events( "FX CLI own $u" );
	$check( 'nothing migrated before that first run: no warning', $ownFirst->return_code === 0 && count( $ownCopy ) === 1 && strpos( $ownFirst->stdout . $ownFirst->stderr, $warning ) === false );
	$ownAgain = $run( '' );
	$check( 'with migrated items, a run from this site\'s own database warns', $ownAgain->return_code === 0 && strpos( $ownAgain->stderr, 'Warning: ' . $warning ) !== false );
	$html = $screen();
	$check( 'and the admin screen shows it above the buttons', strpos( $html, esc_html( $warning ) ) !== false && strpos( $html, esc_html( $warning ) ) < (int) strpos( $html, 'id="skm-run"' ) );
	// Later sections expect none of this.
	wp_delete_post( $ownCopy[0], true );
	wp_delete_post( $ownTec, true );
	$check( 'cleaned up: with nothing migrated the admin screen does not warn', $events( "FX CLI own $u" ) === [] && strpos( $screen(), esc_html( $warning ) ) === false );

	echo "\n=== dry run ===\n";
	$dry = $run( '--source-db=' . $fx->name );
	$check( 'exits 0', $dry->return_code === 0 );
	$check( 'says it is a dry run', strpos( $dry->stdout, 'Dry run complete' ) !== false );
	$check( 'reports every phase', strpos( $dry->stdout, 'terms ' ) !== false && strpos( $dry->stdout, 'removals ' ) !== false );
	$check( 'wrote nothing', $events( "FX CLI $u" ) === [] );

	echo "\n=== only a true-ish --apply writes ===\n";
	foreach ( [ 'false', 'no', 'maybe' ] as $value ) {
		$notApplied = $run( '--source-db=' . $fx->name . ' --apply=' . $value );
		$check( "--apply=$value is a dry run that writes nothing", $notApplied->return_code === 0 && strpos( $notApplied->stdout, 'Dry run complete' ) !== false && $events( "FX CLI $u" ) === [] );
	}

	echo "\n=== apply ===\n";
	$apply = $run( '--source-db=' . $fx->name . ' --apply' );
	$check( 'exits 0 and says so', $apply->return_code === 0 && strpos( $apply->stdout, 'Migration applied' ) !== false );
	$created = $events( "FX CLI $u" );
	$check( 'created the event once', count( $created ) === 1 );

	echo "\n=== renaming the only migrated item in TEC, then re-running ===\n";
	$fx->update_post( $cliEvent, [ 'post_title' => "FX CLI renamed $u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ] );
	$renamed = $run( '--source-db=' . $fx->name . ' --apply' );
	$check( 'is not refused (slug and date still match)', $renamed->return_code === 0 );
	$check( 'updates it in place', $events( "FX CLI renamed $u" ) === $created );
	$check( 'another database as the source: no warning about this site\'s TEC', strpos( $renamed->stdout . $renamed->stderr, $warning ) === false );

	echo "\n=== an unrelated source is refused, even where source IDs collide ===\n";
	$refused = $run( '--source-db=' . $other->name . ' --apply' );
	$check( 'exits non-zero', $refused->return_code !== 0 );
	$check( 'explains why, with one Error line', $fails( $refused, 'does not look like the origin' ) && $errorLines( $refused ) === 1 );
	$check( 'did not overwrite the colliding event', $events( "FX CLI other $u" ) === [] && $events( "FX CLI renamed $u" ) === $created );

	echo "\n=== the same site under another address: refused until --source-is says so ===\n";
	$copy->post( 'tribe_events', [ 'ID' => $cliEvent, 'post_title' => "FX CLI moved $u", 'post_name' => "fx-cli-$u", 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 120 ) ], $dates );
	$check( 'refused without the mapping', $run( '--source-db=' . $copy->name . ' --apply' )->return_code !== 0 && $events( "FX CLI moved $u" ) === [] );
	$mapped = $run( '--source-db=' . $copy->name . ' --source-is=' . $fx->siteUrl . ' --apply' );
	$check( 'accepted with --source-is, updating in place', $mapped->return_code === 0 && $events( "FX CLI moved $u" ) === $created );
	$check( 'provenance still names the original site', get_post_meta( $created[0], \SkmEvents\Migrate\Migrator::PROVENANCE_KEY, true ) === $fx->siteUrl );

	echo "\n=== bad input: each fails with its own message ===\n";
	$check( 'rejects an unsafe database name', $fails( $run( '--source-db=bad.name' ), 'Invalid database name: bad.name' ) );
	$check( 'errors on a missing database', $fails( $run( '--source-db=skm_no_such_db_' . $u ), 'Database not found: skm_no_such_db_' . $u ) );
	$noEvents = $run( '--source-db=' . $fx->name . ' --source-prefix=nope_' );
	$check( 'errors when the source has no TEC data, with one Error line', $fails( $noEvents, 'No The Events Calendar events found' ) && $errorLines( $noEvents ) === 1 );
	$check( "errors when this site's own database has no TEC data", $fails( $run( '' ), 'No The Events Calendar events found' ) );
	$check( 'rejects a --source-is that is not a URL', $fails( $run( '--source-db=' . $fx->name . ' --source-is=nope' ), '--source-is must be a URL' ) );
	$check( 'rejects a --source-is that is not http(s)', $fails( $run( '--source-db=' . $fx->name . ' --source-is=ftp://x.example' ), '--source-is must be a URL' ) );
	$check( 'checks --source-is before opening the source database', $fails( $run( '--source-db=skm_no_such_db_' . $u . ' --source-is=nope' ), '--source-is must be a URL' ) );

	echo "\n=== a term that fails to migrate says why, and the run fails ===\n";
	$badCat  = $fx->term( 'tribe_events_cat', "FX CLI Cat $u", "skm-fx-cli-cat-$u" );
	$noTerm  = static fn( $term ) => $term === "FX CLI Cat $u" ? new \WP_Error( 'skm_test', 'term refused' ) : $term; // an API error, not an exception
	add_filter( 'pre_insert_term', $noTerm );
	$termRun = $run( '--source-db=' . $fx->name . ' --apply=yes' ); // also pins that --apply=yes applies
	remove_filter( 'pre_insert_term', $noTerm );
	$check( 'the warning names the term and its cause', strpos( $termRun->stderr . $termRun->stdout, "terms category #$badCat FX CLI Cat $u: term refused" ) !== false );
	$check( 'the run exits non-zero', $fails( $termRun, 'failed and were rolled back' ) );
} finally {
	$dest->restore();
	$fx->drop();
	$other->drop();
	$copy->drop();
}

echo $fail === 0 ? "\nALL CLI CHECKS PASSED\n" : "\n{$fail} FAILED\n";
exit( $fail === 0 ? 0 : 1 );
