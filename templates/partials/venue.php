<?php
/**
 * A venue's name and address, on event pages, event cards and series pages.
 * With $link the name links to the venue's own page. The address links to
 * Google Maps, in a new tab.
 *
 * Prints nothing unless the venue is published (Links::related()): a deleted,
 * private or draft venue still referenced by an event is never shown. A
 * password-protected venue shows its name only; its page asks for the password.
 *
 * @var int  $post_id Venue post ID.
 * @var bool $link    Optional: link the name to the venue page.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Frontend\Links;

if ( Links::related( $post_id, 'skm_event_venue' ) === [] ) {
	return;
}

$field    = static fn( string $name ): string => Links::text( Helpers::get_field( $name, $post_id, '' ) );
$name     = get_the_title( $post_id );
$url      = ! empty( $link ) ? (string) get_permalink( $post_id ) : '';
$locked   = post_password_required( $post_id );
$locality = $locked ? '' : trim( implode( ' ', array_filter( [
	implode( ', ', array_filter( [ $field( 'city' ), $field( 'state' ) ] ) ),
	$field( 'postal_code' ),
] ) ) );
$parts    = $locked ? [] : array_filter( [ $field( 'address_1' ), $field( 'address_2' ), $locality, $field( 'country' ) ] );
$map      = Links::map( $parts );
$lat      = $locked ? '' : Helpers::get_field( 'lat', $post_id, '' );
$lng      = $locked ? '' : Helpers::get_field( 'lng', $post_id, '' );
?>
<div class="skm-events__venue" <?php if ( $lat !== '' && $lng !== '' ) : ?>data-lat="<?php echo esc_attr( (string) $lat ); ?>" data-lng="<?php echo esc_attr( (string) $lng ); ?>"<?php endif; ?>>
	<?php if ( $url !== '' ) : ?>
		<a class="skm-events__venue-name" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $name ); ?></a>
	<?php else : ?>
		<span class="skm-events__venue-name"><?php echo esc_html( $name ); ?></span>
	<?php endif; ?>
	<?php if ( ! empty( $parts ) ) : ?>
		<span class="skm-events__venue-address"><a href="<?php echo esc_url( $map ); ?>" target="_blank" rel="noopener nofollow"><?php echo esc_html( implode( ', ', $parts ) ); ?><span class="screen-reader-text"> <?php esc_html_e( '(map, opens in a new tab)', 'skm-events' ); ?></span></a></span>
	<?php endif; ?>
</div>
