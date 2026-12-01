<?php
/**
 * Plugin-owned presentation (F03, F13, F14, F15, F17.2, F17.3): every SKM page
 * renders through real HTTP requests on an unmodified classic theme (Twenty
 * Twenty-One) and an unmodified block theme (Twenty Twenty-Five), with no
 * theme code and without ACF.
 *
 * Needs the disposable site's HTTP server running at home_url() (see the
 * integration harness README), because block-theme rendering, asset printing
 * and redirects only happen in a real front-end request:
 *
 *   SKM_IT_DB=skm_it_x serve.sh <port>      (background)
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/presentation-pages-test.php
 *
 * SKM_IT_THEMES picks the themes (comma-separated; first classic, then
 * block), e.g. SKM_IT_THEMES=twentytwentyone,twentytwentyfour on a WordPress
 * 6.5 site, where Twenty Twenty-Five (6.7+) cannot run.
 *
 * It switches the site's theme, creates a throwaway classic theme
 * (wp-content/themes/skm-it-generic-tax-<db>) and a database block template, and
 * removes all of them — and its fixtures — before it finishes.
 */

require __DIR__ . '/support/wp-test.php';

global $wpdb;

use SkmEvents\Fields\FieldStore;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;

$t = new SkmTest\Checks();

$themes      = array_values( array_filter( explode( ',', (string) ( getenv( 'SKM_IT_THEMES' ) ?: 'twentytwentyone,twentytwentyfive' ) ) ) );
$block_theme = (string) ( current( array_filter( $themes, static fn( string $s ): bool => wp_get_theme( $s )->is_block_theme() ) ) ?: 'twentytwentyfive' );
global $wp_version;
echo 'WordPress ' . $wp_version . '; themes: ' . implode( ', ', $themes ) . PHP_EOL;
echo 'ACF active: ' . ( function_exists( 'get_field' ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'Server: ' . home_url( '/' ) . PHP_EOL;

$probe = wp_remote_get( home_url( '/' ), [ 'timeout' => 30 ] );
if ( is_wp_error( $probe ) ) {
	fwrite( STDERR, 'The site HTTP server is not reachable at ' . home_url( '/' ) . ': ' . $probe->get_error_message() . "\n" );
	exit( 1 );
}

// ------------------------------------------------------------------ fixtures
$made       = [];
$terms      = [];
// Named per database: themes/ is shared by every disposable site, so parallel
// runs must not see each other's throwaway theme files.
$theme_slug = 'skm-it-generic-tax-' . DB_NAME;
$theme_dir  = WP_CONTENT_DIR . '/themes/' . $theme_slug;
$orig_theme = get_stylesheet();
$orig_opts  = [];
foreach ( [ 'events_archive_page', 'use_tec_urls' ] as $o ) {
	$orig_opts[ $o ] = FieldStore::has_option( $o ) ? FieldStore::get_option( $o ) : null;
}
$log      = defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
clearstatcache();
$log_from = is_file( $log ) ? filesize( $log ) : 0;

$post = static function ( string $type, string $title, array $extra = [] ) use ( &$made ): int {
	$id     = (int) wp_insert_post( $extra + [ 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $title ] );
	$made[] = $id;
	return $id;
};
$raw = static function ( int $id, array $rows ): void {
	foreach ( $rows as $k => $v ) {
		update_post_meta( $id, $k, $v ); // bypasses FieldStore: legacy ACF-layout rows as imported
	}
};
$day = static fn( int $n, string $time = '18:00:00' ): string => ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( "+$n days" )->format( 'Y-m-d' ) . ' ' . $time;

// Logo attachment.
$upload = wp_upload_dir();
$file   = $upload['path'] . '/skm-pt-logo.png';
$img    = imagecreatetruecolor( 200, 100 );
imagefill( $img, 0, 0, imagecolorallocate( $img, 20, 90, 160 ) );
imagepng( $img, $file );
$logo   = (int) wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'PT logo', 'post_status' => 'inherit' ], $file );
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_update_attachment_metadata( $logo, wp_generate_attachment_metadata( $logo, $file ) );
update_post_meta( $logo, '_wp_attachment_image_alt', 'PT Collective logo' );
$made[] = $logo;

$venue = $post( 'skm_event_venue', 'PT Harbour Hall', [ 'post_name' => 'pt-harbour-hall' ] );
$raw( $venue, [
	'address_1' => "\u{00A0}12 Marina Boulevard", '_address_1' => 'field_skm_v_addr1',
	'city' => 'Singapore', '_city' => 'field_skm_v_city',
	'postal_code' => '018982', '_postal_code' => 'field_skm_v_zip',
	'country' => 'Singapore', '_country' => 'field_skm_v_country',
	'lat' => '1.2789', '_lat' => 'field_skm_v_lat', 'lng' => '103.8536', '_lng' => 'field_skm_v_lng',
	'phone' => '+ 65 6332 4388', '_phone' => 'field_skm_o_phone',
	'email' => 'hello@pt-hall.example', '_email' => 'field_skm_v_email',
	'website' => 'www.example.org', '_website' => 'field_skm_v_web',
	'accessibility_notes' => 'Step-free entrance on the east side.', '_accessibility_notes' => 'field_skm_v_access',
	'parking_notes' => 'Paid parking in the basement.', '_parking_notes' => 'field_skm_v_parking',
] );
$venue_bare = $post( 'skm_event_venue', 'PT Bare Venue', [ 'post_name' => 'pt-bare-venue' ] );

