<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use DateTimeImmutable;
use SkmEvents\Support\Helpers;

/**
 * The single read/write entry point for RSVPs.
 *
 * Everything that touches the RSVP table goes through here so the capacity and
 * uniqueness rules live in exactly one place.
 *
 * Outcomes are explicit: a registration is SAVED only when this class saw the
 * row written. A uniqueness conflict is recognised from the database error
 * (MySQL 1062) confirmed by a lookup — never inferred from a bare failure — and
 * a failed read is a storage error, never "0 attendees" or "not registered".
 *
 * Concurrency. Every path that can take a seat — a new registration and the
 * restore of a canceled one — runs under a MySQL named lock per registration
 * scope (event_id, occurrence_key), so two requests for the last seat are
 * decided one after the other. The capacity-bounded single statement stays
 * inside as a second guard. tests/rsvp-concurrency-test.php races real separate
 * processes for the last seat on MySQL 8.0 / InnoDB / REPEATABLE-READ. Without
 * the lock, overlapping INSERT ... SELECT statements did not oversell, but all
 * but one failed with deadlock 1213 — failures 1.8 showed visitors as success.
 * Statements for DIFFERENT dates of one event can still meet in InnoDB's gap
 * locks; a deadlock or lock-wait timeout is retried once (InnoDB rolled the
 * statement back) and otherwise reported as a storage error, never success.
 */
final class RsvpRepository {

	public const STATUS_CONFIRMED = 'confirmed';
	public const STATUS_WAITLIST  = 'waitlist';
	public const STATUS_CANCELLED = 'cancelled';

	/** Registration outcomes. */
	public const SAVED         = 'saved';
	public const DUPLICATE     = 'duplicate';
	public const CLOSED        = 'closed';
	public const FULL          = 'full';
	public const INVALID       = 'invalid';
	public const STORAGE_ERROR = 'storage_error';

	/** Values of the mail_status column. '' = not recorded (older rows, imports). */
	public const MAIL_SENT      = 'sent';
	public const MAIL_FAILED    = 'failed';
	public const MAIL_DISABLED  = 'disabled';
	/** Not sent: the address already had its confirmations for the day (RsvpForm). */
	public const MAIL_THROTTLED = 'throttled';
	/** Not sent: the daily limit could not be checked (lock or database error), so no mail was risked. */
	public const MAIL_UNCHECKED = 'unchecked';

	/** Seconds a registration waits for its scope's lock before giving up ("busy"). */
	private const LOCK_WAIT = 5;

	private const ER_DUP_ENTRY       = 1062;
	private const ER_LOCK_WAIT       = 1205;
	private const ER_LOCK_DEADLOCK   = 1213;

	private RsvpEligibility $eligibility;

	public function __construct( ?RsvpEligibility $eligibility = null ) {
		$this->eligibility = $eligibility ?? new RsvpEligibility();
	}

	/** Configured capacity (per event, or per date in per-date scope), 0 = unlimited. */
	public function capacity( int $event_id ): int {
		return max( 0, (int) Helpers::get_field( 'rsvp_capacity', $event_id, 0 ) );
	}

