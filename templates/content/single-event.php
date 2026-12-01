<?php
/**
 * Single event page body. Rendered inside the main loop by Pages::content(),
 * wrapped by the classic wrapper or the block-theme canvas; override as
 * {theme}/skm-events/content/single-event.php.
 *
 * @var int $post_id Event post ID.
 */
declare( strict_types = 1 );
if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Support\Helpers;
use SkmEvents\Frontend\Links;
use SkmEvents\Frontend\TemplateLoader;
use SkmEvents\Frontend\Schema;
use SkmEvents\Frontend\ViewState;
use SkmEvents\Events\EventRepository;
use SkmEvents\Rsvp\RsvpForm;

$tz = Helpers::tz( (string) Helpers::get_field( 'timezone', $post_id, '' ) );

// Feature the next upcoming occurrence (or the most recent past one for a
// finished series), not the series' original first date. Falls back to the
// raw start/end fields if no occurrence resolves.
$repo     = new EventRepository();
$featured = $repo->next_occurrence( $post_id );
if ( $featured !== null ) {
	$start   = $featured->start;
	$end     = $featured->end;
	$all_day = $featured->all_day;
} else {
	$start   = Helpers::parse( (string) Helpers::get_field( 'start_at', $post_id, '' ), $tz );
	$end     = Helpers::parse( (string) Helpers::get_field( 'end_at', $post_id, '' ), $tz );
	$all_day = (bool) Helpers::get_field( 'all_day', $post_id, 0 );
}

// A password-protected event: the_content() prints core's password form in
// place of the body. The notes, the joining details and registration (the
// form and the registration link) are part of what the password protects, so
// they stay hidden until it is entered.
$locked = post_password_required( $post_id );

$status   = (string) Helpers::get_field( 'event_status', $post_id, 'scheduled' );
$status_m = (string) Helpers::get_field( 'event_status_message', $post_id, '' );
$cost     = (string) Helpers::get_field( 'cost', $post_id, '' );
$website  = (string) Helpers::get_field( 'event_website', $post_id, '' );
$reg_url  = $locked ? '' : (string) Helpers::get_field( 'registration_url', $post_id, '' );
$cta_lbl  = (string) Helpers::get_field( 'cta_label', $post_id, '' );
if ( $cta_lbl === '' ) {
	$cta_lbl = (string) Helpers::get_option( 'default_cta_label', __( 'Learn more', 'skm-events' ) );
}
// Published related posts only (Links::related()): a private or draft venue,
// organizer or series attached to the event is never named here.
$venues   = Links::related( Helpers::get_field( 'venues', $post_id, [] ), 'skm_event_venue' );
$orgs     = Links::related( Helpers::get_field( 'organizers', $post_id, [] ), 'skm_event_organizer' );
$series   = Links::related( Helpers::get_field( 'series', $post_id, 0 ), 'skm_event_series' )[0] ?? 0;
$notes    = (string) Helpers::get_field( 'custom_notes', $post_id, '' );
$tags     = get_the_terms( $post_id, 'skm_event_tag' );

// Related upcoming events: others in the same series, else same first
// category. Distinct events, soonest first, max 3. Empty -> section hidden.
$related = $repo->related_upcoming( $post_id, 3 );

// The plugin's own registration form, rendered here exactly once (not through
// the_content, so a theme or another plugin filtering the content cannot
// duplicate or drop it). '' when registration does not apply to this event.
$rsvp = $locked ? '' : ( new RsvpForm() )->render( $post_id );

// Rendered first so a section never shows a bare heading: the partials print
// nothing for a venue/organizer that is not published (or was deleted).
$partials = static fn( string $partial, array $ids ): string => trim( implode( '', array_map(
	static fn( int $id ): string => TemplateLoader::render( $partial, [ 'post_id' => $id, 'link' => true ] ),
	$ids
) ) );
$venue_html = $partials( 'partials/venue.php', $venues );
$org_html   = $partials( 'partials/organizer.php', $orgs );