$org = $post( 'skm_event_organizer', 'PT Collective', [ 'post_name' => 'pt-collective' ] );
$raw( $org, [
	'contact_name' => 'Ada Lim', '_contact_name' => 'field_skm_o_contact',
	'email' => 'ada@pt-collective.example', '_email' => 'field_skm_o_email',
	'phone' => '+ 65 6332 4388', '_phone' => 'field_skm_o_phone',
	'website' => 'www.example.org', '_website' => 'field_skm_o_web',
	'logo' => (string) $logo, '_logo' => 'field_skm_o_logo',
	'description' => '<p>We run <strong>community arts</strong> events.</p><script>alert(1)</script>', '_description' => 'field_skm_o_desc',
] );

$cat     = wp_insert_term( 'PT Yoga', 'skm_event_category', [ 'slug' => 'pt-yoga', 'description' => 'PT stretch and breathe.' ] );
$tag     = wp_insert_term( 'PT Outdoor', 'skm_event_tag', [ 'slug' => 'pt-outdoor' ] );
$other   = wp_insert_term( 'PT Talks', 'skm_event_category', [ 'slug' => 'pt-talks' ] );
$terms   = [ [ (int) $cat['term_id'], 'skm_event_category' ], [ (int) $tag['term_id'], 'skm_event_tag' ], [ (int) $other['term_id'], 'skm_event_category' ] ];
FieldStore::set_term( (int) $cat['term_id'], 'category_color', '#7a1f5c' );

$series = $post( 'skm_event_series', 'PT Sunset Sessions', [ 'post_name' => 'pt-sunset-sessions' ] );
FieldStore::set( $series, 'series_description', 'PT evening sessions.' );
FieldStore::set( $series, 'series_venue', $venue );

$event = static function ( string $title, string $slug, array $fields, array $tax = [] ) use ( $post ): int {
	$id = $post( 'skm_event', $title, [ 'post_name' => $slug, 'post_content' => '<p>Body of ' . $title . '.</p>' ] );
	foreach ( $fields as $k => $v ) {
		FieldStore::set( $id, $k, $v );
	}
	foreach ( $tax as $taxonomy => $slugs ) {
		wp_set_object_terms( $id, $slugs, $taxonomy );
	}
	SkmEvents\Events\EventSync::reindex( $id );
	return $id;
};
$ev_rsvp   = $event( 'PT Open Studio', 'pt-open-studio', [ 'start_at' => $day( 10 ), 'end_at' => $day( 10, '20:00:00' ), 'venues' => [ $venue ], 'organizers' => [ $org ], 'series' => $series, 'rsvp_enabled' => 1, 'rsvp_capacity' => 20 ], [ 'skm_event_category' => [ 'pt-yoga' ], 'skm_event_tag' => [ 'pt-outdoor' ] ] );
$ev_plain  = $event( 'PT Harbour Talk', 'pt-harbour-talk', [ 'start_at' => $day( 12 ), 'venues' => [ $venue ], 'organizers' => [ $org ] ], [ 'skm_event_category' => [ 'pt-talks' ] ] );
$ev_hybrid = $event( 'PT Hybrid Lecture', 'pt-hybrid-lecture', [ 'start_at' => $day( 14 ), 'virtual_mode' => 'hybrid', 'virtual_notes' => "Doors open online early.\n\nCaptions <em>provided</em>.<script>bad()</script>" ], [ 'skm_event_category' => [ 'pt-yoga' ] ] );

$page_embed   = $post( 'page', 'PT Calendar Embed', [ 'post_name' => 'pt-calendar-embed', 'post_content' => "<p>PT intro.</p>\n[skm_events view=\"list\"]" ] );
$page_archive = $post( 'page', 'PT Whats On', [ 'post_name' => 'pt-whats-on', 'post_content' => '<p>PT everything happening.</p>' ] );
$page_withsc  = $post( 'page', 'PT Whats On Embedded', [ 'post_name' => 'pt-whats-on-embedded', 'post_content' => "<p>PT own embed.</p>\n[client_events view=\"list\"]" ] );
$page_same    = $post( 'page', 'PT Same URL', [ 'post_name' => 'program-events' ] );

