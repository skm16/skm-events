<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;

/**
 * The registration component: renders the form (or the closed / full /
 * not-yet-open / canceled state) and handles its submission.
 *
 * ( new RsvpForm() )->render( $event_id ) is the one public renderer. It
 * returns the complete component — the outcome notice plus the form or state —
 * or '' when registration does not apply to that post. Safe for any post ID;
 * never echoes. Themes that override the event template call the same method;
 * no theme code is needed for registration to work.
 *
 * Submission is a plain POST with a full page reload — no JS required, matching
 * how the rest of this plugin's browsing works. 251 of the 285 RSVPs migrated
 * from The Events Calendar were from logged-out visitors, so this is a public
 * endpoint and is treated as one: nonce, honeypot, per-field sanitizing and
 * size limits, every eligibility rule re-checked server-side
 * (RsvpRepository::register()), and two abuse limits, each use reserved
 * atomically in the database under a hashed key (RsvpRepository::reserve():
 * no address is stored, and simultaneous requests cannot share one use):
 *
 *   per client   at most CLIENT_MAX submissions per CLIENT_WINDOW from one
 *                REMOTE_ADDR (forwarded headers are not trusted); more are
 *                refused with "please wait" and write nothing.
 *   per address  at most MAIL_MAX confirmation emails to one address per
 *                MAIL_WINDOW, site-wide; later registrations are still saved
 *                (mail_status 'throttled', shown to staff), the visitor's
 *                message is unchanged.
 *
 * Both fail closed: if a limit cannot be checked (lock or database error)
 * the submission is refused with "please wait", or — for a registration
 * already saved — the email is not sent (mail_status 'unchecked').
 *
 * The outcome crosses the redirect as a random one-time token whose result is
 * kept server-side for a few minutes — only when there is something to show
 * that a fixed word cannot say (a thank-you, or which fields to correct); the
 * URL carries nothing a visitor could forge into a success message. A saved
 * registration and a duplicate show the SAME neutral text, a full scope says
 * "full" to everyone, and the places left are never counted out exactly, so
 * the form never reveals whether an address is registered; neither promises
 * an email.
 */
final class RsvpForm {

	private const NONCE  = 'skm_rsvp_submit';
	private const ACTION = 'skm_rsvp';

	/** Query arg: the one-time outcome token. */
	public const TOKEN = 'skm_rsvp';

	/** Query arg: a date ('Y-m-d') to preselect in per-date scope. */
	public const DATE = 'skm_occ';

	private const TRANSIENT = 'skm_rsvp_o_';

	/**
	 * Outcomes that travel as a fixed word instead of a stored token, as
	 * word => [ code, reason ]. They protect nothing (forging one only shows
	 * an error or "full", which everyone is told anyway), so storing one per
	 * POST would only let anyone write wp_options rows.
	 */
	private const WORDS = [
		'check'   => [ RsvpRepository::INVALID, 'check' ],
		'expired' => [ RsvpRepository::INVALID, 'expired' ],
		'wait'    => [ RsvpRepository::INVALID, 'wait' ],
		'session' => [ RsvpRepository::INVALID, 'session' ],
		'closed'  => [ RsvpRepository::CLOSED, '' ],
		'full'    => [ RsvpRepository::FULL, '' ],
		'error'   => [ RsvpRepository::STORAGE_ERROR, '' ],
	];

	/** Longest accepted value, in characters, by what is submitted. */
	private const MAX_NAME  = 200;
	private const MAX_EMAIL = 200;
	private const MAX_LINE  = 500;
	private const MAX_TEXT  = 5000;

	/** Abuse limits (see the class comment). */
	private const CLIENT_MAX    = 10;
	private const CLIENT_WINDOW = 10 * MINUTE_IN_SECONDS;
	private const MAIL_MAX      = 3;
	private const MAIL_WINDOW   = DAY_IN_SECONDS;

	/** Up to this many places left, the form says "only a few places left". */
	private const FEW = 10;

	/** Dates listed at once in per-date scope; later dates appear as these pass. */
	private const MAX_DATES = 12;

	/** @var array<string,array|null> outcomes already read this request, by token */
	private static array $outcomes = [];

	private RsvpRepository $repo;
	private RsvpEligibility $eligibility;

	public function __construct( ?RsvpRepository $repo = null, ?RsvpEligibility $eligibility = null ) {
		$this->eligibility = $eligibility ?? new RsvpEligibility();
		$this->repo        = $repo ?? new RsvpRepository( $this->eligibility );
	}

