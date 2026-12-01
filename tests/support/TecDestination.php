<?php
/**
 * Test utility: point WordPress at a throwaway copy of this site's database for
 * the rest of the request. Every table with the site prefix is recreated; only
 * settings and accounts are copied, so content tables start EMPTY. Nothing
 * already migrated is visible, and nothing a test writes can reach the real
 * site. restore() switches back and drops the copy. Never loaded by the plugin.
 *
 * Both connections are moved: the swapped-in one, and the original, which
 * plugins that kept a reference to it still use.
 *
 * If a test dies hard before restore(), the real database is still untouched;
 * the leftover `skm_tec_dest_*` database can be dropped by hand.
 */

namespace SkmTest;

final class TecDestination {

	/** Tables whose rows are copied; all other prefixed tables are created empty. */
	private const COPY_ROWS = [ 'options', 'users', 'usermeta' ];

	public string $name = '';
	private \wpdb $original;
	private string $dbname = DB_NAME; // the original connection's, put back by restore()

	public static function isolate(): self {
		global $wpdb;
		$d           = new self();
		$d->original = $wpdb;
		$d->name     = 'skm_tec_dest_' . bin2hex( random_bytes( 4 ) );
		$wpdb->query( "CREATE DATABASE `{$d->name}`" );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
			$wpdb->query( "CREATE TABLE `{$d->name}`.`{$table}` LIKE `" . DB_NAME . "`.`{$table}`" );
		}
		foreach ( self::COPY_ROWS as $t ) {
			$wpdb->query( "INSERT INTO `{$d->name}`.`{$wpdb->prefix}{$t}` SELECT * FROM `" . DB_NAME . "`.`{$wpdb->prefix}{$t}`" );
		}
		$clone = new \wpdb( DB_USER, DB_PASSWORD, $d->name, DB_HOST );
		$clone->set_prefix( $wpdb->prefix );
		$clone->field_types = $wpdb->field_types; // set by wp_set_wpdb_vars() on the real one
		$GLOBALS['wpdb'] = $clone;
		// Code that kept its own reference to the original connection still writes
		// through it (SiteGround Security's activity log does, on every post save):
		// point that connection at the clone too, and its dbname with it: a reconnect
		// (check_connection() -> db_connect() -> select( dbname )) would otherwise
		// send it back to the real database.
		$d->dbname           = (string) $d->original->dbname;
		$d->original->dbname = $d->name;
		$d->original->select( $d->name );
		wp_cache_flush();
		// Tripwire: never let a test write on until both connections are proven to
		// be on the clone, not the real database, and would reconnect to it.
		foreach ( [ 'swapped-in' => $GLOBALS['wpdb'], 'original' => $d->original ] as $which => $db ) {
			$actual = (string) $db->get_var( 'SELECT DATABASE()' );
			if ( $actual !== $d->name || (string) $db->dbname !== $d->name ) {
				$d->restore();
				throw new \RuntimeException( "TecDestination: expected the $which connection to be on {$d->name}, but it is on '{$actual}' (reconnects to '{$db->dbname}')." );
			}
		}
		return $d;
	}

	public function restore(): void {
		$this->original->dbname = $this->dbname;
		$this->original->select( $this->dbname );
		$GLOBALS['wpdb'] = $this->original;
		wp_cache_flush();
		$this->original->query( "DROP DATABASE IF EXISTS `{$this->name}`" );
	}
}