// Review fixtures: a password-protected RSVP event; an event and a series
// whose venue/organizer were deleted (and nothing else to list); stored
// '</script>' in a venue name/address; the content block placed in post content.
$ev_locked = $event( 'PT Members Night', 'pt-members-night', [ 'start_at' => $day( 11 ), 'rsvp_enabled' => 1, 'rsvp_capacity' => 10, 'virtual_mode' => 'hybrid', 'virtual_notes' => 'PT-LOCKED-VIRTUAL', 'custom_notes' => 'PT-LOCKED-NOTES' ] );
wp_update_post( [ 'ID' => $ev_locked, 'post_password' => 'pt-secret' ] );
$ev_ghost = $event( 'PT Ghost Refs', 'pt-ghost-refs', [ 'start_at' => $day( 15 ), 'virtual_mode' => 'virtual' ] );
$raw( $ev_ghost, [ 'venues' => [ '999999' ], '_venues' => 'field_skm_venues', 'organizers' => [ '999998' ], '_organizers' => 'field_skm_organizers' ] );
$series_ghost = $post( 'skm_event_series', 'PT Ghost Series', [ 'post_name' => 'pt-ghost-series' ] );
$raw( $series_ghost, [ 'series_venue' => '999999', '_series_venue' => 'field_skm_s_venue' ] );
$venue_x = $post( 'skm_event_venue', 'PT Xss Venue', [ 'post_name' => 'pt-xss-venue' ] );
$raw( $venue_x, [ 'city' => 'PT Town</script><script>window.__pty=1</script>', '_city' => 'field_skm_v_city' ] );
$wpdb->update( $wpdb->posts, [ 'post_title' => 'PT Hall</script><script>window.__ptx=1</script>' ], [ 'ID' => $venue_x ] ); // as an import writes it: no title kses
clean_post_cache( $venue_x );
$ev_x       = $event( 'PT Xss Event', 'pt-xss-event', [ 'start_at' => $day( 16 ), 'venues' => [ $venue_x ] ] );
$block      = '<!-- wp:paragraph --><p>PT block intro.</p><!-- /wp:paragraph --><!-- wp:skm-events/content /-->';
$ev_block   = $event( 'PT Block Body', 'pt-block-body', [ 'start_at' => $day( 17 ) ] );
wp_update_post( [ 'ID' => $ev_block, 'post_content' => $block ] );
$page_block = $post( 'page', 'PT Block Archive', [ 'post_name' => 'pt-block-archive', 'post_content' => $block ] );
$orig_wp    = [ 'page_for_posts' => get_option( 'page_for_posts' ), 'show_on_front' => get_option( 'show_on_front' ) ];

// ------------------------------------------------------------------- helpers
$get = static function ( string $url, int $redirects = 5 ): array {
	$r = wp_remote_get( $url, [ 'timeout' => 60, 'redirection' => $redirects ] );
	if ( is_wp_error( $r ) ) {
		return [ 'code' => 0, 'body' => '', 'location' => '' ];
	}
	return [ 'code' => (int) wp_remote_retrieve_response_code( $r ), 'body' => (string) wp_remote_retrieve_body( $r ), 'location' => (string) wp_remote_retrieve_header( $r, 'location' ) ];
};
$count  = static fn( string $html, string $re ): int => (int) preg_match_all( $re, $html );
$roots  = static fn( string $html ): int => (int) preg_match_all( '/class="skm-events-root[" ]/', $html );
$forms  = static fn( string $html ): int => (int) preg_match_all( '/<form[^>]*class="skm-rsvp-form/', $html );
$css    = static fn( string $html ): bool => (bool) preg_match( '/<link[^>]+id=["\']skm-events-css["\']/', $html );
$js     = static fn( string $html ): bool => (bool) preg_match( '/<script[^>]+id=["\']skm-events-js["\']/', $html );
$in_head = static function ( string $html ): bool {
	$head = strstr( $html, '</head>', true );
	return $head !== false && (bool) preg_match( '/id=["\']skm-events-css["\']/', $head );
};
$chrome = static function ( string $html, string $theme ): bool {
	return wp_get_theme( $theme )->is_block_theme()
		? str_contains( $html, '<header class="wp-block-template-part' ) && str_contains( $html, '<footer class="wp-block-template-part' ) && str_contains( $html, 'wp-block-site-title' )
		: str_contains( $html, 'id="masthead"' ) && str_contains( $html, 'id="colophon"' ) && str_contains( $html, 'site-title' );
};
$text = static fn( string $html ): string => html_entity_decode( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ), ENT_QUOTES );

$urls = [
	'event'     => get_permalink( $ev_rsvp ),
	'plain'     => get_permalink( $ev_plain ),
	'hybrid'    => get_permalink( $ev_hybrid ),
	'series'    => get_permalink( $series ),
	'venue'     => get_permalink( $venue ),
	'venueBare' => get_permalink( $venue_bare ),
	'org'       => get_permalink( $org ),
	'archive'   => get_post_type_archive_link( 'skm_event' ),
	'category'  => get_term_link( (int) $cat['term_id'], 'skm_event_category' ),
	'tag'       => get_term_link( (int) $tag['term_id'], 'skm_event_tag' ),
	'embed'     => get_permalink( $page_embed ),
];
$page_url = (string) get_permalink( $page_archive );