	public function hooks(): void {
		add_action( 'template_redirect', [ $this, 'maybe_handle' ] );
	}

	/**
	 * The editor-defined questions for an event, normalized.
	 *
	 * Each answer is stored under its question's key, which depends on the
	 * label alone, never on the question's position, so reordering the
	 * questions never moves an answer to another question: sanitize_key() of
	 * the label, readable in the stored JSON (matching how TEC stored them);
	 * or, when that is empty (a label with no ASCII letter or digit, such as
	 * "Страна") or shared by different labels ("Phone", "Phone?"), 'q_' and a
	 * short hash of the label. A repeated identical label gets a numbered key.
	 * 'legacy' is the positional key ('field_N') that releases before 1.9
	 * gave a label without ASCII letters; see match_answers().
	 *
	 * @return array<int,array{key:string,legacy:string,label:string,type:string,required:bool,choices:array<int,string>}>
	 */
	public function fields_for( int $event_id ): array {
		$rows = Helpers::get_field( 'rsvp_fields', $event_id, [] );
		if ( ! is_array( $rows ) ) {
			return [];
		}
		$labels = [];
		$shared = [];
		foreach ( $rows as $i => $row ) {
			$label = trim( (string) ( $row['label'] ?? '' ) );
			if ( $label !== '' ) {
				$labels[ $i ] = $label;
				$shared[ sanitize_key( $label ) ][ $label ] = true;
			}
		}
		$out  = [];
		$seen = [];
		foreach ( $labels as $i => $label ) {
			$row     = $rows[ $i ];
			$base    = sanitize_key( $label );
			$key     = ( $base !== '' && count( $shared[ $base ] ) === 1 ) ? $base : 'q_' . substr( md5( $label ), 0, 8 );
			$seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
			$choices = [];
			if ( ! empty( $row['choices'] ) ) {
				foreach ( preg_split( '/\R/', (string) $row['choices'] ) as $c ) {
					$c = trim( $c );
					if ( $c !== '' ) {
						$choices[] = $c;
					}
				}
			}
			$out[] = [
				'key'      => $seen[ $key ] > 1 ? $key . '_' . $seen[ $key ] : $key,
				'legacy'   => $base === '' ? 'field_' . $i : '',
				'label'    => $label,
				'type'     => (string) ( $row['type'] ?? 'text' ),
				'required' => ! empty( $row['required'] ),
				'choices'  => $choices,
			];
		}
		return $out;
	}

	/**
	 * A stored registration's answers matched to the event's questions:
	 * 'by_key' by current question key, and 'other' — answers that match no
	 * current question (a renamed or removed one) — under their stored key,
	 * so staff still see them, under no question's label.
	 *
	 * An answer stored under a positional 'field_N' key (before 1.9) belongs
	 * to whatever question was N-th when it was saved. That is known only when
	 * the row was created after the event was last saved — the questions have
	 * not changed since — and then it is matched to the current N-th question.
	 * Otherwise it is an 'other' answer: never shown under a question it may
	 * not belong to.
	 *
	 * @param array<int,array> $fields fields_for( $event_id )
	 * @param object           $row    an RSVP table row
	 * @return array{by_key:array<string,string>, other:array<string,string>}
	 */
	public static function match_answers( int $event_id, array $fields, object $row ): array {
		$answers = json_decode( (string) ( $row->fields ?? '' ), true );
		$answers = is_array( $answers ) ? $answers : [];
		$post    = get_post( $event_id );
		// Both are site-local 'Y-m-d H:i:s' strings, so they compare as text.
		$current = $post && (string) ( $row->created_at ?? '' ) > (string) $post->post_modified;
		$by_key  = [];
		foreach ( $fields as $f ) {
			$k = $f['key'];
			if ( ! array_key_exists( $k, $answers ) && $current && $f['legacy'] !== '' ) {
				$k = $f['legacy'];
			}
			$by_key[ $f['key'] ] = ( array_key_exists( $k, $answers ) && is_scalar( $answers[ $k ] ) ) ? (string) $answers[ $k ] : '';
			unset( $answers[ $k ] );
		}
		$other = [];
		foreach ( $answers as $k => $v ) {
			if ( is_scalar( $v ) && (string) $v !== '' ) {
				$other[ (string) $k ] = (string) $v;
			}
		}
		return [ 'by_key' => $by_key, 'other' => $other ];
	}

