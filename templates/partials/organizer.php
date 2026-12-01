<?php
/**
 * An organizer's name, website and email, on event and series pages. With
 * $link the name links to the organizer's own page.
 *
 * Prints nothing unless the organizer is published (Links::related()): a
 * deleted, private or draft organizer still referenced is never shown. A
 * password-protected organizer shows its name only; its page asks for the
 * password.
 *
 * @var int  $post_id Organizer post ID.
 * @var bool $link    Optional: link the name to the organizer page.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Frontend\Links;

if ( Links::related( $post_id, 'skm_event_organizer' ) === [] ) {
	return;
}

$name   = get_the_title( $post_id );
$url    = ! empty( $link ) ? (string) get_permalink( $post_id ) : '';
$locked = post_password_required( $post_id );
$email  = $locked ? '' : Links::text( Helpers::get_field( 'email', $post_id, '' ) );
$mailto = Links::mailto( $email );
$web    = $locked ? '' : Links::web( Helpers::get_field( 'website', $post_id, '' ) );
?>
<div class="skm-events__organizer">
	<?php if ( $url !== '' ) : ?>
		<a class="skm-events__organizer-name" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $name ); ?></a>
	<?php else : ?>
		<span class="skm-events__organizer-name"><?php echo esc_html( $name ); ?></span>
	<?php endif; ?>
	<?php if ( $web !== '' ) : ?>
		<a class="skm-events__organizer-link" href="<?php echo esc_url( $web ); ?>"><?php esc_html_e( 'Website', 'skm-events' ); ?></a>
	<?php endif; ?>
	<?php if ( $mailto !== '' ) : ?>
		<a class="skm-events__organizer-email" href="<?php echo esc_url( $mailto, [ 'mailto' ] ); ?>"><?php echo esc_html( $email ); ?></a>
	<?php endif; ?>
</div>