// Toggle "Use The Events Calendar's URLs" the way a settings save does: the
// NEXT request flushes rewrite rules. This long-running CLI process caches the
// flush flag in memory, so clear that copy before re-raising the flag.
$tec_mode = static function ( int $on ) use ( $get ): void {
	FieldStore::set_option( 'use_tec_urls', $on );
	wp_cache_delete( 'skm_events_flush_rewrites', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	update_option( 'skm_events_flush_rewrites', 1, false );
	$get( home_url( '/' ) );
};

try {
	foreach ( $themes as $theme ) {
		switch_theme( $theme );
		$t->section( "Theme: $theme (" . ( wp_is_block_theme() ? 'block' : 'classic' ) . ')' );

		// ---- every page: theme chrome kept, stylesheet present, one <h1>
		$pages = [];
		foreach ( $urls as $name => $url ) {
			$pages[ $name ] = $get( (string) $url );
			$h              = $pages[ $name ]['body'];
			$t->check( "$name: 200, theme header/footer, stylesheet, one h1, one main", $pages[ $name ]['code'] === 200 && $chrome( $h, $theme ) && $css( $h ) && $count( $h, '/<h1[\s>]/' ) === 1 && $count( $h, '/<main[\s>]/' ) === 1,
				"code {$pages[$name]['code']} chrome " . (int) $chrome( $h, $theme ) . ' css ' . (int) $css( $h ) . ' h1 ' . $count( $h, '/<h1[\s>]/' ) . ' main ' . $count( $h, '/<main[\s>]/' ) );
		}

		// ---- F03: registration once on the eligible event, never elsewhere
		$t->check( 'F03 event: RSVP form exactly once', $forms( $pages['event']['body'] ) === 1 && $count( $pages['event']['body'], '/class="skm-events-single__rsvp"/' ) === 1, 'forms ' . $forms( $pages['event']['body'] ) );
		$t->check( 'F03 RSVP-disabled event: no form, no section', $forms( $pages['plain']['body'] ) === 0 && ! str_contains( $pages['plain']['body'], 'skm-events-single__rsvp' ) );
		foreach ( [ 'series', 'venue', 'org', 'archive', 'category', 'embed' ] as $name ) {
			$t->check( "F03 $name: no RSVP form", $forms( $pages[ $name ]['body'] ) === 0 );
		}

		// ---- event page content
		$ev = $pages['event']['body'];
		$t->check( 'event: next occurrence, linked venue/organizer, category pill colour, JSON-LD, all-events link',
			str_contains( $ev, 'skm-events-single__when' ) && str_contains( $ev, 'href="' . get_permalink( $venue ) . '"' ) && str_contains( $ev, 'href="' . get_permalink( $org ) . '"' )
			&& str_contains( $ev, '--skm-cat:#7a1f5c' ) && str_contains( $ev, 'application/ld+json' ) && str_contains( $ev, 'class="skm-events-single__back"' ) );
		$t->check( 'event: venue address (trimmed of the leading non-breaking space, with the country) links to Google Maps in a new tab', str_contains( $ev, 'href="https://www.google.com/maps/search/?api=1&#038;query=12%20Marina%20Boulevard%2C%20Singapore%20018982%2C%20Singapore" target="_blank" rel="noopener nofollow">12 Marina Boulevard, Singapore 018982, Singapore<span class="screen-reader-text"> (map, opens in a new tab)</span></a>' ) );

		// ---- F17.3 virtual notes
		$hy = $pages['hybrid']['body'];
		$t->check( 'F17.3 virtual notes rendered with wpautop + kses', str_contains( $hy, '<div class="skm-events__virtual-notes"><p>Doors open online early.</p>' ) && str_contains( $hy, '<em>provided</em>' ) && ! str_contains( $hy, '<script>bad' ) );

		// ---- F14 venue / organizer pages from raw ACF-layout meta
		$v  = $pages['venue']['body'];
		$vt = $text( $v );
		$t->check( 'F14 venue: address lines, tel:, mailto:, normalised website, notes, map link',
			str_contains( $v, '<span class="skm-events-place__line">12 Marina Boulevard</span>' ) && str_contains( $vt, 'Singapore 018982' )
			&& str_contains( $v, 'href="tel:+6563324388"' ) && str_contains( $v, 'href="mailto:hello@pt-hall.example"' ) && str_contains( $v, 'href="https://www.example.org"' )
			&& str_contains( $vt, 'Step-free entrance on the east side.' ) && str_contains( $vt, 'Paid parking in the basement.' ) && str_contains( $v, 'href="https://www.google.com/maps/search/?api=1&#038;query=12%20Marina%20Boulevard%2C%20Singapore%20018982%2C%20Singapore" target="_blank" rel="noopener nofollow">View on Google Maps<span class="screen-reader-text"> (opens in a new tab)</span>' ) );
		$t->check( 'F14 venue: upcoming events at this venue only', str_contains( $vt, 'PT Open Studio' ) && str_contains( $vt, 'PT Harbour Talk' ) && ! str_contains( $vt, 'PT Hybrid Lecture' ) );
		$vb = $text( $pages['venueBare']['body'] );
		$t->check( 'F14 bare venue: empty state, no empty headings', str_contains( $vb, 'No upcoming events are scheduled at this venue.' ) && ! str_contains( $pages['venueBare']['body'], 'skm-events-place__address' ) && ! str_contains( $pages['venueBare']['body'], 'skm-events-place__contact' ) );
		$o  = $pages['org']['body'];
		$ot = $text( $o );
		$t->check( 'F14 organizer: contact, tel:, mailto:, website, logo image, description (kses), upcoming',
			str_contains( $ot, 'Ada Lim' ) && str_contains( $o, 'href="tel:+6563324388"' ) && str_contains( $o, 'href="mailto:ada@pt-collective.example"' ) && str_contains( $o, 'href="https://www.example.org"' )
			&& (bool) preg_match( '/<img[^>]+class="skm-events-place__logo[^"]*"[^>]*alt="PT Collective logo"/', $o ) && str_contains( $o, '<strong>community arts</strong>' ) && ! str_contains( $o, '<script>alert' )
			&& str_contains( $ot, 'PT Open Studio' ) && ! str_contains( $ot, 'PT Hybrid Lecture' ) );
		$t->check( 'F14 series: links to its venue page', str_contains( $pages['series']['body'], 'href="' . get_permalink( $venue ) . '"' ) && str_contains( $text( $pages['series']['body'] ), 'PT Open Studio' ) );

		// ---- calendars: archive, taxonomy (F13), shortcode (F15)
		foreach ( [ 'archive', 'category', 'tag', 'embed' ] as $name ) {
			$t->check( "F15 $name: one calendar, script present", $roots( $pages[ $name ]['body'] ) === 1 && $js( $pages[ $name ]['body'] ), 'roots ' . $roots( $pages[ $name ]['body'] ) );
		}
		$t->check( 'F15 shortcode page: stylesheet in <head> (detected in the post content)', $in_head( $pages['embed']['body'] ) );
		$t->check( 'F15 single pages: stylesheet only, no calendar script', ! $js( $pages['venue']['body'] ) && ! $js( $pages['series']['body'] ) );
		$ct = $text( $pages['category']['body'] );
		$t->check( 'F13 category archive: term name + description, only that term\'s events', str_contains( $ct, 'PT Yoga' ) && str_contains( $ct, 'PT stretch and breathe.' ) && str_contains( $ct, 'PT Open Studio' ) && ! str_contains( $ct, 'PT Harbour Talk' ) );
		$tt = $text( $pages['tag']['body'] );
		$t->check( 'F13 tag archive: term name, only that term\'s events', str_contains( $tt, 'PT Outdoor' ) && str_contains( $tt, 'PT Open Studio' ) && ! str_contains( $tt, 'PT Harbour Talk' ) );
		$forged = $get( add_query_arg( 'skm_cat[]', 'pt-talks', (string) $urls['category'] ) )['body'];
		$t->check( 'F13 category archive stays on its own term when a facet names another', ! str_contains( $text( $forged ), 'PT Harbour Talk' ) );

		// ---- block theme: real template parts, no theme-compat header
		if ( wp_is_block_theme() ) {
			$t->check( 'F15 block theme: content block inside the theme\'s own <main>, between header and footer parts',
				(bool) preg_match( '#<header class="wp-block-template-part.*<main[^>]*skm-events-page.*</main>.*<footer class="wp-block-template-part#s', $pages['event']['body'] ) );
		}

		// ---- F17.2 events archive page
		FieldStore::set_option( 'events_archive_page', $page_archive );
		FieldStore::set_option( 'use_tec_urls', 0 );
		$p  = $get( $page_url );
		$pt = $text( $p['body'] );
		$t->check( 'F17.2 archive page: title, its content, one calendar, assets', $p['code'] === 200 && str_contains( $pt, 'PT Whats On' ) && str_contains( $pt, 'PT everything happening.' ) && $roots( $p['body'] ) === 1 && $css( $p['body'] ) && $js( $p['body'] ) && $chrome( $p['body'], $theme ) );
		$t->check( 'F17.2 archive page: toolbar links stay on the page', $count( $p['body'], '#class="skm-events__switcher-link[^"]*"\s+href="(?:https?://[^/"]+)?' . preg_quote( (string) wp_parse_url( $page_url, PHP_URL_PATH ), '#' ) . '\?skm_view=#' ) === 4 );
		$t->check( 'F17.2 Links::archive_url() is the page', Links::archive_url() === get_permalink( $page_archive ) );
		$t->check( 'F17.2 event page "All events" link points to the page', str_contains( $get( (string) $urls['event'] )['body'], 'class="skm-events-single__back"><a href="' . get_permalink( $page_archive ) . '"' ) );
		$r = $get( add_query_arg( [ 'skm_view' => 'month', 'skm_month' => '2026-12', 'utm_source' => 'x' ], (string) $urls['archive'] ), 0 );
		$t->check( 'F17.2 post-type archive redirects (302, the setting can change) to the page, carrying skm_* params only', $r['code'] === 302 && str_starts_with( $r['location'], (string) get_permalink( $page_archive ) ) && str_contains( $r['location'], 'skm_month=2026-12' ) && ! str_contains( $r['location'], 'utm_source' ), "{$r['code']} {$r['location']}" );
		$r = $get( $page_url, 0 );
		$t->check( 'F17.2 the page itself is served, not redirected', $r['code'] === 200 );

		FieldStore::set_option( 'events_archive_page', $page_withsc );
		$p = $get( (string) get_permalink( $page_withsc ) );
		$t->check( 'F17.2 page already embedding [client_events]: exactly one calendar', $roots( $p['body'] ) === 1 && str_contains( $text( $p['body'] ), 'PT own embed.' ) );

		FieldStore::set_option( 'events_archive_page', $page_same );
		$r = $get( (string) $urls['archive'], 0 );
		$t->check( 'F17.2 page URL equal to the archive URL: no redirect (no loop)', get_permalink( $page_same ) === $urls['archive'] && $r['code'] === 200 && $roots( $r['body'] ) === 1, "{$r['code']} " . get_permalink( $page_same ) );

		FieldStore::set_option( 'events_archive_page', $page_archive );
		$tec_mode( 1 );
		$r = $get( home_url( '/events/' ), 0 );
		$t->check( 'F17.2 TEC URL mode: legacy /events/ keeps serving the calendar (no redirect)', $r['code'] === 200 && $roots( $r['body'] ) === 1, "{$r['code']} {$r['location']}" );
		$tec_mode( 0 );
		$t->check( 'F17.2 TEC URL mode off again: archive redirects to the page', $get( (string) $urls['archive'], 0 )['code'] === 302 );

		wp_update_post( [ 'ID' => $page_archive, 'post_status' => 'draft' ] );
		$r = $get( (string) $urls['archive'], 0 );
		$t->check( 'F17.2 unpublished archive page: no redirect, links fall back to the archive', $r['code'] === 200 && Links::archive_url() === $urls['archive'] );
		wp_update_post( [ 'ID' => $page_archive, 'post_status' => 'publish' ] );
		FieldStore::delete_option( 'events_archive_page' );
		$t->check( 'F17.2 no archive page: archive served directly', $get( (string) $urls['archive'], 0 )['code'] === 200 );

		// ---- review fixes
		$r = $get( (string) get_permalink( $ev_locked ) );
		$t->check( 'password-protected event: password form; no registration, joining details or notes', $r['code'] === 200 && str_contains( $r['body'], 'post-password-form' ) && $forms( $r['body'] ) === 0 && ! str_contains( $r['body'], 'skm-events-single__rsvp' ) && ! str_contains( $r['body'], 'PT-LOCKED-' ) && ! str_contains( $r['body'], 'There is no excerpt' ) );
		$pp = wp_remote_post( site_url( 'wp-login.php?action=postpass' ), [ 'body' => [ 'post_password' => 'pt-secret' ], 'redirection' => 0, 'headers' => [ 'Referer' => (string) get_permalink( $ev_locked ) ] ] );
		$r  = wp_remote_get( (string) get_permalink( $ev_locked ), [ 'timeout' => 60, 'cookies' => is_wp_error( $pp ) ? [] : wp_remote_retrieve_cookies( $pp ) ] );
		$b  = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_body( $r );
		$t->check( 'password-protected event, password entered: registration and details shown once', $forms( $b ) === 1 && str_contains( $b, 'PT-LOCKED-VIRTUAL' ) && str_contains( $b, 'PT-LOCKED-NOTES' ) );

		$g = $get( (string) get_permalink( $ev_ghost ) )['body'];
		$t->check( 'event with only deleted venue/organizer refs: no empty Location/Organized by, no empty details box', $count( $g, '/<h1[\s>]/' ) === 1 && ! str_contains( $g, 'skm-events-single__venues' ) && ! str_contains( $g, 'skm-events-single__organizers' ) && ! str_contains( $g, 'skm-events-single__details' ) );
		$g = $get( (string) get_permalink( $series_ghost ) )['body'];
		$t->check( 'series with a deleted venue ref: no empty Location heading', str_contains( $g, 'skm-events-single__title' ) && ! str_contains( $g, 'skm-events-single__venues' ) );

		$x = $get( (string) get_permalink( $ev_x ) )['body'];
		$t->check( 'JSON-LD: stored "</script>" in venue name/address cannot close the script element', str_contains( $x, 'application/ld+json' ) && ! str_contains( $x, '<script>window.__pt' ) && str_contains( $x, 'PT Town\\u003C/script\\u003E' ) );

		$r = $get( (string) get_permalink( $ev_block ) );
		$t->check( 'skm-events/content block in an event\'s own content: page renders once (no recursion)', $r['code'] === 200 && $count( $r['body'], '/class="skm-events-single__title"/' ) === 1 && str_contains( $r['body'], 'PT block intro.' ), "code {$r['code']}" );
		FieldStore::set_option( 'events_archive_page', $page_block );
		$r = $get( (string) get_permalink( $page_block ) );
		$t->check( 'skm-events/content block in the archive page\'s content: one calendar (no recursion)', $r['code'] === 200 && $roots( $r['body'] ) === 1, "code {$r['code']} roots " . $roots( $r['body'] ) );
		$r = $get( trailingslashit( (string) get_permalink( $page_block ) ) . 'embed/' );
		$t->check( 'oEmbed of the archive page: core embed card, not the calendar page', $r['code'] === 200 && str_contains( $r['body'], 'wp-embed' ) && $roots( $r['body'] ) === 0 && ! str_contains( $r['body'], 'skm-events-page' ) );
		FieldStore::delete_option( 'events_archive_page' );
		foreach ( [ 'event', 'venue', 'org', 'series' ] as $name ) {
			$r = $get( trailingslashit( (string) $urls[ $name ] ) . 'embed/' );
			$t->check( "oEmbed of the $name page: core embed card, not the themed page", $r['code'] === 200 && str_contains( $r['body'], 'wp-embed' ) && ! str_contains( $r['body'], 'skm-events-page' ) && ! $chrome( $r['body'], $theme ), "code {$r['code']}" );
		}

		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $page_archive );
		FieldStore::set_option( 'events_archive_page', $page_archive );
		$r = $get( (string) $urls['archive'], 0 );
		$t->check( 'the Posts page chosen as archive page is ignored: no redirect to the blog, links fall back', Links::archive_page_id() === 0 && Links::archive_url() === $urls['archive'] && $r['code'] === 200 && $roots( $r['body'] ) === 1, "{$r['code']} {$r['location']}" );
		FieldStore::delete_option( 'events_archive_page' );
		update_option( 'page_for_posts', $orig_wp['page_for_posts'] );
		update_option( 'show_on_front', $orig_wp['show_on_front'] );

		$r = $get( add_query_arg( 's', rawurlencode( 'PT Harbour Talk' ), (string) $urls['archive'] ) );
		$t->check( 'a search scoped to events gets the theme\'s search results, not the unfiltered calendar', $r['code'] === 200 && $roots( $r['body'] ) === 0 && str_contains( $text( $r['body'] ), 'PT Harbour Talk' ) && ! str_contains( $text( $r['body'] ), 'PT Open Studio' ), "code {$r['code']} roots " . $roots( $r['body'] ) );
	}

	clearstatcache();
	$log_to = is_file( $log ) ? filesize( $log ) : 0;

	// ---- F13: a classic theme with only a generic taxonomy.php. It has no
	// header.php by design, so WordPress logs its own theme-compat notices for
	// it (its index.php does the same); the log check below covers the stock themes.
	$t->section( 'Throwaway classic theme with a generic taxonomy.php' );
	wp_mkdir_p( $theme_dir );
	file_put_contents( "$theme_dir/style.css", "/*\nTheme Name: SKM IT Generic Taxonomy\n*/\n" );
	file_put_contents( "$theme_dir/index.php", "<?php get_header(); ?><main id=\"generic-index\">GENERIC-INDEX</main><?php get_footer();\n" );
	file_put_contents( "$theme_dir/taxonomy.php", "<?php get_header(); ?><main id=\"generic-taxonomy\">GENERIC-TAXONOMY<?php while ( have_posts() ) { the_post(); the_title(); } ?></main><?php get_footer();\n" );
	wp_clean_themes_cache();
	switch_theme( $theme_slug );
	$c = $get( (string) $urls['category'] )['body'];
	$t->check( 'F13 generic taxonomy.php does not replace the plugin calendar (category)', $roots( $c ) === 1 && ! str_contains( $c, 'GENERIC-TAXONOMY' ) && $css( $c ) );
	$g = $get( (string) $urls['tag'] )['body'];
	$t->check( 'F13 generic taxonomy.php does not replace the plugin calendar (tag)', $roots( $g ) === 1 && ! str_contains( $g, 'GENERIC-TAXONOMY' ) );
	file_put_contents( "$theme_dir/taxonomy-skm_event_category.php", "<?php get_header(); ?><main>DELIBERATE-SKM-CATEGORY</main><?php get_footer();\n" );
	$c = $get( (string) $urls['category'] )['body'];
	$t->check( 'F13 deliberate taxonomy-skm_event_category.php is used', str_contains( $c, 'DELIBERATE-SKM-CATEGORY' ) && $roots( $c ) === 0 );
	$t->check( 'F13 tag archive still plugin-rendered (no tag-specific override)', $roots( $get( (string) $urls['tag'] )['body'] ) === 1 );
	mkdir( "$theme_dir/skm-events/content", 0777, true );
	file_put_contents( "$theme_dir/skm-events/content/single-venue.php", "<?php echo '<p>PARTIAL-OVERRIDE ' . esc_html( get_the_title( \$post_id ) ) . '</p>';\n" );
	file_put_contents( "$theme_dir/single-skm_event.php", "<?php get_header(); ?><main>DELIBERATE-SINGLE-EVENT</main><?php get_footer();\n" );
	$t->check( 'skm-events/content/<page>.php partial override replaces only the body', str_contains( $get( (string) $urls['venue'] )['body'], 'PARTIAL-OVERRIDE PT Harbour Hall' ) );
	$t->check( 'single-skm_event.php theme override still wins', str_contains( $get( (string) $urls['event'] )['body'], 'DELIBERATE-SINGLE-EVENT' ) );

	// ---- block theme: a deliberate SKM block template wins
	$t->section( 'Block theme with a deliberate single-skm_event template' );
	switch_theme( $block_theme );
	$tpl = (int) wp_insert_post( [
		'post_type'    => 'wp_template',
		'post_status'  => 'publish',
		'post_name'    => 'single-skm_event',
		'post_title'   => 'Single SKM event (test)',
		'post_content' => '<!-- wp:template-part {"slug":"header"} /--><!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:paragraph --><p>DELIBERATE-BLOCK-TEMPLATE</p><!-- /wp:paragraph --><!-- wp:skm-events/content /--></main><!-- /wp:group --><!-- wp:template-part {"slug":"footer"} /-->',
		'tax_input'    => [ 'wp_theme' => [ $block_theme ] ],
	] );
	wp_set_object_terms( $tpl, $block_theme, 'wp_theme' );
	$made[] = $tpl;
	$b = $get( (string) $urls['event'] )['body'];
	$t->check( 'deliberate block template wins and can reuse the skm-events/content block', str_contains( $b, 'DELIBERATE-BLOCK-TEMPLATE' ) && str_contains( $b, 'skm-events-single__title' ) && $forms( $b ) === 1 && $chrome( $b, $block_theme ) );
	$t->check( 'other SKM pages unaffected by it', ! str_contains( $get( (string) $urls['venue'] )['body'], 'DELIBERATE-BLOCK-TEMPLATE' ) );
} finally {
	// --------------------------------------------------------------- cleanup
	switch_theme( $orig_theme );
	foreach ( $orig_wp ?? [] as $o => $v ) {
		update_option( $o, $v );
	}
	foreach ( $orig_opts as $o => $v ) {
		$v === null ? FieldStore::delete_option( $o ) : FieldStore::set_option( $o, $v );
	}
	if ( is_dir( $theme_dir ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $theme_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $theme_dir );
	}
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as [ $id, $tax ] ) {
		wp_delete_term( $id, $tax );
	}
	$get( home_url( '/' ) ); // let the server flush rewrite rules after the TEC toggle
}