	/** Handle a submitted form before anything is rendered, then redirect (303). */
	public function maybe_handle(): void {
		if ( ( $_POST['skm_rsvp_action'] ?? '' ) !== self::ACTION ) {
			return;
		}
		$post    = wp_unslash( $_POST );
		// REMOTE_ADDR only: a forwarded-for header is whatever the client says.
		$client  = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '';
		$outcome = $this->submit( is_array( $post ) ? $post : [], $client );
		$return  = is_string( $post['skm_rsvp_return'] ?? null ) ? $post['skm_rsvp_return'] : '';
		wp_safe_redirect( $this->redirect_url( $outcome, $return ), 303 );
		exit;
	}

	/**
	 * Process one submission (already unslashed). Mail and the
	 * skm_events_rsvp_created hook happen only after a confirmed save; the
	 * confirmation goes out only within the per-address mail limit.
	 *
	 * @param array<string,mixed> $post
	 * @param string              $client the web client's address, for the
	 *                                    per-client limit; '' = not a web client.
	 * @return array{code:string, event:int, date:string, reason:string, fields:list<string>, id:int}
	 */
	public function submit( array $post, string $client = '' ): array {
		$str      = static fn( string $k ): string => is_scalar( $post[ $k ] ?? null ) ? (string) $post[ $k ] : '';
		$event_id = absint( $str( 'skm_rsvp_event' ) );
		$outcome  = [
			'code'   => RsvpRepository::INVALID,
			'event'  => $event_id,
			'date'   => FieldStore::date( $str( 'skm_rsvp_date' ) ),
			'reason' => '',
			'fields' => [],
			'id'     => 0,
		];

		// Bots fill every field they find; humans never see this one.
		if ( $str( 'skm_rsvp_website' ) !== '' ) {
			return [ 'reason' => 'check' ] + $outcome;
		}
		// A page cached past the nonce lifetime lands here: ask to resubmit.
		if ( ! wp_verify_nonce( $str( '_skm_rsvp_nonce' ), self::NONCE . '_' . $event_id ) ) {
			return [ 'reason' => 'expired' ] + $outcome;
		}
		// Counted after the nonce: requests that fail it write nothing anyway.
		if ( $client !== '' && $this->repo->reserve( 'c', $client, self::CLIENT_MAX, self::CLIENT_WINDOW ) !== true ) {
			return [ 'reason' => 'wait' ] + $outcome;
		}

		$name    = sanitize_text_field( $str( 'skm_rsvp_name' ) );
		$email   = sanitize_email( $str( 'skm_rsvp_email' ) );
		$missing = [];
		$long    = [];
		if ( $name === '' ) {
			$missing[] = 'name';
		} elseif ( mb_strlen( $name ) > self::MAX_NAME ) {
			$long[] = 'name';
		}
		if ( mb_strlen( $email ) > self::MAX_EMAIL ) {
			$long[] = 'email';
		} elseif ( ! is_email( $email ) ) {
			$missing[] = 'email';
		}

		$answers = [];
		foreach ( $this->fields_for( $event_id ) as $f ) {
			$raw = $str( 'skm_rsvp_f_' . $f['key'] );
			$max = self::MAX_LINE;
			switch ( $f['type'] ) {
				case 'textarea':
					$val = sanitize_textarea_field( $raw );
					$max = self::MAX_TEXT;
					break;
				case 'email':
					$val = sanitize_email( $raw );
					break;
				case 'checkbox':
					$val = $raw !== '' ? 'yes' : '';
					break;
				case 'select':
					// Never trust a posted option — only accept a configured choice.
					$val = in_array( $raw, $f['choices'], true ) ? $raw : '';
					break;
				default:
					$val = sanitize_text_field( $raw );
			}
			// A browser counts a line break as one character against maxlength
			// but submits it as CR LF.
			if ( mb_strlen( str_replace( "\r\n", "\n", $val ) ) > $max ) {
				$long[] = 'f_' . $f['key'];
			} elseif ( $f['required'] && $val === '' ) {
				$missing[] = 'f_' . $f['key'];
			}
			$answers[ $f['key'] ] = $val;
		}
		// Refused, never cut short: nothing over-long is stored or mailed.
		if ( $long ) {
			return [ 'reason' => 'long', 'fields' => $long ] + $outcome;
		}
		if ( $missing ) {
			return [ 'reason' => 'fields', 'fields' => $missing ] + $outcome;
		}

		$r = $this->repo->register( $event_id, $outcome['date'], $name, $email, $answers );
		$outcome['code']   = $r['result'];
		$outcome['reason'] = (string) ( $r['reason'] ?? '' );
		if ( $r['result'] !== RsvpRepository::SAVED ) {
			return $outcome;
		}

		$id            = (int) $r['id'];
		$outcome['id'] = $id;
		if ( ! Helpers::get_field( 'rsvp_send_confirmation', $event_id, true ) ) {
			$this->repo->set_mail_status( $id, RsvpRepository::MAIL_DISABLED );
		} elseif ( ( $allowed = $this->repo->reserve( 'm', strtolower( $email ), self::MAIL_MAX, self::MAIL_WINDOW ) ) !== true ) {
			// Saved all the same; the visitor's message never mentions email.
			$this->repo->set_mail_status( $id, $allowed === false ? RsvpRepository::MAIL_THROTTLED : RsvpRepository::MAIL_UNCHECKED );
		} else {
			$sent = ( new RsvpMailer() )->send_confirmation( $event_id, $name, $email, $answers, $r['occurrence_key'] );
			$this->repo->set_mail_status( $id, $sent ? RsvpRepository::MAIL_SENT : RsvpRepository::MAIL_FAILED );
		}

		/**
		 * Fires after an RSVP is stored (a new registration, or a canceled one
		 * re-registered). Never fires for a duplicate or a failed save.
		 *
		 * @param int    $rsvp_id        Row id in the RSVP table.
		 * @param int    $event_id       Event the RSVP belongs to.
		 * @param string $email          Registrant email.
		 * @param string $occurrence_key "{event_id}:{Y-m-d}" in per-date scope, else ''.
		 */
		do_action( 'skm_events_rsvp_created', $id, $event_id, strtolower( $email ), $r['occurrence_key'] );
		return $outcome;
	}

