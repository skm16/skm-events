<?php
/**
 * Single organizer page body: logo, description, contact details and the
 * upcoming events they organize. Every section is left out when it has
 * nothing to show. A password-protected organizer shows its title and
 * WordPress's password form until the password is entered: its logo,
 * description and contacts are what the password protects. The description is
 * a rich-text field, formatted as ACF formatted it (Text::rich()). Override as
 * {theme}/skm-events/content/single-organizer.php.
 *
 * @var int $post_id Organizer post ID.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Events\EventRepository;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;
use SkmEvents\Frontend\Text;

$locked = post_password_required( $post_id );
$field  = static fn( string $name ): string => Links::text( Helpers::get_field( $name, $post_id, '' ) );

$contact = $field( 'contact_name' );
$phone   = $field( 'phone' );
$tel     = Links::tel( $phone );
$email   = $field( 'email' );
$mailto  = Links::mailto( $email );
$web     = Links::web( Helpers::get_field( 'website', $post_id, '' ) );
$desc    = (string) Helpers::get_field( 'description', $post_id, '' );
$content = (string) get_post_field( 'post_content', $post_id );

// The logo field reads as ACF's image array (ID, url, alt, …). Prefer the
// attachment so the image gets srcset/sizes; fall back to the stored URL.
$logo      = $locked ? null : Helpers::get_field( 'logo', $post_id, null );
$logo_alt  = is_array( $logo ) && ( $logo['alt'] ?? '' ) !== ''
	? (string) $logo['alt']
	/* translators: %s: organizer name */
	: sprintf( __( '%s logo', 'skm-events' ), get_the_title( $post_id ) );
$logo_html = '';
if ( is_array( $logo ) && (int) ( $logo['ID'] ?? 0 ) > 0 ) {
	$logo_html = wp_get_attachment_image( (int) $logo['ID'], 'medium', false, [ 'class' => 'skm-events-place__logo', 'alt' => $logo_alt ] );
}
if ( $logo_html === '' && is_array( $logo ) && ( $logo['url'] ?? '' ) !== '' ) {
	$logo_html = '<img class="skm-events-place__logo" src="' . esc_url( (string) $logo['url'] ) . '" alt="' . esc_attr( $logo_alt ) . '" loading="lazy">';
}

$today      = ( new DateTimeImmutable( 'now', Helpers::tz() ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );
$upcoming   = ( new EventRepository() )->query( [ 'organizer' => [ $post_id ], 'from' => $today, 'limit' => 10, 'page' => 1 ] );
$all_events = Links::archive_url();
// The calendar's Host filter, pre-set to this organizer.
$filtered   = $all_events !== '' ? add_query_arg( 'skm_org[]', (string) $post_id, $all_events ) : '';
$has_info   = $contact !== '' || $phone !== '' || $mailto !== '' || $web !== '';
?>
<div class="skm-events-single skm-events-place skm-events-organizer">
	<article class="skm-events-single__article">
		<header class="skm-events-single__header">
			<?php if ( $all_events !== '' ) : ?>
				<p class="skm-events-single__back"><a href="<?php echo esc_url( $all_events ); ?>"><?php esc_html_e( 'All events', 'skm-events' ); ?></a></p>
			<?php endif; ?>
			<?php if ( $logo_html !== '' ) : ?>
				<figure class="skm-events-place__logo-wrap"><?php echo $logo_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() or escaped above ?></figure>
			<?php endif; ?>
			<h1 class="skm-events-single__title"><?php the_title(); ?></h1>
		</header>

		<?php if ( $locked ) : ?>
			<div class="skm-events-single__content"><?php echo get_the_password_form( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's password form ?></div>
		<?php else : ?>
			<?php if ( trim( $content ) !== '' ) : ?>
				<div class="skm-events-single__content"><?php the_content(); ?></div>
			<?php endif; ?>

			<?php if ( trim( $desc ) !== '' ) : ?>
				<div class="skm-events-single__content skm-events-place__description"><?php echo Text::rich( wp_kses_post( $desc ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored HTML kses'd, then formatted like ACF's acf_the_content (shortcodes, embeds) ?></div>
			<?php endif; ?>

			<?php if ( $has_info ) : ?>
				<aside class="skm-events-single__details" aria-label="<?php esc_attr_e( 'Organizer details', 'skm-events' ); ?>">
					<section class="skm-events-place__contact">
						<h2><?php esc_html_e( 'Contact', 'skm-events' ); ?></h2>
						<ul class="skm-events-place__list">
							<?php if ( $contact !== '' ) : ?>
								<li><span class="skm-events-place__label"><?php esc_html_e( 'Contact:', 'skm-events' ); ?></span> <?php echo esc_html( $contact ); ?></li>
							<?php endif; ?>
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
				</aside>
			<?php endif; ?>

			<section class="skm-events-series__events">
				<h2 class="skm-events-single__section-title"><?php esc_html_e( 'Upcoming events', 'skm-events' ); ?></h2>
				<?php
				echo TemplateLoader::render( 'partials/upcoming.php', [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial
					'occurrences' => $upcoming['occurrences'],
					'empty'       => __( 'This organizer has no upcoming events.', 'skm-events' ),
				] );
				?>
				<?php if ( $upcoming['total'] > 0 && $filtered !== '' ) : ?>
					<p class="skm-events-place__more"><a href="<?php echo esc_url( $filtered ); ?>"><?php esc_html_e( 'Browse their events in the calendar', 'skm-events' ); ?></a></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>
	</article>
</div>
