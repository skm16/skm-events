<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The plugin's one stylesheet and one script. Neither depends on the theme or
 * on a CSS framework.
 *
 * When they load:
 *  - On wp_enqueue_scripts (inside wp_head) for every SKM page (Pages::current())
 *    and for a singular post whose content embeds [skm_events]/[client_events]
 *    — so the stylesheet is in <head> before anything renders. The script is
 *    only for pages with a calendar; event/series/venue/organizer pages need
 *    the stylesheet alone.
 *  - Calendar::render() also calls enqueue() itself, which covers every other
 *    place a calendar can appear: a shortcode in a widget, a synced pattern,
 *    a template part. In a classic theme those render AFTER wp_head, so
 *    WordPress prints the stylesheet late, with the footer scripts
 *    (print_late_styles); the script is a footer script either way. In a block
 *    theme the whole template renders before wp_head, so they land in <head>.
 */
final class Assets {

	/** Content routes that show the calendar (and so need the script). */
	private const CALENDAR_ROUTES = [ 'archive', 'taxonomy', 'archive-page' ];

	public function hooks(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'register' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue' ], 99 );
	}

	public function register(): void {
		if ( wp_style_is( 'skm-events', 'registered' ) ) {
			return; // a calendar rendered before wp_head (block theme) registered them already
		}
		wp_register_style( 'skm-events', SKM_EVENTS_URL . 'assets/css/skm-events.css', [], SKM_EVENTS_VERSION );
		wp_register_script( 'skm-events', SKM_EVENTS_URL . 'assets/js/skm-events.js', [], SKM_EVENTS_VERSION, true );
	}

	/**
	 * Enqueue the calendar's stylesheet and script now. Safe to call while a
	 * page is already rendering (a shortcode in content, a block): see the
	 * class docblock for where each then prints.
	 */
	public static function enqueue(): void {
		( new self() )->register();
		wp_enqueue_style( 'skm-events' );
		wp_enqueue_script( 'skm-events' );
	}

	public function maybe_enqueue(): void {
		$route = Pages::current();
		if ( in_array( $route, self::CALENDAR_ROUTES, true ) || self::embeds_calendar() ) {
			self::enqueue();
		} elseif ( $route !== '' ) {
			wp_enqueue_style( 'skm-events' );
		}
	}

	/** Whether the queried post's content embeds the calendar shortcode. */
	private static function embeds_calendar(): bool {
		$post = is_singular() ? get_queried_object() : null;
		if ( ! $post instanceof \WP_Post || ! str_contains( $post->post_content, '_events' ) ) {
			return false;
		}
		return has_shortcode( $post->post_content, 'skm_events' ) || has_shortcode( $post->post_content, 'client_events' );
	}
}
