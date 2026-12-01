<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Schema for the RSVP store.
 *
 * Deliberately a custom table rather than a CPT + postmeta (which is how The
 * Events Calendar stored attendees). Two reasons, both learned from the data
 * this replaces:
 *
 * 1. Capacity. TEC counted attendees across a postmeta join and oversold real
 *    events (capacity 65 -> 67 attendees, 105 -> 106). One
 *    table lets a seat be taken by a single capacity-bounded statement, and
 *    RsvpRepository serializes every seat-taking path per registration scope.
 * 2. Duplicates. UNIQUE(event_id, occurrence_key, email) makes a double
 *    registration for the same scope impossible at the storage layer.
 *
 * Per-event answers (Affiliation, Dietary restrictions, ...) vary per event and
 * are stored as one JSON blob in `fields` rather than as columns, because the
 * field set is editor-defined and changes between events.
 *
 * Version 2 (per-date registration, F06): the unique key widens from
 * (event_id, email) to (event_id, occurrence_key, email) so one person can hold
 * a place on several dates of a recurring event; `mail_status` records whether
 * the confirmation email went out; `updated_at` stamps cancellations and
 * re-registrations. Existing rows keep occurrence_key '' (whole event).
 *
 * Version 3 adds a second, small table: the form's abuse limits (submissions
 * per client, confirmation emails per address). Each use of an allowance is
 * one row under a hashed bucket name, counted and added under a per-bucket
 * MySQL named lock (RsvpRepository::reserve()), so simultaneous requests can
 * never all see the same remaining allowance — transients could not promise
 * that (read-then-write, and possibly held in a persistent object cache).
 * Rows older than the longest window (a day) are deleted as the table is used.
 */
final class RsvpTable {

	/** Bump when the schema changes. */
	public const DB_VERSION = 3;

	/** The unique key every registration path relies on. */
	public const UNIQUE_KEY = 'event_occ_email';

	private const OPTION = 'skm_events_rsvp_db_version';

	/** Version 1's unique key. dbDelta never drops an index, so install() does. */
	private const LEGACY_UNIQUE_KEY = 'event_email';

	/** Every column the current code reads or writes. */
	private const COLUMNS = [ 'id', 'event_id', 'occurrence_key', 'full_name', 'email', 'status', 'fields', 'wp_user_id', 'source', 'legacy_tec_id', 'created_at', 'mail_status', 'updated_at' ];

