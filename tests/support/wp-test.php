<?php
/**
 * Shared bootstrap for WordPress-backed tests (run with `wp eval-file`).
 *
 * Tripwire: these tests create and delete posts, options and table rows, so
 * they refuse to run unless WordPress is connected to a DISPOSABLE database
 * whose name starts with skm_it or skm_events_it — never a real site's
 * database. Both the configured name and the live connection are checked.
 *
 * Usage, at the top of a test:
 *
 *     require __DIR__ . '/support/wp-test.php';
 *     $t = new SkmTest\Checks();
 *     $t->check( 'label', $condition );
 *     ...
 *     $t->done(); // prints a summary, exits non-zero on any failure
 */

namespace SkmTest;

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run via: wp eval-file <test>\n" );
	exit( 1 );
}

( static function (): void {
	global $wpdb;
	$pattern = '/^skm_(events_)?it[a-z0-9_]*$/';
	$live    = (string) $wpdb->get_var( 'SELECT DATABASE()' );
	if ( ! preg_match( $pattern, (string) DB_NAME ) || ! preg_match( $pattern, $live ) || $live !== DB_NAME ) {
		fwrite( STDERR, "Refusing to run: DB_NAME '" . DB_NAME . "' / connection '$live' is not a disposable skm_it* test database.\n" );
		exit( 1 );
	}
	if ( wp_using_ext_object_cache() ) {
		fwrite( STDERR, "Refusing to run: a persistent object cache is active; tests need an isolated cache.\n" );
		exit( 1 );
	}
} )();

final class Checks {

	private int $pass = 0;
	private int $fail = 0;

	public function section( string $title ): void {
		echo PHP_EOL . $title . PHP_EOL;
	}

	public function check( string $label, bool $ok, string $detail = '' ): void {
		printf( "  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( ! $ok && $detail !== '' ) ? ' — ' . $detail : '' );
		$ok ? $this->pass++ : $this->fail++;
	}

	public function done(): void {
		printf( "\n%d passed, %d failed\n", $this->pass, $this->fail );
		if ( $this->fail > 0 ) {
			exit( 1 );
		}
	}
}
