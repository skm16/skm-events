<?php
declare( strict_types = 1 );

namespace SkmEvents\Rsvp;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Admin screen: view RSVPs per event (and per date), cancel them, export CSV.
 *
 * This replaces the attendee list Event Tickets provided. Export matters as much
 * as the list — sites use the attendee report to build door lists, and the
 * data is PII, so it stays behind capability checks and nonces. Acting on one
 * event's attendees also needs permission to edit THAT event.
 */
final class RsvpAdmin {

	private const CAP        = 'edit_others_posts';
	private const PAGE       = 'skm-events-rsvps';
	private const EXPORT_ACT = 'skm_rsvp_export';
	private const CANCEL_ACT = 'skm_rsvp_cancel';

	/** Session filter value meaning "whole-event rows" (occurrence_key ''). */
	private const WHOLE = 'whole';

	private RsvpRepository $repo;

	/** @var array<string,string> session labels by occurrence_key, per request */
	private array $labels = [];

	public function __construct( ?RsvpRepository $repo = null ) {
		$this->repo = $repo ?? new RsvpRepository();
	}

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_post_' . self::EXPORT_ACT, [ $this, 'export' ] );
		add_action( 'admin_post_' . self::CANCEL_ACT, [ $this, 'handle_cancel' ] );
	}

	public function menu(): void {
		add_submenu_page(
			'edit.php?post_type=skm_event',
			__( 'RSVPs', 'skm-events' ),
			__( 'RSVPs', 'skm-events' ),
			self::CAP,
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	/**
	 * Cancel one registration as the current user. Requires the screen's
	 * capability AND edit rights on the registration's own event (read from
	 * the row, never from the request).
	 *
	 * @return string 'canceled' | 'already' | 'not_found' | 'forbidden' | RsvpRepository::STORAGE_ERROR
	 */
	public function cancel_rsvp( int $id ): string {
		if ( ! current_user_can( self::CAP ) ) {
			return 'forbidden';
		}
		try {
			$row = $this->repo->get( $id );
		} catch ( \RuntimeException $e ) {
			return RsvpRepository::STORAGE_ERROR;
		}
		if ( $row === null ) {
			return 'not_found';
		}
		if ( ! current_user_can( 'edit_post', (int) $row->event_id ) ) {
			return 'forbidden';
		}
		return $this->repo->cancel( $id );
	}

	/** admin-post handler for the per-row Cancel button. */
	public function handle_cancel(): void {
		$id = isset( $_POST['rsvp'] ) ? absint( $_POST['rsvp'] ) : 0;
		check_admin_referer( self::CANCEL_ACT . '_' . $id );
		$code = $this->cancel_rsvp( $id );
		if ( $code === 'forbidden' ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ), '', [ 'response' => 403 ] );
		}
		$back = [
			'post_type'    => 'skm_event',
			'page'         => self::PAGE,
			'event'        => isset( $_POST['event'] ) ? absint( $_POST['event'] ) : 0,
			'session'      => isset( $_POST['session'] ) ? sanitize_text_field( wp_unslash( $_POST['session'] ) ) : '',
			'skm_rsvp_msg' => $code,
		];
		wp_safe_redirect( add_query_arg( array_filter( $back ), admin_url( 'edit.php' ) ) );
		exit;
	}

	/** Events that have at least one RSVP, plus any with RSVP enabled. */
	private function events_with_rsvps(): array {
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT DISTINCT event_id FROM ' . RsvpTable::table_name() . ' ORDER BY event_id DESC' );

		$enabled = get_posts( [
			'post_type'      => 'skm_event',
			'post_status'    => [ 'publish', 'draft', 'future', 'private' ],
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => 'rsvp_enabled',
			'meta_value'     => '1',
		] );

		return array_values( array_unique( array_map( 'intval', array_merge( (array) $ids, $enabled ) ) ) );
	}

	/**
	 * How staff see a row's scope: "Whole event", the date's wording, or — when
	 * the schedule no longer has that date — "Session no longer scheduled".
	 */
	public function session_label( int $event_id, string $key ): string {
		if ( $key === '' ) {
			return __( 'Whole event', 'skm-events' );
		}
		if ( ! isset( $this->labels[ $key ] ) ) {
			$date = (string) substr( $key, (int) strpos( $key, ':' ) + 1 );
			$occ  = RsvpEligibility::occurrence_on( $event_id, $date );
			$this->labels[ $key ] = $occ !== null
				? RsvpMailer::when( $occ->start, $occ->end, $occ->all_day )
				/* translators: %s: Y-m-d date */
				: sprintf( __( 'Session no longer scheduled: %s', 'skm-events' ), $date );
		}
		return $this->labels[ $key ];
	}

	/** Map the session filter to repository terms: null = all, '' = whole event, else a key. */
	private function selected_key( int $event_id, string $session ): ?string {
		if ( $session === self::WHOLE ) {
			return '';
		}
		if ( $session !== '' && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $session ) ) {
			return $event_id . ':' . $session;
		}
		return null;
	}

	private function mail_label( string $status ): string {
		switch ( $status ) {
			case RsvpRepository::MAIL_SENT:
				return __( 'Sent', 'skm-events' );
			case RsvpRepository::MAIL_FAILED:
				return __( 'Failed', 'skm-events' );
			case RsvpRepository::MAIL_DISABLED:
				return __( 'Off', 'skm-events' );
			case RsvpRepository::MAIL_THROTTLED:
				return __( 'Not sent (daily limit for this address)', 'skm-events' );
			case RsvpRepository::MAIL_UNCHECKED:
				return __( 'Not sent (the daily limit could not be checked)', 'skm-events' );
		}
		return '—';
	}

	private function message( string $code ): array {
		switch ( $code ) {
			case 'canceled':
				return [ 'success', __( 'Registration canceled. Its place is free again.', 'skm-events' ) ];
			case 'already':
				return [ 'info', __( 'That registration was already canceled. Nothing changed.', 'skm-events' ) ];
			case 'not_found':
				return [ 'warning', __( 'That registration no longer exists.', 'skm-events' ) ];
			case RsvpRepository::STORAGE_ERROR:
				return [ 'error', __( 'The registration could not be canceled because of a database error. Please try again.', 'skm-events' ) ];
		}
		return [ '', '' ];
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ), '', [ 'response' => 403 ] );
		}

		$events   = RsvpTable::exists() ? $this->events_with_rsvps() : [];
		$event_id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : ( $events[0] ?? 0 );
		$session  = isset( $_GET['session'] ) ? sanitize_text_field( wp_unslash( $_GET['session'] ) ) : '';
		[ $msg_type, $msg ] = $this->message( isset( $_GET['skm_rsvp_msg'] ) ? sanitize_key( wp_unslash( $_GET['skm_rsvp_msg'] ) ) : '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RSVPs', 'skm-events' ); ?></h1>

			<?php if ( $msg !== '' ) : ?>
				<div class="notice notice-<?php echo esc_attr( $msg_type ); ?> is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! RsvpTable::exists() ) : ?>
				<div class="notice notice-error"><p>
					<?php esc_html_e( 'The RSVP table is missing. Deactivate and reactivate SKM Events to create it.', 'skm-events' ); ?>
				</p></div>
				</div>
				<?php
				return;
			endif;
			?>

			<?php if ( ! $events ) : ?>
				<p><?php esc_html_e( 'No events have RSVPs enabled yet. Turn on RSVP under an event\'s RSVP tab.', 'skm-events' ); ?></p>
			<?php else : ?>
				<?php
				$per_date = RsvpEligibility::scope( $event_id ) === RsvpEligibility::SCOPE_OCCURRENCE;
				$counts   = $this->repo->counts_by_scope( $event_id );
				$key      = $this->selected_key( $event_id, $session );
				$rows     = $this->repo->for_event( $event_id, $key );
				$cap      = $this->repo->capacity( $event_id );
				$fields   = ( new RsvpForm() )->fields_for( $event_id );
				$can_edit = current_user_can( 'edit_post', $event_id );
				?>
				<form method="get" style="margin:1em 0;">
					<input type="hidden" name="post_type" value="skm_event" />
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
					<label for="skm-rsvp-event"><?php esc_html_e( 'Event:', 'skm-events' ); ?></label>
					<select id="skm-rsvp-event" name="event">
						<?php foreach ( $events as $id ) : ?>
							<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $id, $event_id ); ?>>
								<?php echo esc_html( get_the_title( $id ) ?: sprintf( '#%d', $id ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<?php if ( $counts ) : ?>
						<label for="skm-rsvp-session"><?php esc_html_e( 'Date:', 'skm-events' ); ?></label>
						<select id="skm-rsvp-session" name="session">
							<option value=""><?php esc_html_e( 'All', 'skm-events' ); ?></option>
							<?php foreach ( $counts as $k => $c ) : ?>
								<?php $value = $k === '' ? self::WHOLE : (string) substr( $k, (int) strpos( $k, ':' ) + 1 ); ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $session ); ?>>
									<?php
									echo esc_html( sprintf(
										/* translators: 1: session label, 2: confirmed count */
										__( '%1$s — %2$d confirmed', 'skm-events' ),
										$this->session_label( $event_id, (string) $k ),
										$c['confirmed']
									) );
									?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<button class="button"><?php esc_html_e( 'Show', 'skm-events' ); ?></button>
				</form>

				<?php if ( $rows === null || $counts === null ) : ?>
					<div class="notice notice-error inline"><p><?php esc_html_e( 'The registrations could not be read from the database. Reload the page to try again.', 'skm-events' ); ?></p></div>
				<?php else : ?>
					<?php
					$matched   = array_map( static fn( $r ) => RsvpForm::match_answers( $event_id, $fields, $r ), $rows );
					$has_other = (bool) array_filter( array_column( $matched, 'other' ) );
					?>
					<p>
						<?php esc_html_e( 'Registration applies to:', 'skm-events' ); ?>
						<strong><?php echo esc_html( $per_date ? __( 'each date separately', 'skm-events' ) : __( 'the whole event', 'skm-events' ) ); ?></strong>.
						<?php if ( $cap > 0 ) : ?>
							<?php
							echo esc_html( sprintf(
								/* translators: %d: capacity */
								$per_date ? __( 'Capacity %d per date.', 'skm-events' ) : __( 'Capacity %d.', 'skm-events' ),
								$cap
							) );
							?>
						<?php endif; ?>
						<?php
						$shown_confirmed = 0;
						foreach ( $rows as $r ) {
							$shown_confirmed += $r->status === RsvpRepository::STATUS_CONFIRMED ? 1 : 0;
						}
						echo esc_html( sprintf(
							/* translators: 1: confirmed count, 2: record count */
							__( 'Showing %1$d confirmed of %2$d records.', 'skm-events' ),
							$shown_confirmed,
							count( $rows )
						) );
						?>
					</p>

					<p>
						<a class="button" href="<?php echo esc_url( wp_nonce_url(
							add_query_arg( array_filter( [ 'action' => self::EXPORT_ACT, 'event' => $event_id, 'session' => $session ] ), admin_url( 'admin-post.php' ) ),
							self::EXPORT_ACT
						) ); ?>"><?php esc_html_e( 'Export CSV', 'skm-events' ); ?></a>
					</p>

					<table class="widefat striped">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Name', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Email', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Date', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'skm-events' ); ?></th>
								<?php foreach ( $fields as $f ) : ?>
									<th scope="col"><?php echo esc_html( $f['label'] ); ?></th>
								<?php endforeach; ?>
								<?php if ( $has_other ) : ?>
									<th scope="col"><?php esc_html_e( 'Other answers', 'skm-events' ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Registered', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Updated', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Email sent', 'skm-events' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Source', 'skm-events' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'skm-events' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( ! $rows ) : ?>
								<tr><td colspan="<?php echo esc_attr( (string) ( 9 + count( $fields ) ) ); ?>">
									<?php esc_html_e( 'No RSVPs yet.', 'skm-events' ); ?>
								</td></tr>
							<?php endif; ?>
							<?php foreach ( $rows as $i => $r ) : ?>
								<?php $answers = $matched[ $i ]; ?>
								<tr>
									<td><?php echo esc_html( (string) $r->full_name ); ?></td>
									<td><a href="mailto:<?php echo esc_attr( (string) $r->email ); ?>"><?php echo esc_html( (string) $r->email ); ?></a></td>
									<td><?php echo esc_html( $this->session_label( $event_id, (string) $r->occurrence_key ) ); ?></td>
									<td><?php echo esc_html( $r->status === RsvpRepository::STATUS_CANCELLED ? __( 'canceled', 'skm-events' ) : (string) $r->status ); ?></td>
									<?php foreach ( $fields as $f ) : ?>
										<td><?php echo esc_html( $answers['by_key'][ $f['key'] ] ); ?></td>
									<?php endforeach; ?>
									<?php if ( $has_other ) : ?>
										<td><?php echo implode( '<br>', array_map( 'esc_html', self::other_lines( $answers['other'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- each line escaped ?></td>
									<?php endif; ?>
									<td><?php echo esc_html( (string) $r->created_at ); ?></td>
									<td><?php echo esc_html( (string) ( $r->updated_at ?? '' ) ); ?></td>
									<td><?php echo esc_html( $this->mail_label( (string) ( $r->mail_status ?? '' ) ) ); ?></td>
									<td><?php echo esc_html( (string) $r->source ); ?></td>
									<td>
										<?php if ( $can_edit && $r->status !== RsvpRepository::STATUS_CANCELLED ) : ?>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="<?php echo esc_attr( self::CANCEL_ACT ); ?>" />
												<input type="hidden" name="rsvp" value="<?php echo esc_attr( (string) $r->id ); ?>" />
												<input type="hidden" name="event" value="<?php echo esc_attr( (string) $event_id ); ?>" />
												<input type="hidden" name="session" value="<?php echo esc_attr( $session ); ?>" />
												<?php wp_nonce_field( self::CANCEL_ACT . '_' . (int) $r->id ); ?>
												<button type="submit" class="button button-small" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: attendee name */ __( 'Cancel registration of %s', 'skm-events' ), (string) $r->full_name ) ); ?>"><?php esc_html_e( 'Cancel', 'skm-events' ); ?></button>
											</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The CSV rows for an event (optionally one session), header first; null
	 * when the read failed. Public so it can be tested without streaming.
	 * Values are as stored: write_csv() guards them against formulas. An
	 * 'other_answers' column is added when a row has answers that match no
	 * current question (RsvpForm::match_answers()).
	 *
	 * @return list<list<string>>|null
	 */
	public function csv_rows( int $event_id, string $session = '' ): ?array {
		$rows = $this->repo->for_event( $event_id, $this->selected_key( $event_id, $session ) );
		if ( $rows === null ) {
			return null;
		}
		$fields  = ( new RsvpForm() )->fields_for( $event_id );
		$matched = array_map( static fn( $r ) => RsvpForm::match_answers( $event_id, $fields, $r ), $rows );
		$other   = (bool) array_filter( array_column( $matched, 'other' ) );
		$header  = [ 'name', 'email', 'date', 'status', 'registered', 'updated', 'email_sent', 'source' ];
		foreach ( $fields as $f ) {
			$header[] = $f['label'];
		}
		if ( $other ) {
			$header[] = 'other_answers';
		}
		$out = [ $header ];
		foreach ( $rows as $i => $r ) {
			$line = [
				(string) $r->full_name,
				(string) $r->email,
				$this->session_label( $event_id, (string) $r->occurrence_key ),
				$r->status === RsvpRepository::STATUS_CANCELLED ? 'canceled' : (string) $r->status,
				(string) $r->created_at,
				(string) ( $r->updated_at ?? '' ),
				(string) ( $r->mail_status ?? '' ),
				(string) $r->source,
			];
			foreach ( $fields as $f ) {
				$line[] = $matched[ $i ]['by_key'][ $f['key'] ];
			}
			if ( $other ) {
				$line[] = implode( "\n", self::other_lines( $matched[ $i ]['other'] ) );
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Answers that match no current question, as "stored key: answer" lines.
	 *
	 * @param array<string,string> $other
	 * @return list<string>
	 */
	private static function other_lines( array $other ): array {
		$lines = [];
		foreach ( $other as $k => $v ) {
			$lines[] = $k . ': ' . $v;
		}
		return $lines;
	}

	/** Stream the selected event's (and session's) RSVPs as CSV. */
	public function export(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::EXPORT_ACT );

		$event_id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0;
		if ( ! current_user_can( 'edit_post', $event_id ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ), '', [ 'response' => 403 ] );
		}
		$session = isset( $_GET['session'] ) ? sanitize_text_field( wp_unslash( $_GET['session'] ) ) : '';
		$rows    = $this->csv_rows( $event_id, $session );
		if ( $rows === null ) {
			wp_die( esc_html__( 'The registrations could not be read from the database. Please try again.', 'skm-events' ) );
		}

		$slug = sanitize_title( get_the_title( $event_id ) ?: 'event' );
		$name = 'rsvps-' . $slug . ( $session !== '' ? '-' . sanitize_title( $session ) : '' ) . '-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );

		$out = fopen( 'php://output', 'w' );
		self::write_csv( $out, $rows );
		fclose( $out );
		exit;
	}

	/**
	 * Write rows as RFC 4180 CSV, the way spreadsheets read it:
	 *
	 * - UTF-8 with a byte-order mark; without it Excel reads the file in the
	 *   ANSI code page and garbles non-ASCII names and the dates' dashes.
	 * - Every cell — the header too, which carries editor-written question
	 *   labels — that starts with = + - @ tab or CR gets a leading ', so a
	 *   spreadsheet shows it as text instead of running it as a formula.
	 * - The empty escape character turns off PHP's backslash escape: with
	 *   it, a visitor's answer containing \" ended its cell early in a
	 *   spreadsheet and could start a new, unguarded cell with "=".
	 *
	 * @param resource           $handle
	 * @param list<list<string>> $rows
	 */
	public static function write_csv( $handle, array $rows ): void {
		fwrite( $handle, "\xEF\xBB\xBF" );
		foreach ( $rows as $line ) {
			$line = array_map( static fn( $v ): string => preg_match( '/^[=+\-@\t\r]/', (string) $v ) ? "'" . $v : (string) $v, $line );
			fputcsv( $handle, $line, ',', '"', '' );
		}
	}
}
