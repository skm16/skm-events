<?php
declare( strict_types = 1 );

// Standalone — no WordPress. Run: php tests/event-mapper-test.php
require __DIR__ . '/../src/Events/OrdinalHelper.php';
require __DIR__ . '/../src/Import/TecRecurrenceParser.php';
require __DIR__ . '/../src/Import/EventMapper.php';

use SkmEvents\Import\EventMapper;

$fail = 0;
function check( string $label, bool $cond, int &$fail ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $fail++; }
}

$m = new EventMapper();

$base = [
	'ID' => '419', 'Title' => 'Riverside Caregiver Support Group', 'Content' => '<p>Hi</p>',
	'Excerpt' => '', 'Date' => '2020-01-01 00:00:00', 'Status' => 'publish',
	'_EventStartDate' => '2021-08-10 18:00:00', '_EventEndDate' => '2021-08-10 19:00:00',
	'_EventAllDay' => '', '_EventTimezone' => 'UTC+0', '_EventURL' => 'https://x.org',
	'_EventCost' => '', '_EventRecurrence' => '',
	'Event Categories' => 'Support Groups>Caregiver Support Groups', 'Tags' => '',
	'_EventVenueID' => '407', '_EventOrganizerID' => '406', 'Image URL' => '',
];

$r = $m->map( $base );
check( 'importable publish', $r['importable'] === true, $fail );
check( 'tec id parsed', $r['tec_id'] === 419, $fail );
// The source timezone is carried through rather than normalized: it feeds the
// _skm_start_ts sort key and the ICS feed's UTC conversion, which are wrong by the
// zone offset if every event is stamped as New York. Malformed values like this
// fixture's 'UTC+0' migration artifact are absorbed downstream by Helpers::tz().
check( 'timezone carried through', $r['fields']['timezone'] === 'UTC+0', $fail );

$tzReal = $m->map( [ '_EventTimezone' => 'Asia/Singapore' ] + $base );
check( 'real timezone preserved', $tzReal['fields']['timezone'] === 'Asia/Singapore', $fail );

$tzNone = $m->map( [ '_EventTimezone' => '' ] + $base );
check( 'missing timezone falls back to NY', $tzNone['fields']['timezone'] === 'America/New_York', $fail );
check( 'start mapped', $r['fields']['start_at'] === '2021-08-10 18:00:00', $fail );
check( 'end mapped', $r['fields']['end_at'] === '2021-08-10 19:00:00', $fail );
check( 'website mapped', $r['fields']['event_website'] === 'https://x.org', $fail );
check( 'venue tec id captured', $r['venue_tec_id'] === '407', $fail );
check( 'org tec id captured', $r['org_tec_id'] === '406', $fail );
check( 'single venue becomes a one-item list', $r['venue_tec_ids'] === [ '407' ], $fail );
check( 'single organizer becomes a one-item list', $r['org_tec_ids'] === [ '406' ], $fail );

// TEC stores co-hosts as repeated postmeta, exported '|'-joined. Reading only the
// first id dropped 112 organizer links here and, worse, meant 50 organizations
// were never created at all — so both the list and the legacy scalar are pinned.
$multi = $m->map( [ '_EventOrganizerID' => '947|977', '_EventVenueID' => '407|408' ] + $base );
check( 'multi organizer splits into a list', $multi['org_tec_ids'] === [ '947', '977' ], $fail );
check( 'multi venue splits into a list', $multi['venue_tec_ids'] === [ '407', '408' ], $fail );
check( 'legacy scalar keeps the FIRST id, not the whole string', $multi['org_tec_id'] === '947', $fail );

$three = $m->map( [ '_EventOrganizerID' => '997|998|1000' ] + $base );
check( 'three organizers split', $three['org_tec_ids'] === [ '997', '998', '1000' ], $fail );

$none = $m->map( [ '_EventOrganizerID' => '', '_EventVenueID' => '' ] + $base );
check( 'empty relations give empty lists', $none['org_tec_ids'] === [] && $none['venue_tec_ids'] === [], $fail );

$zero = $m->map( [ '_EventOrganizerID' => '0' ] + $base );
check( 'a literal 0 is not treated as an id', $zero['org_tec_ids'] === [], $fail );
check( 'status scheduled', $r['fields']['event_status'] === 'scheduled', $fail );
check( 'title carried', $r['post']['post_title'] === 'Riverside Caregiver Support Group', $fail );

// --- All-day normalization ---
$allday = array_merge( $base, [ '_EventAllDay' => 'yes' ] );
check( "all_day 'yes' -> '1'", $m->map( $allday )['fields']['all_day'] === '1', $fail );
$allday1 = array_merge( $base, [ '_EventAllDay' => '1' ] );
check( "all_day '1' -> '1'", $m->map( $allday1 )['fields']['all_day'] === '1', $fail );
check( "all_day '' -> '0'", $m->map( $base )['fields']['all_day'] === '0', $fail );

// --- Drafts migrate and KEEP their status ---
// They were previously skipped, which silently lost 49 real draft events on
// a migrated site (one with a future start date). Importing them as 'publish' would be
// worse than skipping, so the status must survive the round trip.
$rd = $m->map( array_merge( $base, [ 'Status' => 'draft' ] ) );
check( 'draft is importable', $rd['importable'] === true, $fail );
check( 'draft stays a draft', $rd['post']['post_status'] === 'draft', $fail );

