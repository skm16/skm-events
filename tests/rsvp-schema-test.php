<?php
/**
 * RSVP table upgrade, version 1 -> 2 (F06 schema contract, section 8 install
 * check): seeded version-1 rows survive unchanged, the unique key widens to
 * (event_id, occurrence_key, email), the version is recorded only after the
 * schema is verified, a failed upgrade stays unrecorded (and is shown to
 * staff) until a later load succeeds, and re-running is a no-op.
 *
 * Moves the site's real RSVP table aside for the duration and puts it back.
 *
 *   SKM_IT_DB=skm_it_x wp eval-file wp-content/plugins/skm-events/tests/rsvp-schema-test.php
 */

require __DIR__ . '/rsvp-fixtures.php';

use SkmEvents\Rsvp\RsvpTable;

$t = new SkmTest\Checks();
global $wpdb;

$table  = RsvpTable::table_name();
$backup = $table . '_schema_bak';
$option = 'skm_events_rsvp_db_version';
$saved  = get_option( $option );
$limits = RsvpTable::limits_table_name();
$cur    = RsvpTable::DB_VERSION;
$has_limits = static fn(): bool => (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $limits ) ) );

/** Version 1's exact table (RsvpTable::install() in 1.8.0). */
$create_v1 = static function () use ( $wpdb, $table ): void {
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	$wpdb->query( "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		event_id bigint(20) unsigned NOT NULL,
		occurrence_key varchar(64) NOT NULL DEFAULT '',
		full_name varchar(200) NOT NULL DEFAULT '',
		email varchar(200) NOT NULL DEFAULT '',
		status varchar(20) NOT NULL DEFAULT 'confirmed',
		fields longtext NULL,
		wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
		source varchar(20) NOT NULL DEFAULT 'site',
		legacy_tec_id bigint(20) unsigned NOT NULL DEFAULT 0,
		created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
		PRIMARY KEY  (id),
		UNIQUE KEY event_email (event_id,email),
		KEY event_status (event_id,status),
		KEY legacy_tec_id (legacy_tec_id),
		KEY email (email)
	) " . $wpdb->get_charset_collate() );
	$rows = [
		[ 101, 'Ann Imported', 'ann@example.com', 'confirmed', '[]', 'tec-import', 9001, '2025-03-01 10:00:00' ],
		[ 101, 'Ben Imported', 'ben@example.com', 'confirmed', '{"affiliation":"X"}', 'tec-import', 9002, '2025-03-02 11:00:00' ],
		[ 101, 'Cy Canceled', 'cy@example.com', 'cancelled', '[]', 'site', 0, '2025-04-01 09:00:00' ],
		[ 202, 'Ann Imported', 'ann@example.com', 'confirmed', '[]', 'site', 0, '2025-05-05 05:05:05' ],
		[ 202, 'Dee Waitlist', 'dee@example.com', 'waitlist', '[]', 'site', 0, '2025-05-06 06:06:06' ],
	];
	foreach ( $rows as [ $event, $name, $email, $status, $fields, $source, $legacy, $created ] ) {
		$wpdb->insert( $table, [ 'event_id' => $event, 'full_name' => $name, 'email' => $email, 'status' => $status, 'fields' => $fields, 'source' => $source, 'legacy_tec_id' => $legacy, 'created_at' => $created ] );
	}
	update_option( 'skm_events_rsvp_db_version', 1 );
};

/** A fingerprint of every version-1 column of every row. */
$fingerprint = static function () use ( $wpdb, $table ): string {
	return md5( serialize( $wpdb->get_results( "SELECT id, event_id, occurrence_key, full_name, email, status, fields, wp_user_id, source, legacy_tec_id, created_at FROM {$table} ORDER BY id", ARRAY_A ) ) );
};
$create_sql = static fn(): string => (string) $wpdb->get_row( "SHOW CREATE TABLE {$table}", ARRAY_N )[1];

$wpdb->query( "DROP TABLE IF EXISTS {$backup}" );
$wpdb->query( "RENAME TABLE {$table} TO {$backup}" );