	/**
	 * Name the outcome with a fixed word (see WORDS) or, when it has more to
	 * show — a thank-you, or which fields to correct — store it under a
	 * random one-time token, and build the URL to send the visitor back to:
	 * the page the form was on (same site only), else the event. A stored
	 * outcome holds no personal data (no name, address, answer or row id).
	 */
	public function redirect_url( array $outcome, string $return = '' ): string {
		$token = self::word( $outcome );
		if ( $token === '' ) {
			$token = wp_generate_password( 32, false );
			$keep  = array_intersect_key( $outcome, array_flip( [ 'code', 'event', 'date', 'reason', 'fields' ] ) );
			set_transient( self::TRANSIENT . $token, $keep, 15 * MINUTE_IN_SECONDS );
		}

		$event_id = (int) $outcome['event'];
		$fallback = ( $event_id > 0 && get_permalink( $event_id ) ) ? (string) get_permalink( $event_id ) : home_url( '/' );
		$url      = wp_validate_redirect( esc_url_raw( strtok( $return, '#' ) ?: '' ), $fallback );
		$url      = remove_query_arg( [ self::TOKEN, self::DATE ], $url );
		$args     = [ self::TOKEN => $token ];
		if ( $outcome['date'] !== '' ) {
			$args[ self::DATE ] = $outcome['date'];
		}
		// No #fragment: browsers skip autofocus when the URL targets an
		// element, and autofocus is what moves focus (and the view) to the
		// outcome notice without JavaScript.
		return add_query_arg( $args, $url );
	}

	/** Render the component for an event. Returns '' when registration does not apply. */
	public function render( int $event_id ): string {
		$e = $this->eligibility->event( $event_id );
		if ( $e['state'] === RsvpEligibility::NOT_APPLICABLE ) {
			return '';
		}
		if ( class_exists( \SkmEvents\Frontend\Assets::class ) && method_exists( \SkmEvents\Frontend\Assets::class, 'enqueue' ) ) {
			\SkmEvents\Frontend\Assets::enqueue();
		}

		$outcome = $this->outcome( $event_id );
		$heading = 'skm-rsvp-' . $event_id . '-title';
		$body    = $this->body( $event_id, $e, $outcome );

		return '<section class="skm-rsvp" id="skm-rsvp-' . esc_attr( (string) $event_id ) . '" aria-labelledby="' . esc_attr( $heading ) . '">'
			. '<h2 class="skm-rsvp-heading" id="' . esc_attr( $heading ) . '">' . esc_html__( 'Register for this event', 'skm-events' ) . '</h2>'
			. $this->notice( $event_id, $outcome )
			. $body
			. '</section>';
	}

