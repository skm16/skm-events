<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use DateTimeImmutable;
use DateTimeZone;
use SkmEvents\Events\DateRange;
use SkmEvents\Events\EventRepository;
use SkmEvents\Events\Occurrence;
use SkmEvents\Events\RecurrenceExpander;
use SkmEvents\Events\RecurrenceRule;
use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;

/**
 * Whether the public may register for an event — or one of its dates — right
 * now. The single home of these rules: the form asks it what to show, the
 * repository asks it again for every public registration (whatever page the
 * visitor submitted from, cached or not), and the mailer and attendee screen
 * use its session lookups. No other class decides eligibility.
 *
 * Open means ALL of: the post exists, is an skm_event, is published, has RSVP
 * enabled, has event_status 'scheduled' (canceled / postponed / anything else
 * is refused), and now is inside the window opens <= now < close.
 *
 *   opens  rsvp_opens_at; blank = no lower bound.
 *   close  rsvp_closes_at if set, otherwise the start of what is being
 *          registered for: the event's base start_at (whole-event scope) or the
 *          chosen date's start (per-date scope). In per-date scope an explicit
 *          close can only bring a date's close FORWARD — close = min(explicit,
 *          date start) — so it never reopens a date that has begun.
 *
 * It closes AT the boundary (now >= close is closed). Stored dates are read in
 * the event's timezone. A date that is stored but unreadable, or a missing
 * start where the start is the close, makes registration closed — an event
 * whose window cannot be established is never left open indefinitely.
 *
 * REGISTRATION SCOPE (field rsvp_scope)
 *
 *   'event' (default; every event saved before 1.9 reads as this): one
 *     registration covers the whole event, stored with occurrence_key ''.
 *     Capacity, duplicates and cancellation are per event.
 *   'occurrence': the visitor chooses one of the event's upcoming dates that
 *     is still open. The list is resolved here, server-side, from the
 *     recurrence engine (EventRepository::query()); a posted date not in it is
 *     refused. The row stores Occurrence::key() — "{event_id}:{Y-m-d}" — and
 *     capacity, duplicates, cancellation, the attendee list, the CSV export and
 *     the confirmation email are all per (event_id, occurrence_key).
 *
 *   Rows with occurrence_key '' (every registration made before per-date scope
 *   existed, and every historical import) stay whole-event registrations; they
 *   are never assigned to a date, even if the event is switched to per-date.
 *
 *   Date edits never move a registration: a stored key is never rewritten. If
 *   the schedule changes so a key's date is no longer an occurrence, the row
 *   is kept and shown to staff as "Session no longer scheduled: <date>".
 *   Nothing is deleted.
 */
final class RsvpEligibility {

	public const OPEN            = 'open';
	/** Not an event, not published, or RSVP off: no registration UI at all. */
	public const NOT_APPLICABLE  = 'not_applicable';
	public const CANCELED        = 'canceled';
	public const POSTPONED       = 'postponed';
	public const NOT_YET_OPEN    = 'not_yet_open';
	public const CLOSED          = 'closed';
	/** check() only: the posted date is not one of the open dates. */
	public const UNKNOWN_SESSION = 'unknown_session';

	public const SCOPE_EVENT      = 'event';
	public const SCOPE_OCCURRENCE = 'occurrence';

	/**
	 * The event-level state. For per-date scope, `sessions` lists the dates
	 * that are open right now (soonest first).
	 *
	 * @return array{state:string, scope:string, opens:?DateTimeImmutable, closes:?DateTimeImmutable, sessions:list<array{key:string,date:string,occurrence:Occurrence,closes:DateTimeImmutable}>}
	 */
	public function event( int $event_id, ?DateTimeImmutable $now = null ): array {
		$now = $now ?? new DateTimeImmutable( 'now' );
		$out = [ 'state' => self::NOT_APPLICABLE, 'scope' => self::SCOPE_EVENT, 'opens' => null, 'closes' => null, 'sessions' => [] ];

		$post = $event_id > 0 ? get_post( $event_id ) : null;
		// A password-protected event takes registrations only from a visitor who
		// entered its password (this request's wp-postpass cookie), as its page does.
		if ( ! $post || $post->post_type !== Fields::EVENT || $post->post_status !== 'publish'
			|| ! FieldStore::get( $event_id, 'rsvp_enabled', false ) || post_password_required( $post ) ) {
			return $out;
		}
		$out['scope'] = self::scope( $event_id );

		$status = (string) FieldStore::get( $event_id, 'event_status', 'scheduled' );
		if ( $status !== 'scheduled' ) {
			$out['state'] = $status === 'canceled' ? self::CANCELED : ( $status === 'postponed' ? self::POSTPONED : self::CLOSED );
			return $out;
		}

		$tz    = self::tz( $event_id );
		$opens = self::stored_date( $event_id, 'rsvp_opens_at', $tz );
		$close = self::stored_date( $event_id, 'rsvp_closes_at', $tz );
		if ( $opens === false || $close === false ) {
			$out['state'] = self::CLOSED;
			return $out;
		}
		$out['opens'] = $opens;

		if ( $out['scope'] === self::SCOPE_EVENT ) {
			$close         = $close ?? Helpers::parse( (string) FieldStore::get( $event_id, 'start_at', '' ), $tz );
			$out['closes'] = $close;
			if ( $close === null || $now >= $close ) {
				$out['state'] = self::CLOSED;
			} elseif ( $opens !== null && $now < $opens ) {
				$out['state'] = self::NOT_YET_OPEN;
			} else {
				$out['state'] = self::OPEN;
			}
			return $out;
		}

		$out['closes'] = $close;
		if ( $close !== null && $now >= $close ) {
			$out['state'] = self::CLOSED;
			return $out;
		}
		$out['sessions'] = $this->sessions( $event_id, $close, $now );
		if ( $out['sessions'] === [] ) {
			$out['state'] = self::CLOSED;
		} elseif ( $opens !== null && $now < $opens ) {
			$out['state'] = self::NOT_YET_OPEN;
		} else {
			$out['state'] = self::OPEN;
		}
		return $out;
	}

