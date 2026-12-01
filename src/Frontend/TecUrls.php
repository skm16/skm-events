<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "Use The Events Calendar's URLs": serve SKM content at TEC's addresses
 * (/events/, /event/<slug>/, /venue/<slug>/, /organizer/<slug>/) and 301 TEC's
 * category/tag archives (/events/category|tag/<slug>/) to SKM's, so a migrated
 * site keeps its indexed links.
 *
 * Only while TEC is inactive: during a parallel run TEC still owns those URLs.
 * Rewrite rules are flushed on the next request after the setting is saved or
 * TEC is (de)activated, once post types are registered with the new slugs.
 */
final class TecUrls {

	public const TEC_SLUGS = [ 'event' => 'event', 'archive' => 'events', 'venue' => 'venue', 'organizer' => 'organizer' ];

	private const FLUSH_FLAG = 'skm_events_flush_rewrites';

	public function hooks(): void {
		// Priority 5: a theme filter at the default 10 can still override.
		add_filter( 'skm_events_rewrite_slug', [ $this, 'filter_slug' ], 5, 2 );
		add_action( 'template_redirect', [ $this, 'redirect_legacy' ], 1 );
		// The setting changes the post types' rewrite slugs: flush on the next
		// request, after they are re-registered with the new slugs.
		add_action( 'add_option_options_use_tec_urls', [ $this, 'flag_flush' ] );
		add_action( 'update_option_options_use_tec_urls', [ $this, 'flag_flush' ] );
		add_action( 'delete_option_options_use_tec_urls', [ $this, 'flag_flush' ] );
		add_action( 'activated_plugin', [ $this, 'flag_flush_on_tec' ] );
		add_action( 'deactivated_plugin', [ $this, 'flag_flush_on_tec' ] );
		add_action( 'init', [ $this, 'maybe_flush' ], 99 );
	}

	public static function slug_for( string $default, string $which, bool $enabled, bool $tecActive ): string {
		if ( ! $enabled || $tecActive ) {
			return $default;
		}
		return self::TEC_SLUGS[ $which ] ?? $default;
	}

	/** @param mixed $slug @param mixed $which */
	public function filter_slug( $slug, $which ): string {
		return self::slug_for( (string) $slug, (string) $which, self::enabled(), self::tec_active() );
	}

	/** Read the stored option directly: rewrite slugs are resolved early, at init. */
	public static function enabled(): bool {
		return (string) get_option( 'options_use_tec_urls', '0' ) === '1';
	}

	public static function tec_active(): bool {
		return class_exists( 'Tribe__Events__Main' );
	}

	/** SKM archive URL for a TEC category/tag archive path, or null (unknown terms stay 404s). */
	public static function legacy_target( string $path ): ?string {
		if ( ! preg_match( '#^/events/(category|tag)/([^/]+)/?$#', $path, $m ) ) {
			return null;
		}
		$taxonomy = $m[1] === 'category' ? 'skm_event_category' : 'skm_event_tag';
		$term     = get_term_by( 'slug', sanitize_title( $m[2] ), $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$link = get_term_link( $term );
		return is_wp_error( $link ) ? null : $link;
	}

	public function redirect_legacy(): void {
		if ( ! is_404() || ! self::enabled() || self::tec_active() ) {
			return;
		}
		$path = (string) wp_parse_url( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
		// Sites installed in a subdirectory: match relative to the home path.
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $home !== '' && strpos( $path, $home . '/' ) === 0 ) {
			$path = substr( $path, strlen( $home ) );
		}
		$target = self::legacy_target( $path );
		if ( $target !== null ) {
			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	public function flag_flush(): void {
		update_option( self::FLUSH_FLAG, 1, false );
	}

	/** @param mixed $plugin */
	public function flag_flush_on_tec( $plugin ): void {
		if ( strpos( (string) $plugin, 'the-events-calendar/' ) === 0 ) {
			update_option( self::FLUSH_FLAG, 1, false );
		}
	}

	public function maybe_flush(): void {
		if ( get_option( self::FLUSH_FLAG ) ) {
			delete_option( self::FLUSH_FLAG );
			flush_rewrite_rules( false );
		}
	}
}