try {
	$t->section( 'Upgrade a seeded version-1 table' );
	$create_v1();
	$wpdb->query( "DROP TABLE IF EXISTS {$limits}" ); // 1.8.0 had no limits table
	$before = $fingerprint();
	$count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	$t->check( 'version-1 fixture: 5 rows, old unique key, version 1', $count === 5 && strpos( $create_sql(), 'UNIQUE KEY `event_email`' ) !== false && (int) get_option( $option ) === 1 );

	RsvpTable::maybe_install();
	$sql = $create_sql();
	$t->check( "version {$cur} recorded", (int) get_option( $option ) === $cur );
	$t->check( 'the abuse-limit table was created (version 3)', $has_limits() );
	$t->check( 'schema verifies', RsvpTable::verify() === '' );
	$t->check( 'unique key is (event_id, occurrence_key, email)', strpos( $sql, 'UNIQUE KEY `event_occ_email` (`event_id`,`occurrence_key`,`email`)' ) !== false );
	$t->check( 'old unique key (event_id, email) dropped', strpos( $sql, '`event_email`' ) === false );
	$t->check( 'new columns mail_status and updated_at exist', strpos( $sql, '`mail_status`' ) !== false && strpos( $sql, '`updated_at`' ) !== false );
	$t->check( 'no row lost or duplicated', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) === 5 );
	$t->check( 'every existing value unchanged (ids, statuses, provenance, dates)', $fingerprint() === $before );
	$t->check( 'existing rows stay whole-event; new columns empty', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE occurrence_key = '' AND mail_status = '' AND updated_at IS NULL" ) === 5 );
	$ok = $wpdb->insert( $table, [ 'event_id' => 101, 'occurrence_key' => '101:2030-01-01', 'email' => 'ann@example.com', 'full_name' => 'Ann', 'created_at' => current_time( 'mysql' ) ] );
	$t->check( 'the same person can now hold a per-date row too', (bool) $ok );
	$wpdb->delete( $table, [ 'occurrence_key' => '101:2030-01-01' ] );

	$t->section( 'Re-running is a no-op' );
	$q0 = $wpdb->num_queries;
	RsvpTable::maybe_install();
	$t->check( 'maybe_install() at the current version runs no query', $wpdb->num_queries === $q0 );
	$sql     = $create_sql();
	$writes  = [];
	$watch   = static function ( $q ) use ( &$writes ) {
		if ( preg_match( '/^\s*(ALTER|CREATE|DROP|INSERT|UPDATE|DELETE)\b/i', (string) $q ) ) {
			$writes[] = $q;
		}
		return $q;
	};
	add_filter( 'query', $watch );
	$again = RsvpTable::install();
	remove_filter( 'query', $watch );
	$t->check( 'install() again verifies and issues no schema or data write', $again === '' && $writes === [], implode( ' | ', $writes ) );
	$t->check( 'table definition and rows identical after the re-run', $create_sql() === $sql && $fingerprint() === $before );

	$t->section( 'A failed upgrade is not recorded, is shown to staff, and is retried' );
	$create_v1();
	$before = $fingerprint();
	$block  = static fn( $q ) => preg_match( '/DROP INDEX event_email/i', (string) $q ) ? 'SELECT * FROM skm_injected_failure_no_such_table' : $q;
	add_filter( 'query', $block );
	remove_all_actions( 'admin_notices' );
	RsvpTable::maybe_install();
	remove_filter( 'query', $block );
	$t->check( 'version stays 1 when the old key could not be dropped', (int) get_option( $option ) === 1 );
	$t->check( 'verify() names the problem', strpos( RsvpTable::verify(), 'event_email' ) !== false );
	$t->check( 'rows untouched by the failed attempt', $fingerprint() === $before );
	wp_set_current_user( 1 );
	ob_start();
	do_action( 'admin_notices' );
	$notice = (string) ob_get_clean();
	$t->check( 'staff see an admin notice explaining it', strpos( $notice, 'notice-error' ) !== false && strpos( $notice, 'event_email' ) !== false );
	wp_set_current_user( 0 );
	RsvpTable::maybe_install(); // the next page load
	$t->check( "the next load completes it and records version {$cur}", (int) get_option( $option ) === $cur && RsvpTable::verify() === '' && $fingerprint() === $before );

	$t->section( 'Upgrade a version-2 table (no limits table yet)' );
	$wpdb->query( "DROP TABLE IF EXISTS {$limits}" );
	update_option( $option, 2 );
	$t->check( 'verify() names the missing limits table', strpos( RsvpTable::verify(), $limits ) !== false );
	RsvpTable::maybe_install();
	$t->check( "version {$cur} recorded, the limits table exists, registrations untouched", (int) get_option( $option ) === $cur && $has_limits() && RsvpTable::verify() === '' && $fingerprint() === $before );

	$wpdb->query( "DROP TABLE {$table}" );
	update_option( $option, 1 );
	$block = static fn( $q ) => preg_match( '/^\s*CREATE TABLE/i', (string) $q ) ? 'SELECT * FROM skm_injected_failure_no_such_table' : $q;
	add_filter( 'query', $block );
	RsvpTable::maybe_install();
	remove_filter( 'query', $block );
	$t->check( 'table creation failure: version not recorded', (int) get_option( $option ) === 1 && strpos( RsvpTable::verify(), 'missing' ) !== false );
	RsvpTable::maybe_install();
	$t->check( 'next load creates and verifies it', (int) get_option( $option ) === $cur && RsvpTable::verify() === '' );
} finally {
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	$wpdb->query( "RENAME TABLE {$backup} TO {$table}" );
	update_option( $option, $saved );
	RsvpTable::install(); // idempotent: also recreates the limits table dropped above
}
$t->check( 'site table restored and current', RsvpTable::verify() === '' );

$t->done();
