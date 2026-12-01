<?php
declare( strict_types = 1 );

namespace SkmEvents;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Minimal PSR-4 autoloader for the SkmEvents\ namespace.
 * Maps SkmEvents\Foo\Bar => src/Foo/Bar.php. No Composer required.
 */
final class Autoloader {

	public static function register(): void {
		spl_autoload_register( [ self::class, 'load' ] );
	}

	private static function load( string $class ): void {
		$prefix = 'SkmEvents\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$path     = SKM_EVENTS_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
}
