<?php
declare( strict_types = 1 );

namespace SkmEvents\Import;

if ( defined( 'ABSPATH' ) === false && PHP_SAPI !== 'cli' ) { exit; }

require_once __DIR__ . '/ImportStatus.php';
require_once __DIR__ . '/TecRecurrenceParser.php';

/**
 * Maps one TEC event row (associative, keyed like the old CSV export; see
 * TecRows::post_row) into a prepared-event array the Migrator can write.
 * WordPress-free and unit-tested. All text is carried verbatim;
 * escaping/sanitization happens at the WP write boundary.
 */
final class EventMapper {

	use ImportStatus;

	private TecRecurrenceParser $recurrence;

	public function __construct( ?TecRecurrenceParser $recurrence = null ) {
		$this->recurrence = $recurrence ?? new TecRecurrenceParser();
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$get = static fn( string $k ): string => trim( (string) ( $row[ $k ] ?? '' ) );

		$tecId  = (int) $get( 'ID' );
		$status = $get( 'Status' );
		$result = [
			'tec_id'       => $tecId,
			'importable'   => true,
			'skip_reason'  => '',
			'post'         => [],
			'fields'       => [],
			// TEC stores multiple venues/organizers as REPEATED postmeta rows. The
			// export joins them with '|', so split into lists here. The singular
			// keys are kept (first value only) so anything still reading them keeps
			// working; the importer uses the plural lists.
			'venue_tec_id'  => $this->firstId( $get( '_EventVenueID' ) ),
			'org_tec_id'    => $this->firstId( $get( '_EventOrganizerID' ) ),
			'venue_tec_ids' => $this->relationIds( $get( '_EventVenueID' ) ),
			'org_tec_ids'   => $this->relationIds( $get( '_EventOrganizerID' ) ),
			// An existing attachment id is preferred over the URL: when the source
			// and destination are the same install (as in this migration) the
			// attachment already exists, so re-downloading it would duplicate ~51MB
			// of originals and discard the alt text and captions already on them.
			// The URL stays as the fallback for a genuine cross-site import.
			'thumb_id'     => $this->firstId( $get( '_thumbnail_id' ) ),
			'image_url'    => $this->firstId( $get( 'Image URL' ) ),
			'warnings'     => [],
		];

		// Drafts and other editable states migrate and keep their status. Only
		// trashed/auto-draft rows are skipped — see the ImportStatus trait.
		if ( ! $this->statusImportable( $status ) ) {
			$result['importable']  = false;
			$result['skip_reason'] = 'non-importable (' . $status . ')';
			return $result;
		}

		$result['post'] = [
			'post_title'   => $get( 'Title' ),
			'post_content' => (string) ( $row['Content'] ?? '' ),
			'post_excerpt' => (string) ( $row['Excerpt'] ?? '' ),
			'post_date'    => $get( 'Date' ),
			'post_status'  => $this->importStatus( $status ),
		];

		$fields = [
			'start_at'     => $get( '_EventStartDate' ),
			'end_at'       => $get( '_EventEndDate' ),
			'all_day'      => $this->allDay( $get( '_EventAllDay' ) ),
			// Carry the source timezone through. Displayed times are unaffected either
			// way (TEC stores local wall-clock and we re-anchor the same wall-clock),
			// but this field feeds the _skm_start_ts sort key and the ICS feed's UTC
			// conversion, which are wrong by the zone offset if everything is stamped
			// as New York. Malformed values (the export carries a few "UTC+1"-style
			// migration artifacts) are absorbed by Helpers::tz(), which try/catches
			// each candidate and falls back to the plugin/site timezone.
			'timezone'     => $get( '_EventTimezone' ) !== '' ? $get( '_EventTimezone' ) : 'America/New_York',
			'event_status' => 'scheduled',
			// TEC has two pin flags: "Featured" and "Sticky in Month View"
			// (menu_order -1). SKM has one; either flag sets it.
			'featured'     => ( $get( '_tribe_featured' ) === '1' || $get( 'Menu Order' ) === '-1' ) ? '1' : '0',
		];
		if ( $get( '_EventURL' ) !== '' ) {
			$fields['event_website'] = $get( '_EventURL' );
		}
		if ( $get( '_EventCost' ) !== '' ) {
			$fields['cost'] = $get( '_EventCost' );
		}

		$rec                = $this->recurrence->parse( $get( '_EventRecurrence' ), $get( '_EventStartDate' ) );
		$fields             = array_merge( $fields, $rec['fields'] );
		$result['warnings'] = array_merge( $result['warnings'], $rec['warnings'] );

		$result['fields'] = $fields;

		return $result;
	}

	private function allDay( string $raw ): string {
		$raw = strtolower( $raw );
		return ( $raw === '1' || $raw === 'yes' || $raw === 'true' ) ? '1' : '0';
	}

	/**
	 * Relation ids from a '|'-joined cell.
	 *
	 * Unlike tags(), a literal '0' is dropped: TEC writes 0 to mean "no venue /
	 * no organizer", and treating it as an id costs a lookup per event and
	 * misreports the reference tally.
	 *
	 * @return string[]
	 */
	private function relationIds( string $raw ): array {
		return array_values( array_filter( $this->tags( $raw ), static fn( $s ) => $s !== '0' ) );
	}

	/** First value of a '|'-joined cell, for the legacy singular keys. */
	private function firstId( string $raw ): string {
		$parts = $this->relationIds( $raw );
		return $parts[0] ?? '';
	}

	/**
	 * 'A|B' -> ['A','B']; empty -> [].
	 *
	 * @return string[]
	 */
	private function tags( string $raw ): array {
		if ( $raw === '' ) {
			return [];
		}
		return array_values( array_filter( array_map( 'trim', explode( '|', $raw ) ), static fn( $s ) => $s !== '' ) );
	}
}
