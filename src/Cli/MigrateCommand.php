<?php
declare( strict_types = 1 );

namespace SkmEvents\Cli;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use SkmEvents\Migrate\Migrator;
use SkmEvents\Migrate\TecSource;

/**
 * `wp skm-events migrate-tec`: the same migration as Events -> Migrate from
 * The Events Calendar, plus a dev-only option to read another database.
 */
final class MigrateCommand {

	private const BATCH = 50;

	/**
	 * Migrate The Events Calendar data into SKM Events.
	 *
	 * Dry run by default: reports what would be created, updated or trashed and
	 * writes nothing. Refuses a source that is not the origin of content already
	 * migrated here.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Write the changes.
	 *
	 * [--source-db=<name>]
	 * : Read TEC from another database on this MySQL server (e.g. a production
	 * snapshot), using this site's database credentials. Default: this site's database.
	 *
	 * [--source-prefix=<prefix>]
	 * : Table prefix in --source-db. Default: detected from its options table.
	 *
	 * [--source-is=<url>]
	 * : Treat the source as the site at <url>. Each migrated item records the
	 * site that last wrote it, and only that site may update or trash it. Use
	 * this only when the source really is that site under another address (e.g.
	 * a snapshot whose URLs were search-replaced).
	 *
	 * [--verbose]
	 * : Print every changed item, not only the totals.
	 *
	 * ## EXAMPLES
	 *
	 *     wp skm-events migrate-tec
	 *     wp skm-events migrate-tec --apply
	 *     wp skm-events migrate-tec --source-db=prod_snapshot --apply
	 *     wp skm-events migrate-tec --source-db=snapshot_local_urls --source-is=https://example.org
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function __invoke( array $args, array $assoc ): void {
		// The write switch: a bare --apply and true/1/yes/on apply; --apply=false, =no, =maybe or any other value is a dry run.
		$apply   = filter_var( \WP_CLI\Utils\get_flag_value( $assoc, 'apply', false ), FILTER_VALIDATE_BOOLEAN );
		$verbose = filter_var( \WP_CLI\Utils\get_flag_value( $assoc, 'verbose', false ), FILTER_VALIDATE_BOOLEAN );
		$alias   = isset( $assoc['source-is'] ) ? (string) $assoc['source-is'] : null;
		// Before the source database is opened: a bad address must not depend on what the database holds.
		if ( $alias !== null && ( filter_var( $alias, FILTER_VALIDATE_URL ) === false || ! in_array( strtolower( (string) parse_url( $alias, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true ) ) ) {
			\WP_CLI::error( "--source-is must be a URL (http or https) such as https://example.org; got '$alias'." );
		}

		try {
			$source = isset( $assoc['source-db'] )
				? TecSource::for_database( (string) $assoc['source-db'], (string) ( $assoc['source-prefix'] ?? '' ) )
				: TecSource::for_site();
			if ( ! $source->is_available() ) {
				\WP_CLI::error( 'No The Events Calendar events found in the source database.' );
			}
			if ( $alias !== null ) {
				\WP_CLI::log( sprintf( 'Treating the source (siteurl %1$s) as %2$s.', $source->site_url(), $alias ) );
				$source->identify_as( $alias );
			}
			$migrator = new Migrator( $source );
			// Only this site's own TEC tables are left behind by its cutover.
			$warning = isset( $assoc['source-db'] ) ? '' : $migrator->post_cutover_warning();
			if ( $warning !== '' ) {
				\WP_CLI::warning( $warning );
			}
			$this->run( $migrator, $apply, $verbose );
		} catch ( \WP_CLI\ExitException $e ) {
			throw $e; // WP_CLI::error()/success() above, when run in-process (runcommand)
		} catch ( \Throwable $e ) {
			// Origin refusal, a failed read, or a missing InnoDB engine: stop, non-zero.
			\WP_CLI::error( $e->getMessage() );
		}
	}

	private function run( Migrator $migrator, bool $apply, bool $verbose ): void {
		if ( ! $apply ) {
			\WP_CLI::log( 'DRY RUN: counts are what --apply would do. Nothing is written.' );
		}
		[ $matched, $migrated ] = $migrator->origin_match();
		if ( $migrated > 0 ) {
			\WP_CLI::log( sprintf( 'Source matches %d of %d items already migrated here.', $matched, $migrated ) );
		}
		$errors = 0;
		$images = [ 'reused' => 0, 'sideloaded' => 0, 'failed' => 0 ];
		foreach ( Migrator::PHASES as $phase ) {
			$totals  = [ 'created' => 0, 'updated' => 0, 'trashed' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0 ];
			$notices = [];
			$offset  = 0;
			do {
				$r = $migrator->process( $phase, $offset, self::BATCH, $apply );
				foreach ( $totals as $k => $v ) {
					$totals[ $k ] += $r[ $k ];
				}
				foreach ( $images as $k => $v ) {
					$images[ $k ] += $r['images'][ $k ];
				}
				$notices = array_values( array_unique( array_merge( $notices, $r['notices'] ) ) );
				foreach ( $r['rows'] as $row ) {
					if ( $row['action'] === 'error' ) {
						\WP_CLI::warning( sprintf( '%s %s #%d %s: %s', $phase, $row['kind'], $row['tec_id'], $row['title'], (string) ( $row['error'] ?? implode( '; ', $row['warnings'] ?? [] ) ) ) );
					} elseif ( $verbose && $row['action'] !== 'unchanged' ) {
						\WP_CLI::log( sprintf(
							'  %-9s %-9s #%-9d %s%s%s',
							$row['action'],
							$row['kind'],
							$row['tec_id'],
							$row['title'],
							isset( $row['reason'] ) ? '  (' . $row['reason'] . ')' : '',
							$row['warnings'] ? '  [' . implode( '; ', $row['warnings'] ) . ']' : ''
						) );
					}
				}
				$offset += $r['processed'];
			} while ( ! $r['done'] && $r['processed'] > 0 );

			$errors += $totals['errors'];
			\WP_CLI::log( sprintf(
				'%-10s created %d, updated %d, trashed %d, unchanged %d, skipped %d, errors %d',
				$phase,
				$totals['created'],
				$totals['updated'],
				$totals['trashed'],
				$totals['unchanged'],
				$totals['skipped'],
				$totals['errors']
			) );
			foreach ( $notices as $notice ) {
				\WP_CLI::warning( $notice );
			}
		}
		\WP_CLI::log( sprintf( 'Images: %d reused, %d downloaded, %d failed (retried on the next run).', $images['reused'], $images['sideloaded'], $images['failed'] ) );

		if ( $errors > 0 ) {
			\WP_CLI::error( sprintf( '%d item(s) failed and were rolled back; see the warnings above. Re-run to retry them.', $errors ) );
		}
		\WP_CLI::success( $apply ? 'Migration applied.' : 'Dry run complete. Nothing was written; re-run with --apply.' );
	}
}
