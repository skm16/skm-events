<?php
declare( strict_types = 1 );

namespace SkmEvents\Acf;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registers the four event-related CPTs natively.
 * register() is idempotent and is also called from Activation before flush.
 */
final class PostTypes {

	public function hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
	}

	public function register(): void {
		// Works in both the block editor and the Classic Editor: the event details
		// are edited in the plugin's own meta boxes (Admin\EventEditor), which both
		// editors display. show_in_rest is required for the block editor. The
		// plugin's public read API is the separate, normalized `skm-events/v1`
		// namespace; core /wp/v2 routes for these post types are WordPress's own.
		register_post_type( 'skm_event', [
			'label'         => __( 'Events', 'skm-events' ),
			'labels'        => [
				'singular_name' => __( 'Event', 'skm-events' ),
				'add_new_item'  => __( 'Add New Event', 'skm-events' ),
				'edit_item'     => __( 'Edit Event', 'skm-events' ),
			],
			'public'        => true,
			'has_archive'   => self::slug( 'archive', 'program-events' ),
			'rewrite'       => [ 'slug' => self::slug( 'event', 'program-events' ), 'with_front' => false ],
			'supports'      => [ 'title', 'editor', 'thumbnail', 'excerpt', 'author' ],
			'menu_icon'     => 'dashicons-calendar-alt',
			'menu_position' => 26,
			'show_in_rest'  => true,
		] );

		register_post_type( 'skm_event_venue', [
			'label'        => __( 'Venues', 'skm-events' ),
			'labels'       => [ 'singular_name' => __( 'Venue', 'skm-events' ) ],
			'public'       => true,
			'has_archive'  => false,
			'rewrite'      => [ 'slug' => self::slug( 'venue', 'event-venues' ), 'with_front' => false ],
			'supports'     => [ 'title', 'editor', 'thumbnail' ],
			'show_in_menu' => 'edit.php?post_type=skm_event',
			'show_in_rest' => true,
		] );

		register_post_type( 'skm_event_organizer', [
			'label'        => __( 'Organizers', 'skm-events' ),
			'labels'       => [ 'singular_name' => __( 'Organizer', 'skm-events' ) ],
			'public'       => true,
			'has_archive'  => false,
			'rewrite'      => [ 'slug' => self::slug( 'organizer', 'event-organizers' ), 'with_front' => false ],
			'supports'     => [ 'title', 'editor', 'thumbnail' ],
			'show_in_menu' => 'edit.php?post_type=skm_event',
			'show_in_rest' => true,
		] );

		register_post_type( 'skm_event_series', [
			'label'        => __( 'Series', 'skm-events' ),
			'labels'       => [ 'singular_name' => __( 'Series', 'skm-events' ) ],
			'public'       => true,
			'has_archive'  => true,
			'rewrite'      => [ 'slug' => self::slug( 'series', 'event-series' ), 'with_front' => false ],
			'supports'     => [ 'title', 'editor', 'thumbnail' ],
			'show_in_menu' => 'edit.php?post_type=skm_event',
			'show_in_rest' => true,
		] );
	}

	/**
	 * Resolve a URL slug, letting a site override the plugin default.
	 *
	 * Sites migrating from another events plugin usually need to keep the URLs
	 * that plugin served, so the defaults are not safe to hardcode. A site leaving The Events
	 * Calendar, for example, can keep its `event`/`events`/`venue`/`organizer`
	 * slugs and every URL already indexed under them.
	 *
	 * Filter: skm_events_rewrite_slug ( string $slug, string $which )
	 * $which is one of: event, archive, venue, organizer, series.
	 *
	 * Changing a slug requires a permalink flush to take effect.
	 */
	private static function slug( string $which, string $default ): string {
		$slug = (string) apply_filters( 'skm_events_rewrite_slug', $default, $which );
		$slug = trim( $slug, '/ ' );
		// An empty or malformed override would unregister the URL entirely, so
		// fall back rather than register a post type with no reachable archive.
		return $slug !== '' ? $slug : $default;
	}
}
