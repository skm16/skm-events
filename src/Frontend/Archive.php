<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Renders the event archive, the event category/tag archives and the optional
 * events archive page with the plugin's calendar (Calendar::render), wrapped
 * for the active theme by Pages — classic or block, no theme code required.
 *
 * Override mechanism. The plugin renders these pages by DEFAULT, even when the
 * theme has a generic taxonomy.php, archive.php or index.php: those templates
 * list posts and know nothing about occurrences, views or the toolbar, so
 * treating them as an override silently removed the calendar. Only
 * SKM-specific templates opt out:
 *   - archive-skm_event.php (block theme: templates/archive-skm_event.html)
 *     for the event archive;
 *   - taxonomy-skm_event_category.php / taxonomy-skm_event_tag.php, or the
 *     per-term taxonomy-{taxonomy}-{slug}.php (and the .html equivalents)
 *     for the term archives;
 *   - {theme}/skm-events/content/archive.php or content/taxonomy.php to
 *     replace only the page body (TemplateLoader), keeping the plugin's
 *     wrapper; partials (skm-events/partials/*.php) likewise.
 * The events archive page always uses the plugin's archive body: choosing it
 * in the settings is the opt-in.
 *
 * Events archive page contract (setting events_archive_page): the page shows
 * its title, its own content as an introduction, and the full calendar —
 * unless its content already embeds [skm_events]/[client_events], which then
 * IS the calendar. Plugin "all events" links point to it (Links::archive_url())
 * and the event post-type archive redirects to it (302), except where that
 * would loop or break legacy URLs (see redirect_to_page()).
 */
final class Archive {

	public function hooks(): void {
		add_filter( 'template_include', [ $this, 'route' ] );
		add_action( 'template_redirect', [ $this, 'redirect_to_page' ] );
	}

	public function route( string $template ): string {
		switch ( Pages::current() ) {
			case 'archive':
				$names = [ 'archive-skm_event' ];
				break;
			case 'taxonomy':
				$term = get_queried_object();
				if ( ! $term instanceof \WP_Term ) {
					return $template;
				}
				$names = array_unique( [
					'taxonomy-' . $term->taxonomy . '-' . $term->slug,
					'taxonomy-' . $term->taxonomy . '-' . urldecode( $term->slug ),
					'taxonomy-' . $term->taxonomy,
				] );
				break;
			case 'archive-page':
				$names = [];
				break;
			default:
				return $template;
		}
		return Pages::theme_override( $template, $names ) ?? Pages::wrap( $template );
	}

	/**
	 * Redirect the event post-type archive to the events archive page, carrying
	 * the calendar's own skm_* parameters so a bookmarked month/filter survives.
	 *
	 * Temporary (302), not permanent: the page is a setting staff can change or
	 * clear at any time, and browsers and proxies keep a 301 indefinitely, so
	 * returning visitors would still be sent to a page that is no longer the
	 * calendar (or no longer exists).
	 *
	 * Not redirected:
	 *   - no published archive page is set;
	 *   - the page's URL is the archive URL (the page would redirect to itself);
	 *   - "Use The Events Calendar's URLs" is in effect: /events/ is a legacy
	 *     public URL that must keep serving the calendar itself;
	 *   - feeds and searches, which are not the calendar page.
	 */
	public function redirect_to_page(): void {
		if ( ! is_post_type_archive( 'skm_event' ) || is_feed() || is_search() ) {
			return;
		}
		if ( TecUrls::enabled() && ! TecUrls::tec_active() ) {
			return;
		}
		$page = Links::archive_page_id();
		if ( $page === 0 ) {
			return;
		}
		$target  = (string) get_permalink( $page );
		$archive = (string) get_post_type_archive_link( 'skm_event' );
		if ( $target === '' || untrailingslashit( $target ) === untrailingslashit( $archive ) ) {
			return;
		}

		$carry = [];
		foreach ( wp_unslash( $_GET ) as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only browse params, passed through to the same calendar
			if ( is_string( $key ) && str_starts_with( $key, 'skm_' ) ) {
				$carry[ $key ] = $value;
			}
		}
		if ( $carry !== [] ) {
			$target = add_query_arg( urlencode_deep( $carry ), $target );
		}
		wp_safe_redirect( $target, 302 );
		exit;
	}
}