$all_events = Links::archive_url();
?>
<div class="skm-events-single">
	<article class="skm-events-single__article">
		<header class="skm-events-single__header">
			<?php if ( $all_events !== '' ) : ?>
				<p class="skm-events-single__back"><a href="<?php echo esc_url( $all_events ); ?>"><?php esc_html_e( 'All events', 'skm-events' ); ?></a></p>
			<?php endif; ?>
			<h1 class="skm-events-single__title"><?php the_title(); ?></h1>
			<div class="skm-events-single__when">
				<?php if ( $start ) : ?>
					<time datetime="<?php echo esc_attr( $start->format( 'c' ) ); ?>">
						<?php
						// Compare dates, not timestamps: an event running to
						// the next morning was printing "8:30 pm–5:00 am" on
						// the start date alone, and a week-long conference
						// showed only its first day.
						$spans_days = $end instanceof \DateTimeInterface
							&& $end->setTime( 0, 0 ) > $start->setTime( 0, 0 );

						echo esc_html( $start->format( 'l, F j, Y' ) );

						if ( $spans_days ) {
							echo ' – ' . esc_html( $end->format( 'l, F j, Y' ) );
							if ( ! $all_day ) {
								echo ' · ' . esc_html( $start->format( 'g:i a' ) )
									. ' – ' . esc_html( $end->format( 'g:i a' ) );
							} else {
								echo ' · ' . esc_html__( 'All day', 'skm-events' );
							}
						} elseif ( ! $all_day ) {
							echo ' · ' . esc_html( $start->format( 'g:i a' ) );
							if ( $end && $end > $start ) {
								echo '–' . esc_html( $end->format( 'g:i a' ) );
							}
						} else {
							echo ' · ' . esc_html__( 'All day', 'skm-events' );
						}
						// Times are the event's own wall clock: name its zone
						// when the calendar's differs, as the list cards do, so
						// a 12:30 am Tokyo start that the calendar shows on the
						// previous New York day is not read as local midnight.
						$zone = $all_day ? '' : ViewState::zoneNote( $start, Helpers::tz() );
						if ( $zone !== '' ) {
							echo ' ' . esc_html( $zone );
						}
						?>
					</time>
				<?php endif; ?>
				<?php if ( $status !== 'scheduled' ) : ?>
					<p class="skm-events__status skm-events__status--<?php echo esc_attr( $status ); ?>">
						<strong><?php echo esc_html( ucfirst( $status ) ); ?></strong>
						<?php if ( $status_m !== '' ) : ?><span><?php echo esc_html( $status_m ); ?></span><?php endif; ?>
					</p>
				<?php endif; ?>
			</div>
		</header>

		<?php if ( has_post_thumbnail( $post_id ) ) : ?>
			<figure class="skm-events-single__media"><?php echo get_the_post_thumbnail( $post_id, 'large' ); ?></figure>
		<?php endif; ?>

		<div class="skm-events-single__content"><?php the_content(); ?></div>

		<?php if ( ! $locked && $notes !== '' ) : ?>
			<div class="skm-events-single__notes"><?php echo wp_kses_post( wpautop( $notes ) ); ?></div>
		<?php endif; ?>

		<?php if ( ! $locked ) : ?>
			<?php echo TemplateLoader::render( 'partials/virtual-details.php', [ 'post_id' => $post_id ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial ?>
		<?php endif; ?>

		<?php ob_start(); // the details box is printed only when something is in it ?>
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

			<?php if ( $cost !== '' ) : ?>
				<p class="skm-events-single__cost"><strong><?php esc_html_e( 'Cost:', 'skm-events' ); ?></strong> <?php echo esc_html( $cost ); ?></p>
			<?php endif; ?>

			<?php if ( $reg_url !== '' || $website !== '' ) : ?>
				<div class="skm-events-single__cta-row">
					<?php if ( $reg_url !== '' ) : ?>
						<a class="skm-events-single__cta" href="<?php echo esc_url( $reg_url ); ?>"><?php echo esc_html( $cta_lbl ); ?></a>
					<?php endif; ?>
					<?php if ( $website !== '' ) : ?>
						<a class="skm-events-single__website" href="<?php echo esc_url( $website ); ?>"><?php esc_html_e( 'Event website', 'skm-events' ); ?></a>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( $series > 0 ) : ?>
				<p class="skm-events-single__series"><?php esc_html_e( 'Part of series:', 'skm-events' ); ?>
					<a href="<?php echo esc_url( (string) get_permalink( $series ) ); ?>"><?php echo esc_html( get_the_title( $series ) ); ?></a>
				</p>
			<?php endif; ?>

			<?php echo TemplateLoader::render( 'partials/categories.php', [ 'post_id' => $post_id ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the partial ?>
			<?php if ( is_array( $tags ) && $tags !== [] ) : ?>
				<p class="skm-events-single__terms"><?php esc_html_e( 'Tags:', 'skm-events' ); ?>
					<?php echo wp_kses_post( implode( ', ', array_map( static fn( $t ) => '<a href="' . esc_url( (string) get_term_link( $t ) ) . '">' . esc_html( $t->name ) . '</a>', $tags ) ) ); ?>
				</p>
			<?php endif; ?>
		<?php $details = trim( (string) ob_get_clean() ); ?>
		<?php if ( $details !== '' ) : ?>
			<aside class="skm-events-single__details" aria-label="<?php esc_attr_e( 'Event details', 'skm-events' ); ?>">
				<?php echo $details; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above, as it was buffered ?>
			</aside>
		<?php endif; ?>

		<?php if ( $rsvp !== '' ) : ?>
			<div class="skm-events-single__rsvp">
				<?php if ( ! preg_match( '/<h[1-6][\s>]/i', $rsvp ) ) : // the component normally titles itself; never add a second heading ?>
					<h2 class="skm-events-single__section-title"><?php esc_html_e( 'Registration', 'skm-events' ); ?></h2>
				<?php endif; ?>
				<?php echo $rsvp; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RsvpForm escapes its own markup ?>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $related ) ) : ?>
			<section class="skm-events-single__related">
				<h2><?php esc_html_e( 'Related upcoming events', 'skm-events' ); ?></h2>
				<ul class="skm-events__summary-list">
					<?php foreach ( $related as $rel ) : ?>
						<li class="skm-events__summary-item">
							<a class="skm-events__summary-link" href="<?php echo esc_url( $rel->permalink ); ?>">
								<time class="skm-events__summary-date" datetime="<?php echo esc_attr( $rel->start->format( 'c' ) ); ?>">
									<?php echo esc_html( $rel->start->format( 'M j' ) ); ?>
								</time>
								<span class="skm-events__summary-title"><?php echo esc_html( $rel->title ); ?></span>
								<?php if ( $rel->status !== 'scheduled' ) : ?>
									<span class="skm-events__status skm-events__status--<?php echo esc_attr( $rel->status ); ?>"><?php echo esc_html( ucfirst( $rel->status ) ); ?></span>
								<?php endif; ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>
	</article>
	<?php echo Schema::event_jsonld( $post_id, $start, $end ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD encoded with wp_json_encode ?>
</div>
