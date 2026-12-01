<?php
/**
 * Single series page body: the series header (description, status, organizer,
 * venue) then a month-grouped list of the series' UPCOMING events, mirroring
 * the source calendar's series page. The description is a rich-text field,
 * formatted as ACF formatted it (Text::rich()): its shortcodes and pasted
 * video URLs work. A password-protected series shows its title and
 * WordPress's password form until the password is entered. Override as
 * {theme}/skm-events/content/single-series.php.
 *
 * @var int $post_id Series post ID.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Events\EventRepository;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;
use SkmEvents\Frontend\Text;

$locked   = post_password_required( $post_id );
$desc     = (string) Helpers::get_field( 'series_description', $post_id, '' );
$status   = (string) Helpers::get_field( 'series_status', $post_id, 'active' );
$summary  = (string) Helpers::get_field( 'series_date_summary', $post_id, '' );
$org_id   = (int) Helpers::get_field( 'series_organizer', $post_id, 0 );
$venue_id = (int) Helpers::get_field( 'series_venue', $post_id, 0 );

// Upcoming events in this series, sorted soonest-first by the repository.
// Pin 'from' to today so the list stays future-only even when the admin
// "Show past events" option shifts the default window back (matches the
// source calendar's series page). paginate:false renders the full run.
$today       = ( new DateTimeImmutable( 'now', Helpers::tz() ) )->setTime( 0, 0, 0 )->format( 'Y-m-d' );
$occurrences = ( new EventRepository() )->query( [ 'series' => $post_id, 'from' => $today, 'paginate' => false ] )['occurrences'];
$all_events  = Links::archive_url();

// Rendered first so a section never shows a bare heading: the partials print
// nothing for a venue/organizer that is not published (or was deleted).
$venue_html = $venue_id > 0 ? trim( TemplateLoader::render( 'partials/venue.php', [ 'post_id' => $venue_id, 'link' => true ] ) ) : '';
$org_html   = $org_id > 0 ? trim( TemplateLoader::render( 'partials/organizer.php', [ 'post_id' => $org_id, 'link' => true ] ) ) : '';
?>
<div class="skm-events-single skm-events-series">
	<article class="skm-events-single__article">
		<header class="skm-events-single__header">
			<?php if ( $all_events !== '' ) : ?>
				<p class="skm-events-single__back"><a href="<?php echo esc_url( $all_events ); ?>"><?php esc_html_e( 'All events', 'skm-events' ); ?></a></p>
			<?php endif; ?>
			<h1 class="skm-events-single__title"><?php the_title(); ?></h1>
			<?php if ( ! $locked && $status !== 'active' ) : ?>
				<p class="skm-events__status skm-events__status--<?php echo esc_attr( $status ); ?>">
					<strong><?php echo esc_html( ucfirst( $status ) ); ?></strong>
				</p>
			<?php endif; ?>
			<?php if ( ! $locked && $summary !== '' ) : ?>
				<p class="skm-events-series__summary"><?php echo esc_html( $summary ); ?></p>
			<?php endif; ?>
		</header>

		<?php if ( $locked ) : ?>
			<div class="skm-events-single__content"><?php echo get_the_password_form( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's password form ?></div>
		<?php else : ?>
			<?php if ( $desc !== '' ) : ?>
				<div class="skm-events-single__content"><?php echo Text::rich( wp_kses_post( $desc ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored HTML kses'd, then formatted like ACF's acf_the_content (shortcodes, embeds) ?></div>
			<?php endif; ?>

			<?php if ( $org_html !== '' || $venue_html !== '' ) : ?>
				<aside class="skm-events-single__details" aria-label="<?php esc_attr_e( 'Series details', 'skm-events' ); ?>">
					<?php if ( $venue_html !== '' ) : ?>
						<section class="skm-events-single__venues">
							<h2><?php esc_html_e( 'Location', 'skm-events' ); ?></h2>
							<?php echo $venue_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial ?>
						</section>
					<?php endif; ?>
					<?php if ( $org_html !== '' ) : ?>
						<section class="skm-events-single__organizers">
							<h2><?php esc_html_e( 'Organized by', 'skm-events' ); ?></h2>
							<?php echo $org_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial ?>
						</section>
					<?php endif; ?>
				</aside>
			<?php endif; ?>

			<section class="skm-events-series__events">
				<h2 class="skm-events-single__section-title"><?php esc_html_e( 'Upcoming events', 'skm-events' ); ?></h2>
				<?php
				echo TemplateLoader::render( 'partials/upcoming.php', [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial
					'occurrences' => $occurrences,
					'empty'       => __( 'No upcoming events in this series.', 'skm-events' ),
				] );
				?>
			</section>
		<?php endif; ?>
	</article>
</div>
