<?php
/**
 * Single venue page body: address, contact details, accessibility and
 * parking/transit notes, and the upcoming events held here. Every section is
 * left out when it has nothing to show. A password-protected venue shows its
 * title and WordPress's password form until the password is entered: its
 * address and contacts are what the password protects. Override as
 * {theme}/skm-events/content/single-venue.php.
 *
 * @var int $post_id Venue post ID.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Events\EventRepository;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;

$locked = post_password_required( $post_id );
$field  = static fn( string $name ): string => Links::text( Helpers::get_field( $name, $post_id, '' ) );

$locality = trim( implode( ' ', array_filter( [
	implode( ', ', array_filter( [ $field( 'city' ), $field( 'state' ) ] ) ),
	$field( 'postal_code' ),
] ) ) );
$address  = array_filter( [ $field( 'address_1' ), $field( 'address_2' ), $locality, $field( 'country' ) ] );
$map      = Links::map( $address );

$phone    = $field( 'phone' );
$tel      = Links::tel( $phone );
$email    = $field( 'email' );
$mailto   = Links::mailto( $email );
$web      = Links::web( Helpers::get_field( 'website', $post_id, '' ) );
$access   = $field( 'accessibility_notes' );
$parking  = $field( 'parking_notes' );
$has_info = $address !== [] || $phone !== '' || $mailto !== '' || $web !== '' || $access !== '' || $parking !== '';

$today       = ( new DateTimeImmutable( 'now', Helpers::tz() ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );
$upcoming    = ( new EventRepository() )->query( [ 'venue' => [ $post_id ], 'from' => $today, 'limit' => 10, 'page' => 1 ] );
$all_events  = Links::archive_url();
$content     = (string) get_post_field( 'post_content', $post_id );
?>
<div class="skm-events-single skm-events-place skm-events-venue">
	<article class="skm-events-single__article">
		<header class="skm-events-single__header">
			<?php if ( $all_events !== '' ) : ?>
				<p class="skm-events-single__back"><a href="<?php echo esc_url( $all_events ); ?>"><?php esc_html_e( 'All events', 'skm-events' ); ?></a></p>
			<?php endif; ?>
			<h1 class="skm-events-single__title"><?php the_title(); ?></h1>
		</header>

		<?php if ( has_post_thumbnail( $post_id ) ) : ?>
			<figure class="skm-events-single__media"><?php echo get_the_post_thumbnail( $post_id, 'large' ); ?></figure>
		<?php endif; ?>

		<?php if ( $locked ) : ?>
			<div class="skm-events-single__content"><?php echo get_the_password_form( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's password form ?></div>
		<?php else : ?>
			<?php if ( trim( $content ) !== '' ) : ?>
				<div class="skm-events-single__content"><?php the_content(); ?></div>
			<?php endif; ?>

			<?php if ( $has_info ) : ?>
				<aside class="skm-events-single__details" aria-label="<?php esc_attr_e( 'Venue details', 'skm-events' ); ?>">
					<?php if ( $address !== [] ) : ?>
						<section class="skm-events-place__address">
							<h2><?php esc_html_e( 'Address', 'skm-events' ); ?></h2>
							<address>
								<?php foreach ( $address as $line ) : ?>
									<span class="skm-events-place__line"><?php echo esc_html( $line ); ?></span>
								<?php endforeach; ?>
							</address>
							<?php if ( $map !== '' ) : ?>
								<p class="skm-events-place__map"><a href="<?php echo esc_url( $map ); ?>" target="_blank" rel="noopener nofollow"><?php esc_html_e( 'View on Google Maps', 'skm-events' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'skm-events' ); ?></span></a></p>
							<?php endif; ?>
						</section>
					<?php endif; ?>

					<?php if ( $phone !== '' || $mailto !== '' || $web !== '' ) : ?>
						<section class="skm-events-place__contact">
							<h2><?php esc_html_e( 'Contact', 'skm-events' ); ?></h2>
							<ul class="skm-events-place__list">
								<?php if ( $phone !== '' ) : ?>
									<li><span class="skm-events-place__label"><?php esc_html_e( 'Phone:', 'skm-events' ); ?></span>
										<?php if ( $tel !== '' ) : ?>
											<a href="<?php echo esc_url( $tel, [ 'tel' ] ); ?>"><?php echo esc_html( $phone ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $phone ); ?>
										<?php endif; ?>
									</li>
								<?php endif; ?>
								<?php if ( $mailto !== '' ) : ?>
									<li><span class="skm-events-place__label"><?php esc_html_e( 'Email:', 'skm-events' ); ?></span>
										<a href="<?php echo esc_url( $mailto, [ 'mailto' ] ); ?>"><?php echo esc_html( $email ); ?></a></li>
								<?php endif; ?>
								<?php if ( $web !== '' ) : ?>
									<li><span class="skm-events-place__label"><?php esc_html_e( 'Website:', 'skm-events' ); ?></span>
										<a href="<?php echo esc_url( $web ); ?>"><?php echo esc_html( Links::web_label( $web ) ); ?></a></li>
								<?php endif; ?>
							</ul>
						</section>
					<?php endif; ?>

					<?php if ( $access !== '' ) : ?>
						<section class="skm-events-place__access">
							<h2><?php esc_html_e( 'Accessibility', 'skm-events' ); ?></h2>
							<div class="skm-events-place__notes"><?php echo wp_kses_post( wpautop( $access ) ); ?></div>
						</section>
					<?php endif; ?>

					<?php if ( $parking !== '' ) : ?>
						<section class="skm-events-place__parking">
							<h2><?php esc_html_e( 'Parking and transit', 'skm-events' ); ?></h2>
							<div class="skm-events-place__notes"><?php echo wp_kses_post( wpautop( $parking ) ); ?></div>
						</section>
					<?php endif; ?>
				</aside>
			<?php endif; ?>

			<section class="skm-events-series__events">
				<h2 class="skm-events-single__section-title"><?php esc_html_e( 'Upcoming events at this venue', 'skm-events' ); ?></h2>
				<?php
				echo TemplateLoader::render( 'partials/upcoming.php', [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial
					'occurrences' => $upcoming['occurrences'],
					'empty'       => __( 'No upcoming events are scheduled at this venue.', 'skm-events' ),
				] );
				?>
				<?php if ( $upcoming['total'] > count( $upcoming['occurrences'] ) && $all_events !== '' ) : ?>
					<p class="skm-events-place__more"><a href="<?php echo esc_url( $all_events ); ?>"><?php esc_html_e( 'See the full events calendar', 'skm-events' ); ?></a></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>
	</article>
</div>
