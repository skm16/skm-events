<?php
declare( strict_types = 1 );

namespace SkmEvents\Integrations;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;

/**
 * Optional ACF integration. Nothing in SKM Events needs ACF; this only helps
 * sites whose theme code calls ACF's get_field() on SKM fields.
 *
 * When ACF (free or Pro) is active, the plugin's field definitions are
 * registered with ACF as LOCAL field groups so get_field() resolves the
 * field_skm_* keys stored beside each value — repeaters, dates and relations
 * then format exactly as before. The groups have no location rules, so ACF
 * never draws them: the plugin's own editors and settings screen are the only
 * editing UI, with or without ACF, and there are never two editors for one
 * field.
 */
final class Acf {

	public function hooks(): void {
		add_action( 'acf/init', [ $this, 'register' ] );
		add_filter( 'acf/prepare_field', [ $this, 'hide_duplicate' ] );
	}

	/**
	 * A theme may ship its own ACF field for a key the plugin edits (for
	 * example, an "Event Category" group with category_color). On the plugin's
	 * edit screens such a field would be a second editor for the same value,
	 * and the two saves could overwrite each other — so ACF is told not to draw
	 * it there. Only fields whose name matches one of the plugin's on that
	 * screen are hidden; a theme's other fields (e.g. members_only) still show,
	 * and get_field() is unaffected.
	 *
	 * @param array<string,mixed>|false $field
	 * @return array<string,mixed>|false
	 */
	public function hide_duplicate( $field ) {
		if ( ! is_array( $field ) || ! function_exists( 'get_current_screen' ) ) {
			return $field;
		}
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return $field;
		}
		$scope = '';
		if ( $screen->base === 'post' && in_array( $screen->post_type, Fields::post_types(), true ) ) {
			$scope = $screen->post_type;
		} elseif ( $screen->taxonomy === Fields::CATEGORY ) {
			$scope = Fields::CATEGORY;
		}
		if ( $scope === '' || strncmp( (string) ( $field['key'] ?? '' ), 'field_skm_', 10 ) === 0 ) {
			return $field;
		}
		$name = (string) ( $field['_name'] ?? $field['name'] ?? '' );
		return Fields::find( $scope, $name ) !== null ? false : $field;
	}

	public function register(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}
		foreach ( array_merge( Fields::post_types(), [ 'settings', Fields::CATEGORY ] ) as $scope ) {
			acf_add_local_field_group( [
				'key'      => Fields::group_key( $scope ),
				'title'    => Fields::title( $scope ),
				'fields'   => array_map( [ self::class, 'for_acf' ], Fields::group( $scope ) ),
				'location' => [],
			] );
		}
	}

	/**
	 * @param array<string,mixed> $field
	 * @return array<string,mixed>
	 */
	private static function for_acf( array $field ): array {
		if ( isset( $field['choices'] ) ) {
			$field['choices'] = Fields::choices( $field );
		}
		if ( isset( $field['sub_fields'] ) ) {
			$field['sub_fields'] = array_map( [ self::class, 'for_acf' ], $field['sub_fields'] );
		}
		return $field;
	}
}
