<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;

/**
 * Events → Settings. Replaces the ACF Pro options page at the same address
 * (edit.php?post_type=skm_event&page=skm-events-settings) and the same storage
 * (options_{name}), so saved settings and bookmarks carry over.
 *
 * One control per settings field, generated from Fields; a field marked
 * 'hidden' (the unused Google Maps key) is neither shown nor written, so a
 * stored value survives every save. A switch turned off is stored as '0' and
 * stays off. An out-of-range number is refused with a message and the old
 * value kept.
 */
final class SettingsPage {

	public const SLUG = 'skm-events-settings';

	private const CAP   = 'manage_options';
	private const NONCE = 'skm_events_settings';

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
	}

	public function menu(): void {
		$hook = add_submenu_page(
			'edit.php?post_type=skm_event',
			__( 'Events Settings', 'skm-events' ),
			__( 'Settings', 'skm-events' ),
			self::CAP,
			self::SLUG,
			[ $this, 'render' ]
		);
		if ( is_string( $hook ) && $hook !== '' ) {
			add_action( 'load-' . $hook, [ $this, 'load' ] );
		}
	}

	/** Before the screen: save a submission (then redirect: POST/redirect/GET) and queue the assets. */
	public function load(): void {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] === 'POST' ) {
			check_admin_referer( self::NONCE );
			if ( ! current_user_can( self::CAP ) ) {
				wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ), '', [ 'response' => 403 ] );
			}
			FieldUi::flash( 'settings', self::save( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in collect()
			wp_safe_redirect( add_query_arg( 'updated', '1', self::url() ) );
			exit;
		}
		add_action( 'admin_enqueue_scripts', static fn() => FieldUi::enqueue() );
	}

	/**
	 * Save the settings a form drew. Returns the errors (field => message);
	 * invalid settings keep their previous value. Public for tests.
	 *
	 * @param array<string,mixed> $request unslashed POST data
	 * @return array<string,string>
	 */
	public static function save( array $request ): array {
		$result = FieldUi::collect( Fields::fields( 'settings' ), $request, self::stored() );
		$errors = $result['errors'];
		foreach ( $result['values'] as $name => $value ) {
			if ( ! FieldStore::set_option( $name, $value ) ) {
				/* translators: %s: setting label */
				$errors[ $name ] = sprintf( __( '%s could not be saved. Please try again.', 'skm-events' ), (string) ( Fields::find( 'settings', $name )['label'] ?? $name ) );
			}
		}
		return $errors;
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'skm-events' ) );
		}
		$updated = isset( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
		$list    = $updated ? FieldUi::take( 'settings' ) : [];
		$errors  = array_column( $list, 'message', 'field' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Events Settings', 'skm-events' ) . '</h1>';
		if ( $updated ) {
			FieldUi::notice( $list, __( 'Some settings were not saved; their previous values were kept:', 'skm-events' ) );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $list === [] ? __( 'Settings saved.', 'skm-events' ) : __( 'The other settings were saved.', 'skm-events' ) )
			);
		}
		printf( '<form method="post" action="%s">', esc_url( self::url() ) );
		wp_nonce_field( self::NONCE );
		echo '<div class="skm-fields skm-fields--settings">';
		foreach ( Fields::group( 'settings' ) as $field ) {
			if ( ( $field['type'] ?? '' ) === 'tab' || ! empty( $field['hidden'] ) ) {
				continue;
			}
			$name = (string) $field['name'];
			FieldUi::row( $field, FieldStore::get_option( $name, null ), [
				'stored' => self::stored(),
				'error'  => (string) ( $errors[ $name ] ?? self::unavailable( $name ) ),
			] );
		}
		echo '</div>';
		submit_button( __( 'Save Settings', 'skm-events' ) );
		echo '</form></div>';
	}

	/**
	 * A default venue / organizer that is no longer published (trashed,
	 * drafted, deleted) is not pre-selected on new events (EventEditor), so it
	 * is marked beside the setting for staff to replace or clear. '' otherwise.
	 */
	private static function unavailable( string $name ): string {
		if ( ! in_array( $name, [ 'default_venue', 'default_organizer' ], true ) ) {
			return '';
		}
		$id = (int) FieldStore::get_option( $name, 0 );
		return $id > 0 && get_post_status( $id ) !== 'publish'
			? __( 'This item is not published, so it is not pre-selected on new events. Choose another, or clear this setting.', 'skm-events' )
			: '';
	}

	/** A setting's raw stored value (options_{name}), null when none. @return callable(string):mixed */
	private static function stored(): callable {
		return static fn( string $name ) => get_option( Fields::OPTION_PREFIX . $name, null );
	}

	public static function url(): string {
		return admin_url( 'edit.php?post_type=skm_event&page=' . self::SLUG );
	}
}
