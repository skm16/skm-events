<?php
/**
 * @var array  $result
 * @var array  $atts
 * @var string $cursor
 *
 * Location list ("map" view): upcoming events with where each one happens.
 * There is NO interactive map: the plugin loads no map provider. The view is
 * map-ready only — an item whose first published venue (Links::related(); a
 * password-protected one shows its name only) has coordinates carries them as
 * data-lat / data-lng / data-title, and the empty [data-skm-map] container is
 * where a site's own map could mount (the script calls
 * window.skmEventsMapReady( container ) when a site defines it). Items without
 * coordinates are listed the same way, just without them. Kept as view="map"
 * so existing embeds continue to work.
 *
 * Dates are the calendar's (where month/week/day place the event); when the
 * event's own timezone shows a different wall clock, its local time and zone
 * follow, as in the day view.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Frontend\Calendar;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\ViewState;
use SkmEvents\Support\Helpers;

wp_enqueue_style( 'skm-events' );
wp_enqueue_script( 'skm-events' );

// Rendered without a state (an older caller or theme code): rebuild one.
if ( ! isset( $state ) || ! $state instanceof ViewState ) {
	$state = ViewState::fromRequest( [ 'view' => 'map' ] + (array) ( $atts ?? [] ), [], remove_query_arg( ViewState::paramNames() ), null, null, Helpers::tz() );
}

$occurrences = $result['occurrences'];
?>
<div class="skm-events skm-events--map">
	<div class="skm-events__map-canvas" data-skm-map aria-hidden="true"></div>
	<?php if ( empty( $occurrences ) ) : ?>
		<p class="skm-events__empty"><?php esc_html_e( 'No upcoming events.', 'skm-events' ); ?></p>
	<?php else : ?>
		<ul class="skm-events__map-list">
			<?php foreach ( $occurrences as $occ ) :
				// The first PUBLISHED venue; a password-protected one by name only.
				$vid     = Links::related( Helpers::get_field( 'venues', $occ->post_id, [] ), 'skm_event_venue' )[0] ?? 0;
				$open    = $vid && ! post_password_required( $vid );
				$lat     = $open ? Helpers::get_field( 'lat', $vid, '' ) : '';
				$lng     = $open ? Helpers::get_field( 'lng', $vid, '' ) : '';
				$address = $open ? implode( ', ', array_filter( [
					(string) Helpers::get_field( 'address_1', $vid, '' ),
					(string) Helpers::get_field( 'city', $vid, '' ),
				] ) ) : '';
				$zone    = $occ->all_day ? '' : ViewState::zoneNote( $occ->start, $state->tz() );
				?>
				<li class="skm-events__map-item"
					<?php if ( $lat !== '' && $lng !== '' ) : ?>data-lat="<?php echo esc_attr( (string) $lat ); ?>" data-lng="<?php echo esc_attr( (string) $lng ); ?>" data-title="<?php echo esc_attr( $occ->title ); ?>"<?php endif; ?>>
					<a href="<?php echo esc_url( $occ->permalink ); ?>"><?php echo esc_html( $occ->title ); ?></a>
					<span class="skm-events__map-date"><?php echo esc_html( $state->place( $occ )[0]->format( 'M j, Y' ) ); ?></span>
					<?php if ( $zone !== '' ) : ?>
						<span class="skm-events__map-date skm-events__map-local">
							<?php
							echo esc_html( sprintf(
								/* translators: 1: start date and time in the event's own timezone, 2: that timezone's abbreviation. */
								__( 'Local time: %1$s %2$s', 'skm-events' ),
								$occ->start->format( 'M j, g:i a' ),
								$zone
							) );
							?>
						</span>
					<?php endif; ?>
					<?php if ( $vid ) : ?>
						<span class="skm-events__map-venue"><?php echo esc_html( get_the_title( $vid ) ); ?></span>
						<?php if ( $address !== '' ) : ?>
							<span class="skm-events__map-venue skm-events__map-address"><?php echo esc_html( $address ); ?></span>
						<?php endif; ?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php echo Calendar::pagination( $state, (int) $result['page'], (int) $result['pages'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Calendar::pagination ?>
	<?php endif; ?>
</div>