$rp = $m->map( array_merge( $base, [ 'Status' => 'pending' ] ) );
check( 'pending is importable', $rp['importable'] === true, $fail );
check( 'pending stays pending', $rp['post']['post_status'] === 'pending', $fail );

$rpriv = $m->map( array_merge( $base, [ 'Status' => 'private' ] ) );
check( 'private stays private', $rpriv['post']['post_status'] === 'private', $fail );

$rfut = $m->map( array_merge( $base, [ 'Status' => 'future' ] ) );
check( 'future stays future', $rfut['post']['post_status'] === 'future', $fail );

// --- Trashed rows are still skipped ---
$rt = $m->map( array_merge( $base, [ 'Status' => 'trash' ] ) );
check( 'trashed not importable', $rt['importable'] === false, $fail );
$rauto = $m->map( array_merge( $base, [ 'Status' => 'auto-draft' ] ) );
check( 'auto-draft not importable', $rauto['importable'] === false, $fail );

// --- An unrecognized status degrades to draft, never to publish ---
$rweird = $m->map( array_merge( $base, [ 'Status' => 'something-odd' ] ) );
check( 'unknown status degrades to draft', $rweird['post']['post_status'] === 'draft', $fail );
check( 'publish still publishes', $m->map( $base )['post']['post_status'] === 'publish', $fail );

// --- Image URL captured ---
$img = array_merge( $base, [ 'Image URL' => 'https://x.org/a.jpg' ] );
// Featured image: an existing attachment id is preferred over re-downloading.
// Same-install migration -> 1273 events already point at real local attachments,
// and sideloading would duplicate ~51MB and drop their alt text/captions.
$thumb = $m->map( [ '_thumbnail_id' => '4802', 'Image URL' => 'https://x.test/a.png' ] + $base );
check( 'thumbnail id captured', $thumb['thumb_id'] === '4802', $fail );
$noThumb = $m->map( [ '_thumbnail_id' => '', 'Image URL' => 'https://x.test/a.png' ] + $base );
check( 'no thumb id leaves url fallback', $noThumb['thumb_id'] === '' && $noThumb['image_url'] === 'https://x.test/a.png', $fail );
// WP All Export pipe-joins multiple images into one cell; take the first only.
$piped = $m->map( [ 'Image URL' => 'https://x.test/a.png|https://x.test/b.png' ] + $base );
check( 'piped image url takes the first', $piped['image_url'] === 'https://x.test/a.png', $fail );

check( 'image url captured', $m->map( $img )['image_url'] === 'https://x.org/a.jpg', $fail );

// --- Empty website is not set as a field ---
$noUrl = array_merge( $base, [ '_EventURL' => '' ] );
check( 'empty website omitted', ! isset( $m->map( $noUrl )['fields']['event_website'] ), $fail );

// --- Recurrence wired through the parser ---
$weekly = 'a:3:{s:5:"rules";a:1:{i:0;a:6:{s:4:"type";s:6:"Custom";s:6:"custom";a:4:{s:8:"interval";s:1:"1";s:4:"type";s:6:"Weekly";s:4:"week";a:1:{s:3:"day";a:1:{i:0;s:1:"2";}}s:9:"same-time";s:3:"yes";}s:14:"EventStartDate";s:19:"2018-09-25 10:00:00";s:12:"EventEndDate";s:19:"2018-09-25 11:30:00";s:8:"end-type";s:2:"On";s:3:"end";s:10:"2019-11-30";}}s:10:"exclusions";a:0:{}s:11:"description";N;}';
$rec = array_merge( $base, [ '_EventRecurrence' => $weekly ] );
$rr = $m->map( $rec );
check( 'recurrence enabled via parser', $rr['fields']['recurrence_enabled'] === '1', $fail );
// TEC day index 2 = Tuesday; start 2018-09-25 is a Tuesday.
check( 'recurrence weekly days (tue)', $rr['fields']['recurrence_weekly_days'] === [ 'tue' ], $fail );

// --- Featured: TEC's "Featured" checkbox OR "Sticky in Month View" (menu_order -1) ---
// SKM has one flag for both; in the migrated data they were always set together.
check( 'no flags -> not featured', $m->map( $base )['fields']['featured'] === '0', $fail );
check( '_tribe_featured=1 -> featured', $m->map( [ '_tribe_featured' => '1' ] + $base )['fields']['featured'] === '1', $fail );
check( 'menu_order -1 (sticky) -> featured', $m->map( [ 'Menu Order' => '-1' ] + $base )['fields']['featured'] === '1', $fail );
check( 'menu_order 0 -> not featured', $m->map( [ 'Menu Order' => '0' ] + $base )['fields']['featured'] === '0', $fail );

// --- Terms are assigned by the Migrator from source term IDs, not by the mapper ---
check( 'mapper no longer emits terms', ! array_key_exists( 'terms', $m->map( $base ) ), $fail );

echo $fail === 0 ? 'ALL PASS' . PHP_EOL : "$fail FAILED" . PHP_EOL;
exit( $fail === 0 ? 0 : 1 );
