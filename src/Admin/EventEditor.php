<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;

/**
 * The details meta box on events, venues, organizers and series, generated
 * from the Fields definitions (the event box is split into the definitions'
 * tabs). Works in the block editor and the Classic Editor without ACF or any
 * theme code.
 *
 * Saving happens on save_post, so it covers both editors: the Classic Editor
 * posts the meta box with the post form; the block editor saves the post over
 * REST and then posts the meta boxes separately to post.php (meta-box-loader).
 * Only a request carrying this box's nonce writes anything, so Quick Edit,
 * Bulk Edit, REST, imports and autosaves never touch the fields.
 *
 * The query index and calendar cache follow automatically (EventSync watches
 * the metadata writes).
 */
final class EventEditor {

	private const NONCE = 'skm_fields_nonce';
	private const AJAX  = 'skm_events_editor_notices';

	/** @var array<string,string> errors from the last save, shown beside their fields (Classic Editor) */
	private array $shown = [];

	public function hooks(): void {
		add_action( 'add_meta_boxes', [ $this, 'boxes' ], 10, 2 );
		add_action( 'save_post', [ $this, 'save' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_notices', [ $this, 'notices' ] );
		add_action( 'wp_ajax_' . self::AJAX, [ $this, 'ajax_notices' ] );
		add_filter( 'heartbeat_received', [ $this, 'heartbeat' ], 10, 2 );
	}

	/** @param string $post_type @param \WP_Post $post */
	public function boxes( $post_type, $post = null ): void {
		if ( in_array( $post_type, Fields::post_types(), true ) ) {
			add_meta_box( 'skm-events-fields', Fields::title( (string) $post_type ), [ $this, 'render' ], (string) $post_type, 'normal', 'high' );
		}
	}

	public function render( \WP_Post $post ): void {
		$scope    = $post->post_type;
		$defaults = ( $scope === Fields::EVENT && $post->post_status === 'auto-draft' ) ? self::defaults() : [];
		$group    = Fields::group( $scope );
		$tabs     = in_array( 'tab', array_column( $group, 'type' ), true );

		$stored   = self::stored( $post->ID );

		wp_nonce_field( self::NONCE . '_' . $post->ID, self::NONCE );
		echo '<div class="skm-fields"' . ( $tabs ? ' data-skm-tabs' : '' ) . '>';
		$open = false;
		foreach ( $group as $field ) {
			if ( $field['type'] === 'tab' ) {
				echo $open ? '</div>' : '';
				printf( '<div class="skm-section" id="%s"><h3 class="skm-section__title">%s</h3>', esc_attr( 'skm-' . str_replace( '_', '-', (string) $field['key'] ) ), esc_html( (string) $field['label'] ) );
				$open = true;
				continue;
			}
			$name  = (string) $field['name'];
			$value = FieldStore::get( $post->ID, $name, null );
			if ( $value === null && isset( $defaults[ $name ] ) ) {
				$value = $defaults[ $name ];
			}
			FieldUi::row( $field, $value, [
				'stored' => $stored,
				'error'  => $this->shown[ $name ] ?? '',
			] );
		}
		echo $open ? '</div>' : '';
		echo '</div>';
	}

	/**
	 * Save the box's fields. Public for tests; normally called by save_post.
	 *
	 * @param int|string $post_id
	 * @param \WP_Post   $post
	 */
	public function save( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, Fields::post_types(), true ) ) {
			return; // also excludes revisions and autosaves (post type 'revision')
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		// Only this box's own form: everything else that saves a post leaves the fields alone.
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( $nonce === '' || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE . '_' . $post_id ) ) {
			// The box's form was posted, but its nonce has expired (a page left
			// open for a day; heartbeat() keeps it fresh while the page is
			// awake). Core still saves the post, so say the details were not.
			FieldUi::flash( 'post_' . $post_id, [ '' => __( 'The details below were not saved because the page had expired. Reload the page and enter your changes again.', 'skm-events' ) ] );
			return;
		}

		$result = FieldUi::collect(
			Fields::fields( $post->post_type ),
			wp_unslash( $_POST ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized for its type in collect()
			self::stored( $post_id )
		);
		$values = $result['values'];
		$errors = $result['errors'];
		if ( $post->post_type === Fields::EVENT ) {
			self::cross_check( $post_id, $values, $errors );
		}
		foreach ( $values as $name => $value ) {
			if ( ! FieldStore::set( $post_id, $name, $value ) ) {
				/* translators: %s: field label */
				$errors[ $name ] = sprintf( __( '%s could not be saved. Please try again.', 'skm-events' ), (string) ( Fields::find( $post->post_type, $name )['label'] ?? $name ) );
			}
		}
		FieldUi::flash( 'post_' . $post_id, $errors );
	}

	/**
	 * A post's raw stored value by meta key (a field, or a repeater's
	 * {name}_{i}_{sub}), null when none — what FieldUi shows and keeps.
	 *
	 * @return callable(string):mixed
	 */
	private static function stored( int $post_id ): callable {
		return static fn( string $key ) => metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
	}

	/**
	 * Rules between event fields, applied to the values about to be saved (or,
	 * for a field not being saved, its stored value).
	 *
	 * The dates are saved together or not at all: when a rule fails, Start,
	 * End and the recurrence end date all keep their stored values. Refusing
	 * only the dependent field would save a moved start beside the old end
	 * (an occurrence ending before it begins) or past the old series end (a
	 * series with no dates left), and the event would leave the calendar.
	 *
	 * @param array<string,mixed>  $values
	 * @param array<string,string> $errors
	 */
	private static function cross_check( int $post_id, array &$values, array &$errors ): void {
		$now   = static fn( string $name ) => array_key_exists( $name, $values ) ? $values[ $name ] : FieldStore::get( $post_id, $name, null );
		$start = FieldStore::datetime( $now( 'start_at' ) );
		if ( $start === '' ) {
			return; // nothing to compare against ("Start is required" is reported by validation)
		}

		$problems = [];
		$end      = FieldStore::datetime( $now( 'end_at' ) );
		// All-day events use the date only, so an earlier clock time on the same day is fine.
		if ( $end !== '' && ( $now( 'all_day' ) ? substr( $end, 0, 10 ) < substr( $start, 0, 10 ) : $end < $start ) ) {
			$problems['end_at'] = __( 'End must not be before Start, so the dates were not changed.', 'skm-events' );
		}
		$until = FieldStore::date( $now( 'recurrence_end_date' ) );
		if ( $until !== '' && $now( 'recurrence_enabled' ) && $now( 'recurrence_end_mode' ) === 'on_date' && $until < substr( $start, 0, 10 ) ) {
			$problems['recurrence_end_date'] = __( 'The recurrence end date must not be before the start date, so the dates were not changed.', 'skm-events' );
		}
		if ( $problems === [] ) {
			return;
		}
		unset( $values['start_at'], $values['end_at'], $values['recurrence_end_date'] );
		$errors += $problems; // a field's own validation message, if any, comes first
	}

	/**
	 * Keep the box's nonces fresh while an editor is open, as core does for
	 * its own post-screen nonces; skm-admin.js asks on each heartbeat and
	 * puts the new values in the form. Without this, a page left open for a
	 * day would save the post but not the details.
	 *
	 * @param array<string,mixed> $response
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public function heartbeat( $response, $data ): array {
		$response = (array) $response;
		$post_id  = is_array( $data ) && isset( $data['skm_events_nonces'] ) && is_scalar( $data['skm_events_nonces'] ) ? absint( $data['skm_events_nonces'] ) : 0;
		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			$response['skm_events_nonces'] = [
				'fields'  => wp_create_nonce( self::NONCE . '_' . $post_id ),
				'notices' => wp_create_nonce( self::AJAX ),
			];
		}
		return $response;
	}

	/**
	 * The default venue / organizer settings, pre-selected on a NEW event only.
	 * They are control defaults, never a fallback when reading, so changing the
	 * settings changes no existing event, and an event created without this box
	 * (REST, import) gets nothing implicit.
	 *
	 * Only a published default is offered: one since trashed or drafted would
	 * otherwise be linked to the new event unnoticed (Settings marks it).
	 *
	 * @return array<string,list<int>>
	 */
	private static function defaults(): array {
		$out = [];
		foreach ( [ 'venues' => 'default_venue', 'organizers' => 'default_organizer' ] as $field => $setting ) {
			$id = (int) FieldStore::get_option( $setting, 0 );
			if ( $id > 0 && get_post_status( $id ) === 'publish' ) {
				$out[ $field ] = [ $id ];
			}
		}
		return $out;
	}

	/**
	 * Errors from the last save, on the Classic Editor screen. The block editor
	 * does not show admin_notices; skm-admin.js fetches them from ajax_notices()
	 * instead, so they are left for it here.
	 */
	public function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || $screen->base !== 'post' || ! in_array( $screen->post_type, Fields::post_types(), true ) || $screen->is_block_editor() ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
		if ( $post_id <= 0 ) {
			return;
		}
		$list = FieldUi::take( 'post_' . $post_id );
		foreach ( $list as $item ) {
			$this->shown[ $item['field'] ] = $item['message'];
		}
		FieldUi::notice( $list, __( 'Some fields were not saved; their previous values were kept:', 'skm-events' ) );
	}

	/** Block editor: the errors from the last meta-box save of a post, then forgotten. */
	public function ajax_notices(): void {
		check_ajax_referer( self::AJAX, 'nonce' );
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( FieldUi::take( 'post_' . $post_id ) );
	}

	public function assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || $screen->base !== 'post' || ! in_array( $screen->post_type, Fields::post_types(), true ) ) {
			return;
		}
		$types = array_column( Fields::fields( $screen->post_type ), 'type' );
		if ( in_array( 'image', $types, true ) ) {
			wp_enqueue_media();
		}
		$post = get_post();
		FieldUi::enqueue(
			[
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'noticeAction' => self::AJAX,
				'noticeNonce'  => wp_create_nonce( self::AJAX ),
				'post'         => $post instanceof \WP_Post ? $post->ID : 0,
			],
			in_array( 'color_picker', $types, true ) ? [ 'wp-color-picker' ] : []
		);
	}
}
