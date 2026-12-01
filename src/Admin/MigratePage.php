<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Migrate\Migrator;
use SkmEvents\Migrate\TecSource;

/**
 * Events -> Migrate from The Events Calendar. Reads TEC from this site's own
 * database, previews every change (dry run), then migrates in AJAX batches.
 * Safe to re-run. Every request is nonce- and manage_options-gated.
 */
final class MigratePage {

	private const CAP           = 'manage_options';
	private const SLUG          = 'skm-events-migrate';
	private const NONCE         = 'skm_events_migrate';
	private const ACTION        = 'skm_events_migrate';
	private const DONE_ACTION   = 'skm_events_migrate_done';
	private const DELETE_ACTION = 'skm_events_migrate_delete';
	private const BATCH         = 25;
	private const LAST_RUN      = 'skm_events_tec_last_run';
	private const COUNTERS      = [ 'created', 'updated', 'trashed', 'unchanged', 'skipped', 'errors' ];

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax_batch' ] );
		add_action( 'wp_ajax_' . self::DONE_ACTION, [ $this, 'ajax_done' ] );
		add_action( 'wp_ajax_' . self::DELETE_ACTION, [ $this, 'ajax_delete' ] );
	}

	public function menu(): void {
		add_submenu_page(
			'edit.php?post_type=skm_event',
			__( 'Migrate from The Events Calendar', 'skm-events' ),
			__( 'Migrate from TEC', 'skm-events' ),
			self::CAP,
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function assets( string $hook ): void {
		if ( strpos( $hook, self::SLUG ) === false ) {
			return;
		}
		wp_enqueue_script( 'skm-events-migrate', SKM_EVENTS_URL . 'assets/js/migrate.js', [], SKM_EVENTS_VERSION, true );
		wp_localize_script( 'skm-events-migrate', 'SKM_MIGRATE', [
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( self::NONCE ),
			'action'       => self::ACTION,
			'doneAction'   => self::DONE_ACTION,
			'deleteAction' => self::DELETE_ACTION,
			'batch'        => self::BATCH,
			'phases'       => Migrator::PHASES,
			'i18n'         => [
				'confirmRun'    => __( 'Migrate now? Items that changed in The Events Calendar will be created, updated or moved to the trash, as previewed.', 'skm-events' ),
				'confirmDelete' => __( 'Permanently delete every event migrated from this source? Hand-created events, events migrated from another site, and migrated venues, organizers, series and categories are not touched.', 'skm-events' ),
			],
		] );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ) );
		}
		$source = TecSource::for_site();
		echo '<div class="wrap"><h1>' . esc_html__( 'Migrate from The Events Calendar', 'skm-events' ) . '</h1>';

		try {
			if ( ! $source->is_available() ) {
				echo '<div class="notice notice-info"><p>' . esc_html__( 'No The Events Calendar events were found in this site\'s database, so there is nothing to migrate.', 'skm-events' ) . '</p></div></div>';
				return;
			}
			$this->render_source( $source );
			$warning = ( new Migrator( $source ) )->post_cutover_warning();
		} catch ( \RuntimeException $e ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $e->getMessage() ) . '</p></div></div>';
			return;
		}
		$this->render_last_run();
		?>
		<h2><?php esc_html_e( 'Run', 'skm-events' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Preview first: it reports exactly what a migration would create, update or trash, and writes nothing. Migrating is safe to repeat; items are matched to their source and never duplicated, and each one is written completely or not at all. Hand-created events are never touched.', 'skm-events' ); ?></p>
		<?php if ( $warning !== '' ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $warning ); ?></p></div>
		<?php endif; ?>
		<p>
			<button type="button" class="button button-secondary" id="skm-preview"><?php esc_html_e( 'Preview changes', 'skm-events' ); ?></button>
			<button type="button" class="button button-primary" id="skm-run"><?php esc_html_e( 'Migrate', 'skm-events' ); ?></button>
			<button type="button" class="button button-link-delete" id="skm-delete" style="float:right;"><?php esc_html_e( 'Delete all migrated events', 'skm-events' ); ?></button>
		</p>
		<div id="skm-progress" style="display:none;margin:1em 0;">
			<progress id="skm-bar" value="0" max="100" style="width:320px;"></progress>
			<span id="skm-pct"></span>
		</div>
		<div id="skm-summary"></div>
		<p>
			<label for="skm-filter"><?php esc_html_e( 'Show', 'skm-events' ); ?></label>
			<select id="skm-filter">
				<option value="changes" selected><?php esc_html_e( 'Changes only', 'skm-events' ); ?></option>
				<option value="all"><?php esc_html_e( 'Everything', 'skm-events' ); ?></option>
				<option value="created"><?php esc_html_e( 'Created', 'skm-events' ); ?></option>
				<option value="updated"><?php esc_html_e( 'Updated', 'skm-events' ); ?></option>
				<option value="trashed"><?php esc_html_e( 'Trashed', 'skm-events' ); ?></option>
				<option value="error"><?php esc_html_e( 'Errors', 'skm-events' ); ?></option>
			</select>
		</p>
		<table class="widefat striped" id="skm-results" style="display:none;">
			<thead><tr>
				<th><?php esc_html_e( 'Step', 'skm-events' ); ?></th>
				<th><?php esc_html_e( 'Type', 'skm-events' ); ?></th>
				<th><?php esc_html_e( 'TEC ID', 'skm-events' ); ?></th>
				<th><?php esc_html_e( 'Title', 'skm-events' ); ?></th>
				<th><?php esc_html_e( 'Action', 'skm-events' ); ?></th>
				<th><?php esc_html_e( 'Notes', 'skm-events' ); ?></th>
			</tr></thead>
			<tbody></tbody>
		</table>
		</div>
		<?php
	}

	private function render_source( TecSource $source ): void {
		$active = class_exists( 'Tribe__Events__Main' );
		echo '<h2>' . esc_html__( 'Source', 'skm-events' ) . '</h2><p>';
		echo esc_html( $active
			? __( 'The Events Calendar is active. Editors can keep working in it; run this again just before you deactivate it to pick up their latest changes.', 'skm-events' )
			: __( 'The Events Calendar is inactive. Its data is still in the database and is read directly.', 'skm-events' ) );
		echo '</p><table class="widefat striped" style="max-width:640px;"><thead><tr><th>' . esc_html__( 'Type', 'skm-events' ) . '</th><th>'
			. esc_html__( 'Published', 'skm-events' ) . '</th><th>' . esc_html__( 'Draft / other', 'skm-events' ) . '</th><th>'
			. esc_html__( 'Trash', 'skm-events' ) . '</th></tr></thead><tbody>';
		foreach ( array_keys( TecSource::POST_TYPES ) as $kind ) {
			$c         = array_count_values( $source->statuses( $kind ) );
			$published = (int) ( $c['publish'] ?? 0 );
			$trash     = (int) ( $c['trash'] ?? 0 );
			$other     = (int) array_sum( $c ) - $published - $trash - (int) ( $c['auto-draft'] ?? 0 );
			printf( '<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>', esc_html( ucfirst( $kind ) ), $published, $other, $trash );
		}
		echo '</tbody></table>';
	}

	private function render_last_run(): void {
		$last = get_option( self::LAST_RUN );
		if ( ! is_array( $last ) || empty( $last['time'] ) ) {
			return;
		}
		$user  = get_userdata( (int) ( $last['user'] ?? 0 ) );
		$parts = [];
		foreach ( (array) ( $last['totals'] ?? [] ) as $phase => $t ) {
			$parts[] = sprintf( '%s: %d created, %d updated, %d trashed, %d skipped, %d errors', $phase, (int) $t['created'], (int) $t['updated'], (int) $t['trashed'], (int) ( $t['skipped'] ?? 0 ), (int) ( $t['errors'] ?? 0 ) );
		}
		echo '<p class="description">' . esc_html( sprintf(
			/* translators: 1: date/time, 2: user name, 3: per-phase totals */
			__( 'Last migration: %1$s by %2$s. %3$s.', 'skm-events' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ),
			$user ? $user->display_name : '?',
			implode( '; ', $parts )
		) ) . '</p>';
	}

	public function ajax_batch(): void {
		$this->guard();
		$phase = sanitize_key( (string) ( $_POST['phase'] ?? '' ) );
		if ( ! in_array( $phase, Migrator::PHASES, true ) ) {
			wp_send_json_error( [ 'message' => 'Unknown phase' ], 400 );
		}
		$offset = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
		$limit  = min( self::BATCH, max( 1, (int) ( $_POST['limit'] ?? self::BATCH ) ) );
		$commit = (string) ( $_POST['commit'] ?? '0' ) === '1';
		try {
			$result = ( new Migrator( TecSource::for_site() ) )->process( $phase, $offset, $limit, $commit );
		} catch ( \Throwable $e ) {
			// Origin refusal, a failed read or a missing InnoDB engine: the batch did not run.
			wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
			return;
		}
		wp_send_json_success( $result );
	}

	/** Record the totals of a completed (committed) run for the "Last migration" line. */
	public function ajax_done(): void {
		$this->guard();
		$raw   = json_decode( wp_unslash( (string) ( $_POST['totals'] ?? '' ) ), true );
		$raw   = is_array( $raw ) ? $raw : [];
		$clean = [];
		foreach ( Migrator::PHASES as $phase ) {
			foreach ( self::COUNTERS as $k ) {
				$clean[ $phase ][ $k ] = (int) ( is_array( $raw[ $phase ] ?? null ) ? ( $raw[ $phase ][ $k ] ?? 0 ) : 0 );
			}
		}
		update_option( self::LAST_RUN, [ 'time' => time(), 'user' => get_current_user_id(), 'totals' => $clean ], false );
		wp_send_json_success();
	}

	public function ajax_delete(): void {
		$this->guard();
		try {
			$result = ( new Migrator( TecSource::for_site() ) )->delete_imported_batch( self::BATCH );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
			return;
		}
		wp_send_json_success( $result );
	}

	private function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}
}