	/**
	 * The state for one registration attempt: event() plus, in per-date scope,
	 * the chosen date resolved against the open dates. $date is 'Y-m-d' and is
	 * ignored for whole-event scope.
	 *
	 * @return array{state:string, scope:string, opens:?DateTimeImmutable, closes:?DateTimeImmutable, sessions:list<array>, session:?array{key:string,date:string,occurrence:Occurrence,closes:DateTimeImmutable}}
	 */
	public function check( int $event_id, string $date = '', ?DateTimeImmutable $now = null ): array {
		$e            = $this->event( $event_id, $now );
		$e['session'] = null;
		if ( $e['state'] !== self::OPEN || $e['scope'] !== self::SCOPE_OCCURRENCE ) {
			return $e;
		}
		foreach ( $e['sessions'] as $session ) {
			if ( $session['date'] === $date ) {
				$e['session'] = $session;
				return $e;
			}
		}
		$e['state'] = self::UNKNOWN_SESSION;
		return $e;
	}

	/** 'occurrence' when the event registers per date, else 'event'. */
	public static function scope( int $event_id ): string {
		return FieldStore::get( $event_id, 'rsvp_scope', self::SCOPE_EVENT ) === self::SCOPE_OCCURRENCE
			? self::SCOPE_OCCURRENCE
			: self::SCOPE_EVENT;
	}

	/** The event's timezone (its own, else the plugin/site default). */
	public static function tz( int $event_id ): DateTimeZone {
		return Helpers::tz( (string) FieldStore::get( $event_id, 'timezone', '' ) );
	}

	/**
	 * The event's occurrence on $date ('Y-m-d' in the EVENT's timezone, as
	 * stored in an occurrence key), or null when its schedule has no such date.
	 *
	 * Labels only (the notice, the email, the staff screen and CSV) — never
	 * eligibility. So it expands the event's own rule over that day in the
	 * event's timezone, as EventRepository::expand_post() does, rather than
	 * going through EventRepository::query(): that query is published-only and
	 * windowed by the SITE timezone's day, which would label a valid date
	 * "Session no longer scheduled" once the event is drafted, or when the
	 * event-timezone date differs from the site's (a 10 pm Los Angeles session
	 * on a New York site).
	 */
	public static function occurrence_on( int $event_id, string $date ): ?Occurrence {
		$post = $event_id > 0 ? get_post( $event_id ) : null;
		if ( FieldStore::date( $date ) !== $date || ! $post || $post->post_type !== Fields::EVENT ) {
			return null;
		}
		$tz    = self::tz( $event_id );
		$start = Helpers::parse( (string) Helpers::get_field( 'start_at', $event_id, '' ), $tz );
		if ( $start === null ) {
			return null;
		}
		$end  = Helpers::parse( (string) Helpers::get_field( 'end_at', $event_id, '' ), $tz ) ?? $start;
		$rule = RecurrenceRule::fromReader( static fn( string $field, $default ) => Helpers::get_field( $field, $event_id, $default ) );
		$day  = new DateTimeImmutable( $date . ' 00:00:00', $tz );
		$occs = ( new RecurrenceExpander( EventRepository::horizon() ) )->expand(
			$event_id,
			(string) get_the_title( $event_id ),
			(string) get_permalink( $event_id ),
			(string) Helpers::get_field( 'event_status', $event_id, 'scheduled' ),
			$tz,
			$start,
			$end,
			(bool) Helpers::get_field( 'all_day', $event_id, 0 ),
			$rule,
			new DateRange( $day, $day->setTime( 23, 59, 59 ) )
		);
		foreach ( $occs as $occ ) {
			if ( $occ->key() === $event_id . ':' . $date ) {
				return $occ;
			}
		}
		return null;
	}

	/**
	 * Upcoming dates still open for registration: each closes at its own start,
	 * or earlier when the explicit close date comes first.
	 *
	 * @return list<array{key:string,date:string,occurrence:Occurrence,closes:DateTimeImmutable}>
	 */
	private function sessions( int $event_id, ?DateTimeImmutable $close, DateTimeImmutable $now ): array {
		$today = $now->setTimezone( Helpers::tz() )->format( 'Y-m-d' );
		$out   = [];
		foreach ( ( new EventRepository() )->query( [ 'post_id' => $event_id, 'from' => $today, 'paginate' => false ] )['occurrences'] as $occ ) {
			$closes = ( $close !== null && $close < $occ->start ) ? $close : $occ->start;
			if ( $now < $closes ) {
				$out[] = [ 'key' => $occ->key(), 'date' => $occ->start->format( 'Y-m-d' ), 'occurrence' => $occ, 'closes' => $closes ];
			}
		}
		return $out;
	}

	/**
	 * A stored date-time field: the parsed value, null when blank, or false
	 * when something is stored that cannot be read as a date.
	 *
	 * @return DateTimeImmutable|false|null
	 */
	private static function stored_date( int $event_id, string $name, DateTimeZone $tz ) {
		if ( FieldStore::has( $event_id, $name ) ) {
			return Helpers::parse( (string) FieldStore::get( $event_id, $name, '' ), $tz ) ?? false;
		}
		$raw = get_post_meta( $event_id, $name, true );
		return ( is_scalar( $raw ) && trim( (string) $raw ) !== '' ) ? false : null;
	}
}
