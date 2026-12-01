<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Renders single event, series, venue and organizer pages with the plugin's
 * own content (templates/content/single-*.php), wrapped for the active theme
 * by Pages — classic or block, no theme code required.
 *
 * Customising, in order of precedence:
 *   1. A deliberate theme template for the post type, as in WordPress's own
 *      hierarchy: single-{post_type}-{slug}.php or single-{post_type}.php
 *      (e.g. single-skm_event.php), or the block-theme equivalent
 *      templates/single-skm_event.html. It replaces the whole page.
 *   2. {theme}/skm-events/content/single-event.php (… -series, -venue,
 *      -organizer) replaces just the page body; partials such as
 *      skm-events/partials/venue.php can be overridden the same way.
 * A generic single.php / singular.php / index.php is NOT an override: it
 * knows nothing about dates, venues or registration.
 */
final class SingleTemplate {

	public function hooks(): void {
		add_filter( 'template_include', [ $this, 'route' ] );
	}

	public function route( string $template ): string {
		$post = get_queried_object();
		if ( ! str_starts_with( Pages::current(), 'single-' ) || ! $post instanceof \WP_Post ) {
			return $template;
		}
		$names = array_unique( [
			'single-' . $post->post_type . '-' . $post->post_name,
			'single-' . $post->post_type . '-' . urldecode( $post->post_name ),
			'single-' . $post->post_type,
		] );
		return Pages::theme_override( $template, $names ) ?? Pages::wrap( $template );
	}
}