// ---- logs: no theme-compat fallback, no PHP warnings/notices from the plugin
$t->section( 'Debug log' );
clearstatcache();
$new = is_file( $log ) && isset( $log_to ) ? (string) file_get_contents( $log, false, null, $log_from, max( 0, $log_to - $log_from ) ) : '';
$bad = array_filter( explode( "\n", $new ), static fn( string $l ): bool => (bool) preg_match( '/without header\.php|without footer\.php|Deprecated|skm-events/i', $l ) );
$t->check( 'stock themes: no "theme without header.php" / deprecated notice and no skm-events warning', $bad === [], implode( ' | ', array_slice( $bad, 0, 3 ) ) );
$t->check( 'throwaway theme removed', ! is_dir( $theme_dir ) );

// ---- Links: stored contact values that are not plain
$t->section( 'Links helpers' );
$t->check( 'tel(): an extension is not dialled as part of the number', Links::tel( '555-1234 ext. 12' ) === 'tel:5551234' && Links::tel( '+1 (555) 123-4567 x89' ) === 'tel:+15551234567' && Links::tel( '+ 65 6332 4388' ) === 'tel:+6563324388' && Links::tel( 'ask at desk' ) === '' );
$t->check( 'web(): a scheme-less host with a port is linked; other schemes are refused', Links::web( 'events.example.org:8443/calendar' ) === 'https://events.example.org:8443/calendar' && Links::web( 'www.example.org' ) === 'https://www.example.org'
	&& Links::web( 'javascript:alert(1)' ) === '' && Links::web( 'javascript:1' ) === '' && Links::web( 'mailto:a@example.org' ) === '' && Links::web( 'data:text/html,x' ) === '' && Links::web( 'tel:5551234' ) === '' );

