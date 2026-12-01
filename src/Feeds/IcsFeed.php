<?php
declare( strict_types = 1 );

namespace SkmEvents\Feeds;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Events\EventRepository;
use SkmEvents\Events\Occurrence;
use SkmEvents\Frontend\Text;
use SkmEvents\Support\Helpers;

/**
 * Serves /skm-events.ics with upcoming occurrences (one VEVENT each, no
 * RRULE — occurrences are pre-expanded, which avoids client expansion bugs).
 *
 * SUMMARY and DESCRIPTION are plain text (RFC 5545 TEXT): entities decoded,
 * so calendars show "Rock & Roll —", not "Rock &#038; Roll &#8212;". The
 * description is the plugin's excerpt (Text::excerpt()), never the theme's,
 * and none for a password-protected event.
 */
final class IcsFeed {

	private const QUERY_VAR = 'skm_ics';

	public function hooks(): void {
		add_action( 'init', [ $this, 'add_rewrite' ] );
		add_filter( 'query_vars', [ $this, 'add_query_var' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render' ] );
		add_filter( 'redirect_canonical', [ $this, 'keep_feed_url' ] );
	}

	/**
	 * Serve /skm-events.ics as published. Under a trailing-slash permalink
	 * structure core's canonical redirect 301s it to /skm-events.ics/, and
	 * calendar clients that do not follow redirects fail to subscribe.
	 *
	 * @param string|false $redirect
	 * @return string|false
	 */
	public function keep_feed_url( $redirect ) {
		return (string) get_query_var( self::QUERY_VAR ) === '1' ? false : $redirect;
	}

	public function add_rewrite(): void {
		// Use a feed path that does NOT live under the CPT archive slug
		// ('program-events'). A '^program-events\.ics$' rule shares a prefix with the
		// archive's generated rewrite rules, so depending on init hook ordering and
		// the permalink structure it could be shadowed and silently serve the archive
		// HTML as the "feed". 'skm-events.ics' has no such prefix collision.
		add_rewrite_rule( '^skm-events\.ics$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	public function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_render(): void {
		if ( (string) get_query_var( self::QUERY_VAR ) !== '1' ) {
			return;
		}

		$months = EventRepository::horizon();
		$tz     = Helpers::tz();
		$result = ( new EventRepository() )->query( [
			'from'     => ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' ),
			'to'       => ( new \DateTimeImmutable( 'now', $tz ) )->modify( '+' . $months . ' months' )->format( 'Y-m-d' ),
			'paginate' => false,
		] );

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="skm-events.ics"' );

		echo $this->build( $result['occurrences'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — plain-text ICS, values escaped via ics_escape
		exit;
	}

	/** @param Occurrence[] $occurrences */
	private function build( array $occurrences ): string {
		$site   = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'site';
		$lines  = [];
		$lines[] = 'BEGIN:VCALENDAR';
		$lines[] = 'VERSION:2.0';
		$lines[] = 'PRODID:-//SKM Events//' . $this->ics_escape( $site ) . '//EN';
		$lines[] = 'CALSCALE:GREGORIAN';
		$lines[] = 'METHOD:PUBLISH';

		$stamp = gmdate( 'Ymd\THis\Z' );

		foreach ( $occurrences as $occ ) {
			$uid = $occ->key() . '@' . $site;
			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . $this->ics_escape( $uid );
			$lines[] = 'DTSTAMP:' . $stamp;
			if ( $occ->all_day ) {
				$lines[] = 'DTSTART;VALUE=DATE:' . $occ->start->format( 'Ymd' );
				$lines[] = 'DTEND;VALUE=DATE:' . $occ->end->modify( '+1 day' )->format( 'Ymd' );
			} else {
				$lines[] = 'DTSTART:' . $occ->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
				$lines[] = 'DTEND:' . $occ->end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
			}
			$lines[] = 'SUMMARY:' . $this->ics_escape( Text::plain( $occ->title ) );
			$lines[] = 'URL:' . $this->ics_escape( $occ->permalink );
			if ( $occ->status === 'canceled' ) {
				$lines[] = 'STATUS:CANCELLED';
			} elseif ( $occ->status === 'scheduled' ) {
				$lines[] = 'STATUS:CONFIRMED';
			} else {
				$lines[] = 'STATUS:TENTATIVE';
			}
			$excerpt = Text::public_excerpt( $occ->post_id ); // same feed for every subscriber
			if ( $excerpt !== '' ) {
				$lines[] = 'DESCRIPTION:' . $this->ics_escape( $excerpt );
			}
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		// RFC 5545 line endings are CRLF.
		return implode( "\r\n", $lines ) . "\r\n";
	}

	/** Escape per RFC 5545: backslash, comma, semicolon, and newlines. */
	private function ics_escape( string $value ): string {
		$value = str_replace( [ '\\', ',', ';' ], [ '\\\\', '\,', '\;' ], $value );
		$value = str_replace( [ "\r\n", "\n", "\r" ], '\n', $value );
		return $value;
	}
}