	// ------------------------------------------------------------ internals

	/** The fixed word for an outcome, or '' when it needs a stored token. */
	private static function word( array $o ): string {
		if ( in_array( $o['code'], [ RsvpRepository::SAVED, RsvpRepository::DUPLICATE ], true ) || ! empty( $o['fields'] ) ) {
			return '';
		}
		foreach ( self::WORDS as $word => [ $code, $reason ] ) {
			if ( $code === $o['code'] && ( $code !== RsvpRepository::INVALID || $reason === $o['reason'] ) ) {
				return $word;
			}
		}
		return 'check';
	}


	/** The state message or the form. */
	private function body( int $event_id, array $e, ?array $outcome ): string {
		switch ( $e['state'] ) {
			case RsvpEligibility::CANCELED:
				return $this->state( 'is-canceled', __( 'Registration is closed because this event has been canceled.', 'skm-events' ) );
			case RsvpEligibility::POSTPONED:
				return $this->state( 'is-postponed', __( 'Registration is paused because this event has been postponed.', 'skm-events' ) );
			case RsvpEligibility::NOT_YET_OPEN:
				return $this->state(
					'is-not-open',
					sprintf(
						/* translators: %s: date and time registration opens */
						__( 'Registration opens %s.', 'skm-events' ),
						RsvpMailer::when( $e['opens'], null, false )
					)
				);
			case RsvpEligibility::OPEN:
				break;
			default:
				return $this->state( 'is-closed skm-rsvp-closed', __( 'Registration for this event is closed.', 'skm-events' ) );
		}

		$cap    = $this->repo->capacity( $event_id );
		$counts = $cap > 0 ? $this->repo->counts_by_scope( $event_id ) : [];
		$saved  = $outcome !== null && in_array( $outcome['code'], [ RsvpRepository::SAVED, RsvpRepository::DUPLICATE ], true );

		if ( $e['scope'] === RsvpEligibility::SCOPE_EVENT ) {
			// The visitor just registered: the notice is the whole answer.
			if ( $saved ) {
				return '';
			}
			$left = $this->left( $cap, $counts, '' );
			if ( $left === 0 ) {
				return $this->state( 'is-full skm-rsvp-full', $this->full_message( $event_id ) );
			}
			return $this->form( $event_id, $e, $left, $outcome );
		}

		// Per date: the form stays, so another date can be chosen.
		$open = false;
		foreach ( $e['sessions'] as $s ) {
			$open = $open || $this->left( $cap, $counts, $s['key'] ) !== 0;
		}
		if ( ! $open ) {
			return $this->state( 'is-full skm-rsvp-full', $this->full_message( $event_id ) );
		}
		return $this->form( $event_id, $e, null, $outcome, $cap, $counts );
	}

	/**
	 * Whether to say "only a few places left". Never an exact count: one that
	 * changes with each registration would tell anyone who submits an
	 * address and compares the page whether that address was already
	 * registered (a duplicate takes no place).
	 */
	private static function few( ?int $left ): bool {
		return $left !== null && $left > 0 && $left <= self::FEW;
	}

	/** Places left in a scope: null = unlimited or unknown (a failed count never claims "full"). */
	private function left( int $cap, ?array $counts, string $key ): ?int {
		if ( $cap <= 0 || $counts === null ) {
			return null;
		}
		return max( 0, $cap - ( $counts[ $key ]['confirmed'] ?? 0 ) );
	}

	private function full_message( int $event_id ): string {
		$msg = trim( (string) Helpers::get_field( 'rsvp_full_message', $event_id, '' ) );
		return $msg !== '' ? $msg : __( 'This event is full.', 'skm-events' );
	}

	private function state( string $class, string $message ): string {
		return '<p class="skm-rsvp-state ' . esc_attr( $class ) . '">' . esc_html( $message ) . '</p>';
	}