	/** Why the last upgrade attempt in this request failed, for the admin notice. */
	private static string $problem = '';

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'skm_event_rsvps';
	}

	/** The abuse-limit table (version 3). */
	public static function limits_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'skm_event_rsvp_limits';
	}

	/**
	 * Create or upgrade the table. Runs on every load until the schema is
	 * VERIFIED current: the version is recorded only after SHOW COLUMNS / SHOW
	 * INDEX confirm every column and the unique key exist. A failed upgrade is
	 * logged, shown to staff, and simply retried on the next load — it never
	 * records a version the table does not have.
	 */
	public static function maybe_install(): void {
		if ( (int) get_option( self::OPTION, 0 ) === self::DB_VERSION ) {
			return;
		}
		$problem = self::install();
		if ( $problem === '' ) {
			// Autoloaded: this option is read on every request.
			update_option( self::OPTION, self::DB_VERSION, true );
			return;
		}
		self::$problem = $problem;
		error_log( 'SKM Events: the registrations table was not upgraded to version ' . self::DB_VERSION . ' (will retry): ' . $problem );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	/**
	 * Bring the table to the current schema. Idempotent: on a current table
	 * every step is a no-op. Never deletes or rewrites rows.
	 *
	 * @return string '' when the schema verified, else what is wrong.
	 */
	public static function install(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		// NOTE: dbDelta is whitespace- and format-sensitive — two spaces after
		// PRIMARY KEY, one field per line, lowercase types. On an existing table
		// it adds the missing columns and the new unique key.
		$sql = "CREATE TABLE {$table} (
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
			mail_status varchar(20) NOT NULL DEFAULT '',
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_occ_email (event_id,occurrence_key,email),
			KEY event_status (event_id,status),
			KEY legacy_tec_id (legacy_tec_id),
			KEY email (email)
		) {$collate};";

		dbDelta( $sql );

		// One row per use of an allowance; bucket is "{kind}:{keyed hash}".
		$limits = self::limits_table_name();
		dbDelta( "CREATE TABLE {$limits} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			bucket varchar(64) NOT NULL DEFAULT '',
			hit_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY bucket_hit (bucket,hit_at),
			KEY hit_at (hit_at)
		) {$collate};" );

		// Version 1's UNIQUE(event_id,email) would refuse a second date for the
		// same person. It is dropped only once the wider key exists, so the
		// table is never without a uniqueness guarantee. Existing rows already
		// satisfy the wider key (it is implied by the old one), so adding it
		// cannot fail on legacy data or touch any row.
		$indexes = self::indexes();
		if ( isset( $indexes[ self::LEGACY_UNIQUE_KEY ], $indexes[ self::UNIQUE_KEY ] ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX " . self::LEGACY_UNIQUE_KEY );
		}

		return self::verify();
	}

	/**
	 * Check the live table against what the code needs.
	 *
	 * @return string '' when it matches, else a description of the gap.
	 */
	public static function verify(): string {
		global $wpdb;
		$table   = self::table_name();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		if ( ! $columns ) {
			return 'table ' . $table . ' is missing or unreadable' . ( $wpdb->last_error !== '' ? ' (' . $wpdb->last_error . ')' : '' );
		}
		$missing = array_diff( self::COLUMNS, $columns );
		if ( $missing ) {
			return 'missing column(s): ' . implode( ', ', $missing );
		}
		$indexes = self::indexes();
		if ( ( $indexes[ self::UNIQUE_KEY ] ?? null ) !== [ 'unique' => true, 'columns' => [ 'event_id', 'occurrence_key', 'email' ] ] ) {
			return 'unique key ' . self::UNIQUE_KEY . ' (event_id, occurrence_key, email) is missing or different';
		}
		if ( isset( $indexes[ self::LEGACY_UNIQUE_KEY ] ) ) {
			return 'old unique key ' . self::LEGACY_UNIQUE_KEY . ' (event_id, email) could not be removed';
		}
		$limits  = self::limits_table_name();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$limits}" );
		if ( array_diff( [ 'id', 'bucket', 'hit_at' ], (array) $columns ) ) {
			return 'table ' . $limits . ' is missing or incomplete' . ( $wpdb->last_error !== '' ? ' (' . $wpdb->last_error . ')' : '' );
		}
		if ( ( self::indexes( $limits )['bucket_hit']['columns'] ?? null ) !== [ 'bucket', 'hit_at' ] ) {
			return 'index bucket_hit (bucket, hit_at) on ' . $limits . ' is missing';
		}
		return '';
	}

	/** Staff notice while an upgrade is outstanding. */
	public static function notice(): void {
		if ( self::$problem === '' || ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>'
			. esc_html(
				sprintf(
					/* translators: %s: technical reason */
					__( 'SKM Events could not finish upgrading its registrations table: %s. New registrations may be refused until this is fixed. The upgrade is retried automatically on every page load; check that the database user may ALTER tables.', 'skm-events' ),
					self::$problem
				)
			)
			. '</p></div>';
	}

	/** True when the table exists — the admin screen and import tool check it. */
	public static function exists(): bool {
		global $wpdb;
		$table = self::table_name();
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
	}

	/** @return array<string,array{unique:bool,columns:list<string>}> */
	private static function indexes( string $table = '' ): array {
		global $wpdb;
		$out = [];
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . ( $table !== '' ? $table : self::table_name() ) ) as $row ) {
			$name = (string) $row->Key_name;
			$out[ $name ]['unique'] = ( (int) $row->Non_unique ) === 0;
			$out[ $name ]['columns'][ (int) $row->Seq_in_index - 1 ] = (string) $row->Column_name;
		}
		foreach ( $out as &$index ) {
			ksort( $index['columns'] );
			$index['columns'] = array_values( $index['columns'] );
		}
		return $out;
	}
}