	/**
	 * Confirmed registrations in one scope, or null when the read failed.
	 * Canceled rows are excluded so a cancellation frees its seat; waitlisted
	 * rows never held one.
	 */
	public function count_confirmed( int $event_id, string $occurrence_key = '' ): ?int {
		global $wpdb;
		$n = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . RsvpTable::table_name() . ' WHERE event_id = %d AND occurrence_key = %s AND status = %s',
			$event_id,
			$occurrence_key,
			self::STATUS_CONFIRMED
		) );
		return ( $n === null ) ? null : (int) $n;
	}

	/**
	 * Confirmed and total rows per occurrence_key for an event ('' = whole
	 * event), or null when the read failed.
	 *
	 * @return array<string,array{confirmed:int,total:int}>|null
	 */
	public function counts_by_scope( int $event_id ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT occurrence_key, SUM(status = %s) AS confirmed, COUNT(*) AS total FROM ' . RsvpTable::table_name() . ' WHERE event_id = %d GROUP BY occurrence_key ORDER BY occurrence_key',
			self::STATUS_CONFIRMED,
			$event_id
		) );
		if ( $rows === null || $wpdb->last_error !== '' ) {
			return null;
		}
		$out = [];
		foreach ( $rows as $r ) {
			$out[ (string) $r->occurrence_key ] = [ 'confirmed' => (int) $r->confirmed, 'total' => (int) $r->total ];
		}
		return $out;
	}

	/**
	 * The row for one person in one scope, or null when there is none.
	 *
	 * @throws \RuntimeException when the read failed — callers must not read a
	 *                           failure as "not registered".
	 */
	public function find( int $event_id, string $occurrence_key, string $email ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . RsvpTable::table_name() . ' WHERE event_id = %d AND occurrence_key = %s AND email = %s',
			$event_id,
			$occurrence_key,
			strtolower( trim( $email ) )
		) );
		if ( $row === null && $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'RSVP lookup failed: ' . $wpdb->last_error );
		}
		return $row ?: null;
	}

	/**
	 * One row by id, or null.
	 *
	 * @throws \RuntimeException when the read failed.
	 */
	public function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . RsvpTable::table_name() . ' WHERE id = %d', $id ) );
		if ( $row === null && $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'RSVP lookup failed: ' . $wpdb->last_error );
		}
		return $row ?: null;
	}

	/**
	 * A public registration. Re-checks eligibility (RsvpEligibility) whatever
	 * page the visitor saw, resolves the chosen date server-side, then takes a
	 * seat under the scope's lock:
	 *
	 *   no row for (event, date, email)   capacity-bounded insert
	 *   an active row                     DUPLICATE: nothing written (FULL when
	 *                                     the scope is full, as for anyone else)
	 *   a canceled row                    capacity-bounded restore of THAT row
	 *                                     (same id and created_at; name and
	 *                                     answers updated; updated_at set)
	 *
	 * Never sends mail or fires hooks — the caller does that after SAVED.
	 *
	 * @param string               $date   'Y-m-d' of the chosen date (per-date scope only).
	 * @param array<string,string> $fields Per-event answers, already sanitized.
	 * @return array{result:string, id?:int, restored?:bool, occurrence_key:string, session:?array, reason?:string}
	 */
	public function register( int $event_id, string $date, string $full_name, string $email, array $fields = [], ?DateTimeImmutable $now = null ): array {
		$email     = strtolower( trim( $email ) );
		$full_name = trim( $full_name );
		$base      = [ 'occurrence_key' => '', 'session' => null ];
		if ( $full_name === '' || mb_strlen( $full_name ) > 200 || strlen( $email ) > 200 || ! is_email( $email ) ) {
			return [ 'result' => self::INVALID, 'reason' => 'fields' ] + $base;
		}

		$check = $this->eligibility->check( $event_id, $date, $now );
		if ( $check['state'] === RsvpEligibility::UNKNOWN_SESSION ) {
			return [ 'result' => self::INVALID, 'reason' => 'session' ] + $base;
		}
		if ( $check['state'] !== RsvpEligibility::OPEN ) {
			return [ 'result' => self::CLOSED, 'reason' => $check['state'] ] + $base;
		}

		$key  = $check['session'] !== null ? $check['session']['key'] : '';
		$cap  = $this->capacity( $event_id );
		$json = (string) wp_json_encode( $fields );

		$out = $this->quietly( fn() => $this->locked( $event_id, $key, function () use ( $event_id, $key, $full_name, $email, $json, $cap ): array {
			$row = $this->find( $event_id, $key, $email );
			if ( $row !== null && $row->status !== self::STATUS_CANCELLED ) {
				// A full scope answers FULL whether or not this address holds a
				// place. Answering DUPLICATE ("thank you") here while a stranger
				// gets "full" would tell anyone who posts an address whether it
				// is registered, with nothing written.
				if ( $cap > 0 ) {
					$n = $this->count_confirmed( $event_id, $key );
					if ( $n === null ) {
						return [ 'result' => self::STORAGE_ERROR ];
					}
					if ( $n >= $cap ) {
						return [ 'result' => self::FULL ];
					}
				}
				return [ 'result' => self::DUPLICATE, 'id' => (int) $row->id ];
			}
			if ( $row !== null ) {
				return $this->restore( (int) $row->id, $event_id, $key, $full_name, $json, $cap );
			}
			return $this->insert( $event_id, $key, $full_name, $email, $json, $cap );
		} ) );

		return $out + [ 'occurrence_key' => $key, 'session' => $check['session'] ];
	}

	/**
	 * TRUSTED historical import — tools/import-tec-rsvps.php only; nothing that
	 * handles a request may call this. Records what already happened at the
	 * source: no publication, window or capacity check (two of the three events
	 * migrated from The Events Calendar were oversold at source, 65 -> 67 and
	 * 105 -> 106; refusing those rows would silently drop real attendees). Rows
	 * are whole-event (occurrence_key ''). An existing row for the same person
	 * is kept as it is (DUPLICATE). Never sends mail.
	 *
	 * @param array{status?:string, source?:string, legacy_tec_id?:int, created_at?:string, wp_user_id?:int, fields?:array} $meta
	 * @return array{result:string, id?:int}
	 */
	public function import_historical( int $event_id, string $full_name, string $email, array $meta = [] ): array {
		$email     = strtolower( trim( $email ) );
		$full_name = trim( $full_name );
		if ( $event_id <= 0 || $full_name === '' || mb_strlen( $full_name ) > 200 || strlen( $email ) > 200 || ! is_email( $email ) ) {
			return [ 'result' => self::INVALID ];
		}
		return $this->quietly( function () use ( $event_id, $full_name, $email, $meta ): array {
			try {
				if ( $this->find( $event_id, '', $email ) !== null ) {
					return [ 'result' => self::DUPLICATE ];
				}
			} catch ( \RuntimeException $e ) {
				return [ 'result' => self::STORAGE_ERROR ];
			}
			global $wpdb;
			$values = [
				'event_id'       => $event_id,
				'occurrence_key' => '',
				'full_name'      => $full_name,
				'email'          => $email,
				'status'         => (string) ( $meta['status'] ?? self::STATUS_CONFIRMED ),
				'fields'         => (string) wp_json_encode( (array) ( $meta['fields'] ?? [] ) ),
				'wp_user_id'     => (int) ( $meta['wp_user_id'] ?? 0 ),
				'source'         => (string) ( $meta['source'] ?? 'import' ),
				'legacy_tec_id'  => (int) ( $meta['legacy_tec_id'] ?? 0 ),
				'created_at'     => (string) ( $meta['created_at'] ?? current_time( 'mysql' ) ),
			];
			$sql = $wpdb->prepare(
				'INSERT INTO ' . RsvpTable::table_name() . ' (' . implode( ', ', array_keys( $values ) ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')',
				array_values( $values )
			);
			[ $affected, $errno ] = $this->write( $sql );
			if ( $affected === 1 ) {
				return [ 'result' => self::SAVED, 'id' => (int) $wpdb->insert_id ];
			}
			return [ 'result' => $this->conflict( $errno, $event_id, '', $email, false ) ];
		} );
	}

	/**
	 * Staff cancellation: frees the seat. Safe to repeat.
	 *
	 * @return string 'canceled' | 'already' | 'not_found' | self::STORAGE_ERROR
	 */
	public function cancel( int $id ): string {
		return $this->quietly( function () use ( $id ): string {
			global $wpdb;
			try {
				$row = $this->get( $id );
			} catch ( \RuntimeException $e ) {
				return self::STORAGE_ERROR;
			}
			if ( $row === null ) {
				return 'not_found';
			}
			if ( $row->status === self::STATUS_CANCELLED ) {
				return 'already';
			}
			[ $affected ] = $this->write( $wpdb->prepare(
				'UPDATE ' . RsvpTable::table_name() . ' SET status = %s, updated_at = %s WHERE id = %d AND status <> %s',
				self::STATUS_CANCELLED,
				current_time( 'mysql' ),
				$id,
				self::STATUS_CANCELLED
			) );
			if ( $affected === false ) {
				return self::STORAGE_ERROR;
			}
			return $affected === 1 ? 'canceled' : 'already';
		} );
	}

	/** Record what happened to a row's confirmation email (sent / failed / disabled). */
	public function set_mail_status( int $id, string $status ): bool {
		global $wpdb;
		return (bool) $wpdb->update( RsvpTable::table_name(), [ 'mail_status' => $status ], [ 'id' => $id ] );
	}

	/**
	 * Rows for an event, newest first; null when the read failed.
	 *
	 * @param string|null $occurrence_key null = every scope; '' = whole-event rows only.
	 * @return array<int,object>|null
	 */
	public function for_event( int $event_id, ?string $occurrence_key = null ): ?array {
		global $wpdb;
		$table = RsvpTable::table_name();
		$rows  = $occurrence_key === null
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d ORDER BY created_at DESC, id DESC", $event_id ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d AND occurrence_key = %s ORDER BY created_at DESC, id DESC", $event_id, $occurrence_key ) );
		if ( $rows === null || $wpdb->last_error !== '' ) {
			return null;
		}
		return $rows;
	}

	/** Look up a row previously imported from The Events Calendar. */
	public function find_by_legacy_id( int $legacy_tec_id ): ?object {
		global $wpdb;
		if ( $legacy_tec_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . RsvpTable::table_name() . ' WHERE legacy_tec_id = %d',
			$legacy_tec_id
		) );
		return $row ?: null;
	}

	// ------------------------------------------------------------ internals

	/**
	 * A new row. With a capacity the seat count is checked inside the INSERT
	 * itself, so the count cannot go stale between check and write even if
	 * something bypassed the lock.
	 *
	 * @return array{result:string, id?:int}
	 */
	private function insert( int $event_id, string $key, string $full_name, string $email, string $json, int $cap ): array {
		global $wpdb;
		$table  = RsvpTable::table_name();
		$values = [
			'event_id'       => $event_id,
			'occurrence_key' => $key,
			'full_name'      => $full_name,
			'email'          => $email,
			'status'         => self::STATUS_CONFIRMED,
			'fields'         => $json,
			'wp_user_id'     => get_current_user_id(),
			'source'         => 'site',
			'legacy_tec_id'  => 0,
			'created_at'     => current_time( 'mysql' ),
		];
		$cols         = implode( ', ', array_keys( $values ) );
		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$args         = array_values( $values );

		if ( $cap > 0 ) {
			array_push( $args, $event_id, $key, self::STATUS_CONFIRMED, $cap );
			$sql = $wpdb->prepare(
				"INSERT INTO {$table} ({$cols})
				 SELECT {$placeholders} FROM DUAL
				 WHERE ( SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND occurrence_key = %s AND status = %s ) < %d",
				$args
			);
		} else {
			$sql = $wpdb->prepare( "INSERT INTO {$table} ({$cols}) VALUES ({$placeholders})", $args );
		}

		[ $affected, $errno ] = $this->write( $sql );
		if ( $affected === 1 ) {
			return [ 'result' => self::SAVED, 'id' => (int) $wpdb->insert_id ];
		}
		if ( $affected === 0 && $cap > 0 ) {
			return [ 'result' => self::FULL ];
		}
		return [ 'result' => $this->conflict( $errno, $event_id, $key, $email, true ) ];
	}

	/**
	 * Re-register a canceled row, if a seat is free. The count is a derived
	 * table (aggregates are always materialized), which is what lets MySQL
	 * read the table it is updating.
	 *
	 * @return array{result:string, id?:int, restored?:bool}
	 */
	private function restore( int $id, int $event_id, string $key, string $full_name, string $json, int $cap ): array {
		global $wpdb;
		$table = RsvpTable::table_name();
		$sql   = $wpdb->prepare(
			"UPDATE {$table} SET status = %s, full_name = %s, fields = %s, mail_status = '', updated_at = %s
			 WHERE id = %d AND status = %s",
			self::STATUS_CONFIRMED,
			$full_name,
			$json,
			current_time( 'mysql' ),
			$id,
			self::STATUS_CANCELLED
		);
		if ( $cap > 0 ) {
			$sql .= $wpdb->prepare(
				" AND ( SELECT n FROM ( SELECT COUNT(*) AS n FROM {$table} WHERE event_id = %d AND occurrence_key = %s AND status = %s ) AS seats ) < %d",
				$event_id,
				$key,
				self::STATUS_CONFIRMED,
				$cap
			);
		}
		[ $affected ] = $this->write( $sql );
		if ( $affected === 1 ) {
			return [ 'result' => self::SAVED, 'id' => $id, 'restored' => true ];
		}
		if ( $affected === 0 && $cap > 0 ) {
			return [ 'result' => self::FULL ];
		}
		return [ 'result' => self::STORAGE_ERROR ];
	}

	/**
	 * Classify a failed insert. Only a MySQL duplicate-key error CONFIRMED by
	 * finding the existing row is a duplicate (and, for a public registration,
	 * only when that row is active — a canceled one means nothing was saved).
	 * Everything else is a storage error.
	 */
	private function conflict( int $errno, int $event_id, string $key, string $email, bool $must_be_active ): string {
		if ( $errno !== self::ER_DUP_ENTRY ) {
			return self::STORAGE_ERROR;
		}
		try {
			$row = $this->find( $event_id, $key, $email );
		} catch ( \RuntimeException $e ) {
			return self::STORAGE_ERROR;
		}
		if ( $row === null || ( $must_be_active && $row->status === self::STATUS_CANCELLED ) ) {
			return self::STORAGE_ERROR;
		}
		return self::DUPLICATE;
	}

	/**
	 * Run a write; a deadlock (1213) or lock-wait timeout (1205) is retried once
	 * — InnoDB rolled the statement back, so a retry is safe. A second failure
	 * is returned as the failure it is, never as success.
	 *
	 * @return array{0:int|false, 1:int} rows affected (or false) and the MySQL error number
	 */
	private function write( string $sql ): array {
		global $wpdb;
		for ( $attempt = 1; ; $attempt++ ) {
			$affected = $wpdb->query( $sql );
			if ( $affected !== false ) {
				return [ (int) $affected, 0 ];
			}
			$errno = $this->errno();
			if ( $attempt >= 2 || ! in_array( $errno, [ self::ER_LOCK_DEADLOCK, self::ER_LOCK_WAIT ], true ) ) {
				return [ false, $errno ];
			}
			error_log( 'SKM Events RSVP: retrying after MySQL error ' . $errno . ' (' . $wpdb->last_error . ')' );
		}
	}

	/** The MySQL error number of the last failed query (0 when unknown). */
	private function errno(): int {
		global $wpdb;
		$dbh = $wpdb->dbh;
		if ( $dbh instanceof \mysqli ) {
			$n = mysqli_errno( $dbh );
			if ( $n > 0 ) {
				return $n;
			}
		}
		// Fallback on the message, for drop-in database classes without mysqli.
		$map = [ 'Duplicate entry' => self::ER_DUP_ENTRY, 'Deadlock found' => self::ER_LOCK_DEADLOCK, 'Lock wait timeout' => self::ER_LOCK_WAIT ];
		foreach ( $map as $needle => $n ) {
			if ( strpos( (string) $wpdb->last_error, $needle ) !== false ) {
				return $n;
			}
		}
		return 0;
	}

	/**
	 * Reserve one use of a sliding-window allowance: at most $max uses per
	 * $window seconds for $who (a client address, an email address) under
	 * $kind ('c', 'm'). The count and the new row are read and written in the
	 * database under a MySQL named lock for that bucket, so simultaneous
	 * requests are counted one after another and none can reuse a use another
	 * already took — the transients this replaces read, checked and wrote back
	 * without a lock, and a dozen simultaneous requests all passed at the
	 * limit. No WordPress cache is involved (plain SQL, autocommit reads see
	 * every committed row), so it holds with or without a persistent object
	 * cache. Different buckets never wait on each other.
	 *
	 * Fails closed: when the lock or a query fails it reserves nothing and
	 * returns null, and the caller refuses the submission or skips the email.
	 *
	 * @return bool|null true reserved; false the limit is reached; null could not check
	 */
	public function reserve( string $kind, string $who, int $max, int $window ): ?bool {
		global $wpdb;
		$table  = RsvpTable::limits_table_name();
		$bucket = $kind . ':' . wp_hash( $who ); // keyed hash: no address stored
		// Lock names are server-wide: scope to this database and table. 41 chars.
		$name = 'skm_rl_' . md5( DB_NAME . '|' . $table . '|' . $bucket );
		$now  = time();
		$why  = 'lock timeout';

		$result = $this->quietly( static function () use ( $wpdb, $table, $bucket, $name, $now, $max, $window, &$why ): ?bool {
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
			if ( (string) $got !== '1' ) {
				$why = $got === null ? 'lock error: ' . $wpdb->last_error : 'lock timeout';
				return null;
			}
			try {
				$used = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE bucket = %s AND hit_at > %d", $bucket, $now - $window ) );
				if ( $used === null || $wpdb->last_error !== '' ) {
					$why = $wpdb->last_error;
					return null;
				}
				if ( (int) $used >= $max ) {
					return false;
				}
				if ( $wpdb->insert( $table, [ 'bucket' => $bucket, 'hit_at' => $now ], [ '%s', '%d' ] ) !== 1 ) {
					$why = $wpdb->last_error;
					return null;
				}
				return true;
			} finally {
				$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $name ) );
			}
		} );

		if ( $result === null ) {
			error_log( 'SKM Events RSVP: could not check the "' . $kind . '" limit (' . $why . '); refused.' );
		} elseif ( $result === true && wp_rand( 1, 20 ) === 1 ) {
			// Bounded clean-up of uses older than the longest window (a day),
			// outside the bucket lock so it never holds other buckets up.
			$this->quietly( static fn() => $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hit_at < %d LIMIT 500", $now - DAY_IN_SECONDS ) ) );
		}
		return $result;
	}

	/**
	 * Run $fn holding the named lock for one registration scope. Every
	 * seat-taking path goes through here. Waiting longer than LOCK_WAIT
	 * seconds is a storage error ("busy"); the lock is always released.
	 *
	 * @return array{result:string, id?:int, restored?:bool, reason?:string}
	 */
	private function locked( int $event_id, string $key, callable $fn ): array {
		global $wpdb;
		// Lock names are server-wide: include the database and table so two
		// sites on one MySQL server never wait on each other. 41 chars < 64.
		$name = 'skm_rsvp_' . md5( DB_NAME . '|' . RsvpTable::table_name() . '|' . $event_id . '|' . $key );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
		if ( (string) $got !== '1' ) {
			error_log( 'SKM Events RSVP: could not lock event ' . $event_id . ' scope "' . $key . '" (' . ( $got === null ? 'error: ' . $wpdb->last_error : 'timeout' ) . ')' );
			return [ 'result' => self::STORAGE_ERROR, 'reason' => 'busy' ];
		}
		try {
			return $fn();
		} catch ( \RuntimeException $e ) {
			return [ 'result' => self::STORAGE_ERROR ];
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Run $fn with database errors logged but not printed: a printed error on
	 * a front-end request would send output before the post-submit redirect.
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	private function quietly( callable $fn ) {
		global $wpdb;
		$shown = $wpdb->hide_errors();
		try {
			return $fn();
		} finally {
			$wpdb->show_errors( (bool) $shown );
		}
	}
}