	/**
	 * The outcome of this visitor's submission, read once from its token (and
	 * remembered for the rest of the request), or null.
	 */
	private function outcome( int $event_id ): ?array {
		$token = isset( $_GET[ self::TOKEN ] ) && is_string( $_GET[ self::TOKEN ] )
			? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET[ self::TOKEN ] ) )
			: '';
		if ( isset( self::WORDS[ $token ] ) ) {
			// The date a word refers to ("that date is now full") is ?skm_occ.
			$date = isset( $_GET[ self::DATE ] ) && is_string( $_GET[ self::DATE ] ) ? FieldStore::date( wp_unslash( $_GET[ self::DATE ] ) ) : '';
			return [ 'code' => self::WORDS[ $token ][0], 'event' => $event_id, 'date' => $date, 'reason' => self::WORDS[ $token ][1], 'fields' => [], 'id' => 0 ];
		}
		if ( strlen( $token ) !== 32 ) {
			return null;
		}
		if ( ! array_key_exists( $token, self::$outcomes ) ) {
			$stored = get_transient( self::TRANSIENT . $token );
			delete_transient( self::TRANSIENT . $token );
			self::$outcomes[ $token ] = is_array( $stored ) ? $stored : null;
		}
		$o = self::$outcomes[ $token ];
		return ( $o !== null && (int) ( $o['event'] ?? 0 ) === $event_id ) ? $o : null;
	}

	/** The notice for an outcome; focused on load so it is announced and seen. */
	private function notice( int $event_id, ?array $o ): string {
		if ( $o === null ) {
			return '';
		}
		$code = (string) $o['code'];
		if ( $code === RsvpRepository::SAVED || $code === RsvpRepository::DUPLICATE ) {
			$what = wp_strip_all_tags( get_the_title( $event_id ) );
			$occ  = $o['date'] !== '' ? RsvpEligibility::occurrence_on( $event_id, (string) $o['date'] ) : null;
			$msg  = $occ !== null
				/* translators: 1: event title, 2: date */
				? sprintf( __( 'Thank you — your registration for %1$s on %2$s has been received.', 'skm-events' ), $what, RsvpMailer::when( $occ->start, $occ->end, $occ->all_day ) )
				/* translators: %s: event title */
				: sprintf( __( 'Thank you — your registration for %s has been received.', 'skm-events' ), $what );
			return '<div class="skm-rsvp-notice is-success" role="status" tabindex="-1" autofocus><p>' . esc_html( $msg ) . '</p></div>';
		}

		switch ( $code ) {
			case RsvpRepository::FULL:
				// Said to everyone, registered or not (see RsvpRepository::register()).
				$msg = ( $o['date'] !== ''
					? __( 'Sorry, that date is now full. Please choose another date.', 'skm-events' )
					: $this->full_message( $event_id ) )
					. ' ' . __( 'If you registered earlier, your place is unaffected.', 'skm-events' );
				break;
			case RsvpRepository::CLOSED:
				$msg = __( 'Sorry, registration for this event is closed.', 'skm-events' );
				break;
			case RsvpRepository::STORAGE_ERROR:
				$msg = __( 'Sorry — your registration could not be saved. Please try again in a moment.', 'skm-events' );
				break;
			default: // invalid
				$msg = $this->invalid_message( $event_id, $o );
		}
		return '<div class="skm-rsvp-notice is-error" role="alert" tabindex="-1" autofocus><p>' . esc_html( $msg ) . '</p></div>';
	}

	private function invalid_message( int $event_id, array $o ): string {
		switch ( $o['reason'] ) {
			case 'expired':
				return __( 'The form had expired. Please fill it in and submit it again.', 'skm-events' );
			case 'wait':
				return __( 'Too many attempts. Please wait a few minutes, then submit the form again.', 'skm-events' );
			case 'session':
				return __( 'Please choose one of the dates listed.', 'skm-events' );
			case 'fields':
			case 'long':
				$labels = [];
				foreach ( (array) $o['fields'] as $key ) {
					$labels[] = $this->label( $event_id, (string) $key );
				}
				if ( $labels ) {
					return $o['reason'] === 'long'
						/* translators: %s: comma-separated field labels */
						? sprintf( __( 'Some answers are too long. Please shorten: %s.', 'skm-events' ), implode( ', ', $labels ) )
						/* translators: %s: comma-separated field labels */
						: sprintf( __( 'Please fill in: %s.', 'skm-events' ), implode( ', ', $labels ) );
				}
		}
		return __( 'Please check the form and try again.', 'skm-events' );
	}

	/** Label for a field id used in an outcome: 'name', 'email' or 'f_{key}'. */
	private function label( int $event_id, string $key ): string {
		if ( $key === 'name' ) {
			return __( 'Full name', 'skm-events' );
		}
		if ( $key === 'email' ) {
			return __( 'Email (a valid address)', 'skm-events' );
		}
		foreach ( $this->fields_for( $event_id ) as $f ) {
			if ( 'f_' . $f['key'] === $key ) {
				return $f['label'];
			}
		}
		return $key;
	}

	/**
	 * The form itself.
	 *
	 * @param int|null   $left   places left (whole-event scope), null = not shown
	 * @param array|null $counts per-scope counts (per-date scope)
	 */
	private function form( int $event_id, array $e, ?int $left, ?array $outcome, int $cap = 0, ?array $counts = [] ): string {
		$id      = 'skm-rsvp-' . $event_id;
		$invalid = array_flip( $outcome !== null ? (array) $outcome['fields'] : [] );
		$bad     = static fn( string $k ): string => isset( $invalid[ $k ] ) ? ' aria-invalid="true"' : '';

		// Preselect: the date just submitted, else ?skm_occ, else the only date.
		$chosen = $outcome !== null ? (string) $outcome['date'] : '';
		if ( $chosen === '' && isset( $_GET[ self::DATE ] ) && is_string( $_GET[ self::DATE ] ) ) {
			$chosen = FieldStore::date( wp_unslash( $_GET[ self::DATE ] ) );
		}
		if ( count( $e['sessions'] ) === 1 ) {
			$chosen = $e['sessions'][0]['date'];
		}

		// List the next MAX_DATES dates, not every date to the recurrence
		// horizon (365 radios for a daily class): continue past full dates
		// until one with room is listed, and always keep the chosen date. Any
		// open date is still accepted on submit (RsvpEligibility::check()).
		$dates = [];
		$room  = false;
		$more  = false;
		foreach ( $e['sessions'] as $s ) {
			$s_left = $this->left( $cap, $counts, $s['key'] );
			if ( count( $dates ) >= self::MAX_DATES && $room && $s['date'] !== $chosen ) {
				$more = true;
				continue;
			}
			$dates[] = $s + [ 'left' => $s_left ];
			$room    = $room || $s_left !== 0;
		}

		ob_start();
		?>
		<form class="skm-rsvp-form" method="post" action="<?php echo esc_url( (string) get_permalink( $event_id ) ); ?>">
			<?php if ( self::few( $left ) ) : ?>
				<p class="skm-rsvp-remaining"><?php esc_html_e( 'Only a few places left.', 'skm-events' ); ?></p>
			<?php endif; ?>
			<p class="skm-rsvp-required-note" id="<?php echo esc_attr( $id . '-req' ); ?>">
				<?php esc_html_e( 'Fields marked * are required.', 'skm-events' ); ?>
			</p>

			<?php if ( $e['scope'] === RsvpEligibility::SCOPE_OCCURRENCE ) : ?>
				<fieldset class="skm-rsvp-sessions"<?php echo $outcome !== null && $outcome['reason'] === 'session' ? ' aria-invalid="true"' : ''; ?>>
					<legend><?php esc_html_e( 'Choose a date', 'skm-events' ); ?> <span class="skm-rsvp-req" aria-hidden="true">*</span></legend>
					<?php foreach ( $dates as $i => $s ) : ?>
						<?php
						$occ    = $s['occurrence'];
						$s_left = $s['left'];
						$full   = $s_left === 0;
						$opt    = $id . '-date-' . $i;
						?>
						<p class="skm-rsvp-session<?php echo $full ? ' is-full' : ''; ?>">
							<input type="radio" id="<?php echo esc_attr( $opt ); ?>" name="skm_rsvp_date" value="<?php echo esc_attr( $s['date'] ); ?>" required<?php echo $full ? ' disabled' : ''; ?><?php checked( ! $full && $chosen === $s['date'] ); ?> />
							<label for="<?php echo esc_attr( $opt ); ?>">
								<?php echo esc_html( RsvpMailer::when( $occ->start, $occ->end, $occ->all_day ) ); ?>
								<?php if ( $full ) : ?>
									<span class="skm-rsvp-session-note"><?php esc_html_e( '(full)', 'skm-events' ); ?></span>
								<?php elseif ( self::few( $s_left ) ) : ?>
									<span class="skm-rsvp-session-note"><?php esc_html_e( '(only a few places left)', 'skm-events' ); ?></span>
								<?php endif; ?>
							</label>
						</p>
					<?php endforeach; ?>
					<?php if ( $more ) : ?>
						<p class="skm-rsvp-more"><?php esc_html_e( 'Later dates are listed here as these dates pass.', 'skm-events' ); ?></p>
					<?php endif; ?>
				</fieldset>
			<?php endif; ?>

			<p class="skm-rsvp-field">
				<label for="<?php echo esc_attr( $id . '-name' ); ?>"><?php esc_html_e( 'Full name', 'skm-events' ); ?> <span class="skm-rsvp-req" aria-hidden="true">*</span></label>
				<input type="text" id="<?php echo esc_attr( $id . '-name' ); ?>" name="skm_rsvp_name" required aria-required="true" autocomplete="name" maxlength="<?php echo (int) self::MAX_NAME; ?>"<?php echo $bad( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attribute ?> />
			</p>
			<p class="skm-rsvp-field">
				<label for="<?php echo esc_attr( $id . '-email' ); ?>"><?php esc_html_e( 'Email', 'skm-events' ); ?> <span class="skm-rsvp-req" aria-hidden="true">*</span></label>
				<input type="email" id="<?php echo esc_attr( $id . '-email' ); ?>" name="skm_rsvp_email" required aria-required="true" autocomplete="email" maxlength="<?php echo (int) self::MAX_EMAIL; ?>"<?php echo $bad( 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attribute ?> />
			</p>

			<?php foreach ( $this->fields_for( $event_id ) as $f ) : ?>
				<?php
				$fid  = $id . '-f-' . $f['key'];
				$name = 'skm_rsvp_f_' . $f['key'];
				$req  = $f['required'] ? ' required aria-required="true"' : '';
				$req .= $bad( 'f_' . $f['key'] );
				?>
				<p class="skm-rsvp-field skm-rsvp-field--<?php echo esc_attr( $f['type'] ); ?>">
					<?php if ( $f['type'] === 'checkbox' ) : ?>
						<input type="checkbox" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1"<?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes ?> />
					<?php endif; ?>
					<label for="<?php echo esc_attr( $fid ); ?>">
						<?php echo esc_html( $f['label'] ); ?>
						<?php if ( $f['required'] ) : ?><span class="skm-rsvp-req" aria-hidden="true">*</span><?php endif; ?>
					</label>
					<?php if ( $f['type'] === 'textarea' ) : ?>
						<textarea id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3" maxlength="<?php echo (int) self::MAX_TEXT; ?>"<?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes ?>></textarea>
					<?php elseif ( $f['type'] === 'select' ) : ?>
						<select id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>"<?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes ?>>
							<option value=""><?php esc_html_e( '— Select —', 'skm-events' ); ?></option>
							<?php foreach ( $f['choices'] as $c ) : ?>
								<option value="<?php echo esc_attr( $c ); ?>"><?php echo esc_html( $c ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php elseif ( $f['type'] !== 'checkbox' ) : ?>
						<input type="<?php echo $f['type'] === 'email' ? 'email' : 'text'; ?>" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" maxlength="<?php echo (int) self::MAX_LINE; ?>"<?php echo $f['type'] === 'email' ? ' autocomplete="email"' : ''; ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes ?> />
					<?php endif; ?>
				</p>
			<?php endforeach; ?>

			<?php // Honeypot: off-screen rather than display:none, which some bots detect. ?>
			<p class="skm-rsvp-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;">
				<label for="<?php echo esc_attr( $id . '-website' ); ?>"><?php esc_html_e( 'Leave this field empty', 'skm-events' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $id . '-website' ); ?>" name="skm_rsvp_website" tabindex="-1" autocomplete="off" />
			</p>

			<input type="hidden" name="skm_rsvp_action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="skm_rsvp_event" value="<?php echo esc_attr( (string) $event_id ); ?>" />
			<input type="hidden" name="skm_rsvp_return" value="<?php echo esc_attr( $this->current_url() ); ?>" />
			<?php wp_nonce_field( self::NONCE . '_' . $event_id, '_skm_rsvp_nonce', false ); ?>

			<p class="skm-rsvp-submit">
				<button type="submit"><?php esc_html_e( 'Register', 'skm-events' ); ?></button>
			</p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/** The page being rendered, so the visitor returns to it; '' outside a web request. */
	private function current_url(): string {
		if ( empty( $_SERVER['HTTP_HOST'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		$url = ( is_ssl() ? 'https://' : 'http://' ) . wp_unslash( $_SERVER['HTTP_HOST'] ) . wp_unslash( $_SERVER['REQUEST_URI'] );
		// The redirect handler accepts only this site's host (wp_validate_redirect).
		return remove_query_arg( [ self::TOKEN, self::DATE ], esc_url_raw( $url ) );
	}
}
