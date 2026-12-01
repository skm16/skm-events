<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use DateTimeImmutable;
use SkmEvents\Events\EventRepository;
use SkmEvents\Events\RecurrenceRule;
use SkmEvents\Support\Helpers;

/**
 * Confirmation email for a stored RSVP.
 *
 * Plain text by default — this site already routes mail through WP Mail SMTP, and
 * a text body avoids fighting a themed HTML template for one transactional note.
 *
 * The date in the email is the date the person registered for: the chosen
 * date in per-date scope; in whole-event scope the event's own dates, or — for
 * a repeating event — its next upcoming date, saying that it repeats. The
 * first date of a series is never presented as the next one.
 */
final class RsvpMailer {

	/**
	 * @param array<string,string> $answers
	 * @param string               $occurrence_key '' for a whole-event registration.
	 * @return bool wp_mail()'s result.
	 */
	public function send_confirmation( int $event_id, string $name, string $email, array $answers = [], string $occurrence_key = '' ): bool {
		$event = get_post( $event_id );
		if ( ! $event ) {
			return false;
		}
		$title = self::plain( get_the_title( $event_id ) );

		$subject = sprintf(
			/* translators: %s: event title */
			__( 'You are registered: %s', 'skm-events' ),
			$title
		);

		$lines   = [];
		/* translators: %s: registrant name */
		$lines[] = sprintf( __( 'Hi %s,', 'skm-events' ), $name );
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: event title */
			__( 'Your registration for %s is confirmed.', 'skm-events' ),
			$title
		);
		$lines[] = '';
		foreach ( $this->when_lines( $event_id, $occurrence_key ) as $line ) {
			$lines[] = $line;
		}

		// Only a published venue, as on the event page: a private or draft
		// venue's title must not reach registrants by email.
		$venues = \SkmEvents\Frontend\Links::related( Helpers::get_field( 'venues', $event_id, [] ), 'skm_event_venue' );
		if ( $venues ) {
			$venue_title = get_the_title( (int) $venues[0] );
			if ( $venue_title ) {
				$lines[] = __( 'Where:', 'skm-events' ) . ' ' . self::plain( $venue_title );
			}
		}

		$lines[] = __( 'Details:', 'skm-events' ) . ' ' . get_permalink( $event_id );

		if ( $answers ) {
			$lines[] = '';
			$lines[] = __( 'Your details:', 'skm-events' );
			foreach ( $this->labelled( $event_id, $answers ) as $label => $value ) {
				if ( $value !== '' ) {
					$lines[] = '  ' . $label . ': ' . $value;
				}
			}
		}

		$lines[] = '';
		$lines[] = self::plain( get_bloginfo( 'name' ) );

		$body = implode( "\n", $lines );

		/**
		 * Filter the RSVP confirmation before it is sent.
		 *
		 * @param array  $mail     {subject, body, headers}
		 * @param int    $event_id Event the RSVP belongs to.
		 * @param string $email    Recipient.
		 * @param string $occurrence_key "{event_id}:{Y-m-d}" for a per-date registration, else ''.
		 */
		$mail = apply_filters( 'skm_events_rsvp_confirmation', [
			'subject' => $subject,
			'body'    => $body,
			'headers' => [],
		], $event_id, $email, $occurrence_key );