$t->check( 'map(): a Google Maps search for the non-empty address parts; none without an address', Links::map( [ '300 Rue Quatá', '', "\u{00A0}São Paulo", 'Brazil' ] ) === 'https://www.google.com/maps/search/?api=1&query=300%20Rue%20Quat%C3%A1%2C%20S%C3%A3o%20Paulo%2C%20Brazil' && Links::map( [ '', '&nbsp;' ] ) === '' && Links::map( [] ) === '' );
$sp = (int) wp_insert_post( [ 'post_type' => 'skm_event_venue', 'post_status' => 'publish', 'post_title' => 'PT Insper' ] );
foreach ( [ 'address_1' => '300 Rue Quatá', 'city' => 'São Paulo', 'country' => 'Brazil' ] as $k => $v ) {
	FieldStore::set( $sp, $k, $v );
}
$vhtml = TemplateLoader::render( 'partials/venue.php', [ 'post_id' => $sp ] );
wp_delete_post( $sp, true );
$t->check( 'venue partial: a city without state or postal code leaves no trailing comma; the country is shown', str_contains( $vhtml, '>300 Rue Quatá, São Paulo, Brazil<span class="screen-reader-text">' ) && str_contains( $vhtml, 'query=300%20Rue%20Quat%C3%A1%2C%20S%C3%A3o%20Paulo%2C%20Brazil' ), $vhtml );

$t->done();
