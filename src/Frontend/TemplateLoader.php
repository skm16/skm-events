<?php
declare( strict_types = 1 );

namespace SkmEvents\Frontend;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Locates and renders templates with a theme-override chain:
 *   1. {theme}/skm-events/{relative}
 *   2. {plugin}/templates/{relative}
 * Renders in an isolated scope so templates see only the $vars passed in.
 */
final class TemplateLoader {

	/** Locate a template path, preferring a theme override. */
	public static function locate( string $relative ): ?string {
		$theme = locate_template( [ 'skm-events/' . $relative ] );
		if ( $theme !== '' ) {
			return $theme;
		}
		$plugin = SKM_EVENTS_DIR . 'templates/' . $relative;
		return is_file( $plugin ) ? $plugin : null;
	}

	/** Render a template to string with $vars in scope. Returns '' if missing. */
	public static function render( string $relative, array $vars = [] ): string {
		$path = self::locate( $relative );
		if ( $path === null ) {
			return '';
		}
		// Isolate scope: a closure bound to no $this, only extracted vars.
		$render = static function () use ( $path, $vars ): void {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			extract( $vars, EXTR_SKIP );
			include $path;
		};
		ob_start();
		$render();
		return (string) ob_get_clean();
	}
}
