<?php
/**
 * @var int $post_id Event post ID.
 * Safely renders virtual/hybrid info: provider, public stream, the private join
 * URL (ONLY when Helpers::join_url_is_visible() permits), dial-in details and
 * the editor's public virtual notes.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;

$mode = (string) Helpers::get_field( 'virtual_mode', $post_id, 'in_person' );
if ( $mode === 'in_person' ) {
	return;
}
$provider  = (string) Helpers::get_field( 'virtual_provider', $post_id, 'none' );
$public    = (string) Helpers::get_field( 'public_video_url', $post_id, '' );
$join      = (string) Helpers::get_field( 'private_join_url', $post_id, '' );
$dial      = (string) Helpers::get_field( 'dial_in_details', $post_id, '' );
$notes     = trim( (string) Helpers::get_field( 'virtual_notes', $post_id, '' ) );
// Meeting apps' own link schemes (zoommtg://, msteams:) survive escaping, so a
// stored app link is not printed as an empty href.
$protocols = array_merge( wp_allowed_protocols(), [ 'zoommtg', 'zoomus', 'msteams' ] );
$public    = esc_url( $public, $protocols );
$join      = esc_url( $join, $protocols );
$show_join = $join !== '' && Helpers::join_url_is_visible( $post_id );
?>
<div class="skm-events__virtual">
	<h2 class="skm-events__virtual-heading"><?php echo esc_html( $mode === 'hybrid' ? __( 'Hybrid event', 'skm-events' ) : __( 'Virtual event', 'skm-events' ) ); ?></h2>
	<?php if ( $provider !== 'none' ) : ?>
		<p class="skm-events__virtual-provider"><?php echo esc_html( ucfirst( str_replace( '_', ' ', $provider ) ) ); ?></p>
	<?php endif; ?>
	<?php if ( $public !== '' ) : ?>
		<p><a class="skm-events__virtual-watch" href="<?php echo $public; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url() above ?>"><?php esc_html_e( 'Watch / livestream', 'skm-events' ); ?></a></p>
	<?php endif; ?>
	<?php if ( $show_join ) : ?>
		<p><a class="skm-events__virtual-join" href="<?php echo $join; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url() above ?>"><?php esc_html_e( 'Join the event', 'skm-events' ); ?></a></p>
	<?php endif; ?>
	<?php if ( $dial !== '' ) : ?>
		<div class="skm-events__virtual-dialin"><?php echo wp_kses_post( wpautop( $dial ) ); ?></div>
	<?php endif; ?>
	<?php if ( $notes !== '' ) : ?>
		<div class="skm-events__virtual-notes"><?php echo wp_kses_post( wpautop( $notes ) ); ?></div>
	<?php endif; ?>
</div>
