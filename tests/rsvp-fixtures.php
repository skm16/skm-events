<?php
/**
 * Shared fixtures for the RSVP tests (tests/rsvp-*-test.php). Requires the
 * disposable-database tripwire in support/wp-test.php.
 *
 * Events are written the way the plugin itself writes them — through
 * FieldStore, with no ACF — and indexed with EventSync, so the eligibility
 * rules, the recurrence engine and the cache see exactly what a real site does.
 */

namespace SkmTest;

require_once __DIR__ . '/support/wp-test.php';

use SkmEvents\Events\EventSync;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Rsvp\RsvpTable;

final class RsvpFixtures {

	/** @var list<int> posts to delete at cleanup */
	private array $posts = [];

	/** @var array<string,list<callable>> filters to remove at cleanup */
	private array $filters = [];

	public int $mails = 0;
	public int $created = 0;

	/** @var list<array> wp_mail calls: [to, subject, message] */
	public array $mail_log = [];

	/** What pre_wp_mail returns: true = "sent", false = "failed". */
	public bool $mail_result = true;

	public function __construct() {
		RsvpTable::maybe_install();
		$this->clear_limits();
		// Count every mail and every creation hook; never send real mail.
		$this->filter( 'pre_wp_mail', function ( $short, $atts ) {
			$this->mails++;
			$this->mail_log[] = [ $atts['to'], $atts['subject'], $atts['message'] ];
			return $this->mail_result;
		}, 10, 2 );
		$this->filter( 'skm_events_rsvp_created', function (): void {
			$this->created++;
		}, 10, 0 );
	}

	/** Reset the mail / hook counters and the form's abuse limits. */
	public function reset_counts(): void {
		$this->mails    = 0;
		$this->created  = 0;
		$this->mail_log = [];
		$this->clear_limits();
	}

	/**
	 * Forget the form's per-client and per-address limits (RsvpForm), so
	 * tests that reuse an address or run again within a day start clean.
	 */
	public function clear_limits(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . \SkmEvents\Rsvp\RsvpTable::limits_table_name() );
	}

	/** @return list<string> distinct buckets ("{kind}:{hash}") holding uses */
	public function limit_buckets(): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( 'SELECT DISTINCT bucket FROM ' . \SkmEvents\Rsvp\RsvpTable::limits_table_name() ) );
	}

	/** A local time string in $tz, $offset from now (e.g. '+30 days'), at $time. */
	public static function at( string $offset, string $time, string $tz = 'America/Chicago' ): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( $tz ) ) )->modify( $offset )->format( 'Y-m-d' ) . ' ' . $time;
	}

	/**
	 * An skm_event with RSVP on. Defaults: published, scheduled, starts in 30
	 * days at 18:00 for two hours, America/Chicago (the site is New York).
	 *
	 * @param array<string,mixed> $fields field name => value (FieldStore::set)
	 */
	public function event( array $fields = [], string $status = 'publish', string $title = 'RSVP test event' ): int {
		$id = (int) wp_insert_post( [ 'post_type' => 'skm_event', 'post_status' => $status, 'post_title' => $title ] );
		$this->posts[] = $id;
		$fields += [
			'start_at'     => self::at( '+30 days', '18:00:00' ),
			'end_at'       => self::at( '+30 days', '20:00:00' ),
			'timezone'     => 'America/Chicago',
			'event_status' => 'scheduled',
			'rsvp_enabled' => true,
		];
		foreach ( $fields as $name => $value ) {
			FieldStore::set( $id, $name, $value );
		}
		EventSync::after_write( $id );
		return $id;
	}

	/** Write more fields on an existing event and re-index it. */
	public function update( int $id, array $fields ): void {
		foreach ( $fields as $name => $value ) {
			FieldStore::set( $id, $name, $value );
		}
		EventSync::after_write( $id );
	}

	/** A post of another type that carries an RSVP flag (must still be refused). */
	public function post( string $type, array $meta = [] ): int {
		$id = (int) wp_insert_post( [ 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Not an event' ] );
		$this->posts[] = $id;
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		return $id;
	}

	public function filter( string $hook, callable $fn, int $priority = 10, int $args = 1 ): callable {
		add_filter( $hook, $fn, $priority, $args );
		$this->filters[ $hook ][] = [ $fn, $priority ];
		return $fn;
	}

	public function unfilter( string $hook, callable $fn, int $priority = 10 ): void {
		remove_filter( $hook, $fn, $priority );
	}

	/**
	 * Make the next database statements matching $pattern fail (a 'query'
	 * filter that turns them into invalid SQL). Returns the callable to pass
	 * to unfilter('query', ...).
	 */
	public function break_queries( string $pattern ): callable {
		return $this->filter( 'query', static function ( $sql ) use ( $pattern ) {
			return preg_match( $pattern, (string) $sql ) ? 'SELECT * FROM skm_injected_failure_no_such_table' : $sql;
		} );
	}

	/** Rows for an event straight from the table (bypassing the repository). */
	public function rows( int $event_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . RsvpTable::table_name() . ' WHERE event_id = %d ORDER BY id', $event_id ) );
	}

	/** A valid public-form POST for an event. */
	public static function post_data( int $event_id, string $email, array $extra = [] ): array {
		return $extra + [
			'skm_rsvp_action' => 'skm_rsvp',
			'skm_rsvp_event'  => (string) $event_id,
			'skm_rsvp_name'   => 'Test Person',
			'skm_rsvp_email'  => $email,
			'_skm_rsvp_nonce' => wp_create_nonce( 'skm_rsvp_submit_' . $event_id ),
		];
	}

	public function cleanup(): void {
		global $wpdb;
		$this->clear_limits();
		foreach ( $this->filters as $hook => $list ) {
			foreach ( $list as [ $fn, $priority ] ) {
				remove_filter( $hook, $fn, $priority );
			}
		}
		foreach ( $this->posts as $id ) {
			$wpdb->delete( RsvpTable::table_name(), [ 'event_id' => $id ] );
			wp_delete_post( $id, true );
		}
		$this->posts = [];
	}
}