		return (bool) wp_mail(
			$email,
			(string) $mail['subject'],
			(string) $mail['body'],
			(array) $mail['headers']
		);
	}

	/**
	 * Human wording for a date span in its own timezone, shared by the email,
	 * the form's date choices and the attendee screen / CSV:
	 *
	 *   Saturday, March 7, 2026 (all day)
	 *   Saturday, March 7, 2026 – Monday, March 9, 2026 (all day)
	 *   Saturday, March 7, 2026, 6:00 pm – 8:00 pm EST
	 *   Saturday, March 7, 2026, 10:00 pm EST – Sunday, March 8, 2026, 2:00 am EST
	 *   Saturday, March 7, 2026, 6:00 pm EST              (no end)
	 *
	 * Multi-day is decided on the calendar date, not the timestamp.
	 */
	public static function when( DateTimeImmutable $start, ?DateTimeImmutable $end, bool $all_day ): string {
		$tz   = $start->getTimezone();
		$day  = static fn( DateTimeImmutable $d ): string => (string) wp_date( 'l, F j, Y', $d->getTimestamp(), $tz );
		$time = static fn( DateTimeImmutable $d ): string => (string) wp_date( 'g:i a', $d->getTimestamp(), $tz ) . ' ' . $d->setTimezone( $tz )->format( 'T' );
		$end  = ( $end !== null && $end > $start ) ? $end->setTimezone( $tz ) : null;
		$multi = $end !== null && $end->format( 'Y-m-d' ) !== $start->format( 'Y-m-d' );

		if ( $all_day ) {
			return $multi
				/* translators: 1: first day, 2: last day */
				? sprintf( __( '%1$s – %2$s (all day)', 'skm-events' ), $day( $start ), $day( $end ) )
				/* translators: %s: day */
				: sprintf( __( '%s (all day)', 'skm-events' ), $day( $start ) );
		}
		if ( $end === null ) {
			return $day( $start ) . ', ' . $time( $start );
		}
		if ( ! $multi ) {
			return $day( $start ) . ', ' . (string) wp_date( 'g:i a', $start->getTimestamp(), $tz ) . ' – ' . $time( $end );
		}
		return $day( $start ) . ', ' . $time( $start ) . ' – ' . $day( $end ) . ', ' . $time( $end );
	}

	/**
	 * The "When:" line(s) for the registration's scope.
	 *
	 * @return list<string>
	 */
	public function when_lines( int $event_id, string $occurrence_key ): array {
		$label = __( 'When:', 'skm-events' ) . ' ';

		if ( $occurrence_key !== '' ) {
			$date = (string) substr( $occurrence_key, (int) strpos( $occurrence_key, ':' ) + 1 );
			$occ  = RsvpEligibility::occurrence_on( $event_id, $date );
			if ( $occ !== null ) {
				return [ $label . self::when( $occ->start, $occ->end, $occ->all_day ) ];
			}
			$day = Helpers::parse( $date, RsvpEligibility::tz( $event_id ) );
			return $day ? [ $label . (string) wp_date( 'l, F j, Y', $day->getTimestamp(), $day->getTimezone() ) ] : [];
		}

		// A repeating event (a rule, or hand-picked extra dates) gives its next
		// date still to start — decided by the schedule, not by how many dates
		// remain, so the last remaining date is never replaced by the first.
		$rule = RecurrenceRule::fromReader( static fn( string $field, $default ) => Helpers::get_field( $field, $event_id, $default ) );
		if ( ( $rule->enabled && $rule->frequency !== 'none' ) || $rule->inclusions !== [] ) {
			$now      = new DateTimeImmutable( 'now' );
			$today    = $now->setTimezone( Helpers::tz() )->format( 'Y-m-d' );
			$upcoming = array_values( array_filter(
				( new EventRepository() )->query( [ 'post_id' => $event_id, 'from' => $today, 'paginate' => false ] )['occurrences'],
				static fn( $occ ): bool => $occ->start > $now
			) );
			if ( $upcoming ) {
				$next  = $upcoming[0];
				$lines = [ $label . self::when( $next->start, $next->end, $next->all_day ) ];
				if ( count( $upcoming ) > 1 ) {
					$lines[] = __( 'This event repeats; that is its next date. Your registration covers the whole event — see the event page for every date.', 'skm-events' );
				}
				return $lines;
			}
		}

		$tz    = RsvpEligibility::tz( $event_id );
		$start = Helpers::parse( (string) Helpers::get_field( 'start_at', $event_id, '' ), $tz );
		if ( $start === null ) {
			return [];
		}
		$end = Helpers::parse( (string) Helpers::get_field( 'end_at', $event_id, '' ), $tz );
		return [ $label . self::when( $start, $end, (bool) Helpers::get_field( 'all_day', $event_id, false ) ) ];
	}

	/**
	 * Text for the plain-text email. Titles come back from the_title filters
	 * as HTML (wptexturize: &#038;, &#8217;) and the site name is stored
	 * entity-escaped; a text/plain mail would show those entities literally.
	 */
	private static function plain( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, (string) get_bloginfo( 'charset' ) );
	}

	/**
	 * Map stored answer keys back to their editor-facing labels.
	 *
	 * @param array<string,string> $answers
	 * @return array<string,string>
	 */
	private function labelled( int $event_id, array $answers ): array {
		$out    = [];
		$fields = ( new RsvpForm() )->fields_for( $event_id );
		$byKey  = [];
		foreach ( $fields as $f ) {
			$byKey[ $f['key'] ] = $f['label'];
		}
		foreach ( $answers as $k => $v ) {
			$out[ $byKey[ $k ] ?? $k ] = (string) $v;
		}
		return $out;
	}
}
