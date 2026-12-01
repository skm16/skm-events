<?php
declare( strict_types = 1 );

namespace SkmEvents\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Fields\Fields;
use SkmEvents\Fields\FieldStore;
use SkmEvents\Support\Helpers;

/**
 * Event category colours: a colour control on the Add and Edit Event Category
 * forms, and a swatch column in the category list.
 *
 * The value stays in term meta `category_color`, the key the calendar has
 * always read, so imported colours keep working; saving an unchanged colour
 * leaves its row (and any theme ACF reference row beside it) as it was.
 * Clearing the control removes the colour. Only these two forms write it —
 * Quick Edit and other term updates carry no nonce and leave it alone.
 * EventSync refreshes the calendar cache on the term-meta write.
 */
final class TermColors {

	private const TAX    = Fields::CATEGORY;
	private const NAME   = 'category_color';
	private const NONCE  = 'skm_term_color_nonce';
	private const ACTION = 'skm_term_color';

	public function hooks(): void {
		add_action( self::TAX . '_add_form_fields', [ $this, 'add_form' ] );
		add_action( self::TAX . '_edit_form_fields', [ $this, 'edit_form' ] );
		add_filter( 'pre_insert_term', [ $this, 'pre_insert' ], 10, 2 );
		add_action( 'created_' . self::TAX, [ $this, 'created' ] );
		add_action( 'edited_' . self::TAX, [ $this, 'edited' ] );
		add_filter( 'manage_edit-' . self::TAX . '_columns', [ $this, 'columns' ] );
		add_filter( 'manage_' . self::TAX . '_custom_column', [ $this, 'column' ], 10, 3 );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_notices', [ $this, 'notices' ] );
	}

	public function add_form(): void {
		echo '<div class="form-field term-skm-color-wrap">';
		$this->label();
		$this->control( '' );
		echo '</div>';
	}

	/** @param \WP_Term $term */
	public function edit_form( $term ): void {
		echo '<tr class="form-field term-skm-color-wrap"><th scope="row">';
		$this->label();
		echo '</th><td>';
		$this->control( (string) FieldStore::get_term( (int) $term->term_id, self::NAME, '' ) );
		echo '</td></tr>';
	}

	/**
	 * Add form: refuse a mistyped colour before the category is created, so
	 * the form shows the error where it was typed (core's AJAX add prints a
	 * WP_Error message under the form) instead of adding a colourless
	 * category and reporting success.
	 *
	 * @param string|\WP_Error $term
	 * @param string           $taxonomy
	 * @return string|\WP_Error
	 */
	public function pre_insert( $term, $taxonomy ) {
		if ( $taxonomy !== self::TAX || is_wp_error( $term ) ) {
			return $term;
		}
		$result = $this->posted( 0 );
		if ( $result !== null && isset( $result['errors'][ self::NAME ] ) ) {
			return new \WP_Error( 'skm_invalid_color', $result['errors'][ self::NAME ] );
		}
		return $term;
	}

	/** @param int $term_id */
	public function created( $term_id ): void {
		$tax = get_taxonomy( self::TAX );
		if ( $tax && current_user_can( $tax->cap->manage_terms ) ) {
			$this->save( (int) $term_id );
		}
	}

	/** @param int $term_id */
	public function edited( $term_id ): void {
		if ( current_user_can( 'edit_term', (int) $term_id ) ) {
			$this->save( (int) $term_id );
		}
	}

	/** Write the submitted colour: empty clears it, an invalid one keeps the old value. */
	private function save( int $term_id ): void {
		$result = $this->posted( $term_id );
		if ( $result === null ) {
			return;
		}
		$errors = $result['errors'];
		if ( array_key_exists( self::NAME, $result['values'] ) ) {
			$color = (string) $result['values'][ self::NAME ];
			if ( $color === '' ) {
				FieldStore::delete_term( $term_id, self::NAME );
			} elseif ( ! FieldStore::set_term( $term_id, self::NAME, $color ) ) {
				$errors[ self::NAME ] = __( 'The category colour could not be saved. Please try again.', 'skm-events' );
			}
		}
		FieldUi::flash( 'terms', $errors );
	}

	/**
	 * The colour this request's form submitted, read and checked against the
	 * term's stored value (0: a new term); null when the request is not one
	 * of these two forms (no valid nonce).
	 *
	 * @return array{values:array<string,mixed>,errors:array<string,string>}|null
	 */
	private function posted( int $term_id ): ?array {
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( $nonce === '' || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return null;
		}
		return FieldUi::collect(
			Fields::fields( self::TAX ),
			wp_unslash( $_POST ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in collect()
			static fn( string $name ) => $term_id > 0 && metadata_exists( 'term', $term_id, $name ) ? get_term_meta( $term_id, $name, true ) : null
		);
	}

	/** @param array<string,string> $columns */
	public function columns( $columns ): array {
		$out = [];
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( $key === 'name' ) {
				$out['skm_color'] = __( 'Color', 'skm-events' );
			}
		}
		return $out + [ 'skm_color' => __( 'Color', 'skm-events' ) ];
	}

	/** @param string $output @param string $column @param int $term_id */
	public function column( $output, $column, $term_id ): string {
		if ( $column !== 'skm_color' ) {
			return (string) $output;
		}
		$hex = Helpers::pick_color( [ FieldStore::get_term( (int) $term_id, self::NAME, '' ) ] );
		if ( $hex === '' ) {
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No colour', 'skm-events' ) . '</span>';
		}
		return sprintf( '<span class="skm-swatch" style="background-color:%s" aria-hidden="true"></span> <code>%s</code>', esc_attr( $hex ), esc_html( $hex ) );
	}

	public function assets(): void {
		if ( $this->on_screen() ) {
			FieldUi::enqueue( [], [ 'wp-color-picker' ] );
		}
	}

	public function notices(): void {
		if ( $this->on_screen() ) {
			FieldUi::notice( FieldUi::take( 'terms' ), __( 'The category colour was not saved:', 'skm-events' ) );
		}
	}

	private function on_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->base, [ 'edit-tags', 'term' ], true ) && $screen->taxonomy === self::TAX;
	}

	private function field(): array {
		return (array) Fields::find( self::TAX, self::NAME );
	}

	private function label(): void {
		printf( '<label for="skm-f-%s">%s</label>', esc_attr( self::NAME ), esc_html( (string) $this->field()['label'] ) );
	}

	private function control( string $value ): void {
		$id = 'skm-f-' . self::NAME;
		FieldUi::control( $this->field(), $value, FieldUi::INPUT . '[' . self::NAME . ']', $id, [ 'aria-describedby' => $id . '-desc' ] );
		printf( '<p class="description" id="%s">%s</p>', esc_attr( $id . '-desc' ), esc_html( (string) ( $this->field()['instructions'] ?? '' ) ) );
		printf( '<input type="hidden" name="%s[]" value="%s">', esc_attr( FieldUi::RENDERED ), esc_attr( self::NAME ) );
		wp_nonce_field( self::ACTION, self::NONCE, false );
	}
}
