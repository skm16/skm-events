<?php
/**
 * Test utility: a throwaway database shaped like a WordPress site with The
 * Events Calendar data, used as a TecSource in integration tests. It lives on
 * the site's own MySQL server and is removed by drop(). Never loaded by the plugin.
 */

namespace SkmTest;

final class TecFixtureDb {

	/** Fixture IDs start here, far above any real post/term ID on the sites in use. */
	public const ID_BASE = 900000000;

	public string $name   = '';
	public string $prefix = 'wp_';
	public \wpdb $db;

	/**
	 * Fixed, historical, timezone-consistent publish dates (New York is UTC-5 in
	 * January). A UTC "now" in the local column would read as a future time on a
	 * New York site and turn 'publish' into 'future'. Each fixture gets its own
	 * day (and slug pattern) so fixtures that share IDs don't share identities.
	 */
	public string $postDate    = '';
	public string $postDateGmt = '';

	/** Distinct per fixture: provenance tells fixtures apart by it. Port 9 refuses connections, so downloads fail fast. */
	public string $siteUrl = '';

	private static int $seq = 0;
	private int $n          = 0;
	private int $nextId     = self::ID_BASE;

	public static function create( string $siteUrl = '' ): self {
		global $wpdb;
		$fx              = new self();
		$fx->n           = ++self::$seq;
		$day             = ( ( $fx->n - 1 ) % 28 ) + 1;
		$fx->postDate    = sprintf( '2024-01-%02d 10:00:00', $day );
		$fx->postDateGmt = sprintf( '2024-01-%02d 15:00:00', $day );
		$fx->siteUrl     = $siteUrl !== '' ? $siteUrl : "http://127.0.0.1:9/fx-{$fx->n}";
		$fx->name        = 'skm_tec_fx_' . bin2hex( random_bytes( 4 ) );
		$wpdb->query( "CREATE DATABASE `{$fx->name}`" );
		foreach ( [ 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'options' ] as $t ) {
			$wpdb->query( "CREATE TABLE `{$fx->name}`.`{$fx->prefix}{$t}` LIKE `" . DB_NAME . "`.`{$wpdb->prefix}{$t}`" );
		}
		$wpdb->query( "CREATE TABLE `{$fx->name}`.`{$fx->prefix}tec_series_relationships` (
			relationship_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			series_post_id BIGINT UNSIGNED NOT NULL,
			event_id BIGINT UNSIGNED NOT NULL,
			event_post_id BIGINT UNSIGNED NOT NULL )" );
		$fx->db = new \wpdb( DB_USER, DB_PASSWORD, $fx->name, DB_HOST );
		$fx->db->insert( "{$fx->prefix}options", [ 'option_name' => 'siteurl', 'option_value' => $fx->siteUrl, 'autoload' => 'yes' ] );
		return $fx;
	}

	/** Insert a post; $fields may override 'ID'. Meta values may be a string or a list (repeated rows). */
	public function post( string $type, array $fields = [], array $meta = [] ): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		$id  = (int) ( $fields['ID'] ?? $this->nextId++ );
		$this->db->insert( "{$this->prefix}posts", array_merge( [
			'ID' => $id, 'post_author' => 1, 'post_date' => $this->postDate, 'post_date_gmt' => $this->postDateGmt,
			'post_content' => '', 'post_title' => 'Fixture ' . $id, 'post_excerpt' => '',
			'post_status' => 'publish', 'post_name' => "fixture-{$this->n}-{$id}", 'to_ping' => '', 'pinged' => '',
			'post_modified' => $now, 'post_modified_gmt' => $now, 'post_content_filtered' => '',
			'post_type' => $type, 'menu_order' => 0, 'guid' => '',
		], $fields ) );
		foreach ( $meta as $key => $values ) {
			foreach ( (array) $values as $v ) {
				$this->db->insert( "{$this->prefix}postmeta", [ 'post_id' => $id, 'meta_key' => $key, 'meta_value' => (string) $v ] );
			}
		}
		return $id;
	}

	public function update_post( int $id, array $fields ): void {
		$this->db->update( "{$this->prefix}posts", $fields, [ 'ID' => $id ] );
	}

	/** Delete a post and its meta outright (as an emptied TEC trash would). */
	public function delete_post( int $id ): void {
		$this->db->delete( "{$this->prefix}postmeta", [ 'post_id' => $id ] );
		$this->db->delete( "{$this->prefix}posts", [ 'ID' => $id ] );
	}

	public function set_meta( int $id, string $key, string $value ): void {
		$this->delete_meta( $id, $key );
		$this->db->insert( "{$this->prefix}postmeta", [ 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ] );
	}

	public function delete_meta( int $id, string $key ): void {
		$this->db->delete( "{$this->prefix}postmeta", [ 'post_id' => $id, 'meta_key' => $key ] );
	}

	/** Insert a term; term_id and term_taxonomy_id are the same number. Meta values may be a string or a list. */
	public function term( string $taxonomy, string $name, string $slug, int $parent = 0, array $meta = [], string $description = '' ): int {
		$id = $this->nextId++;
		$this->db->insert( "{$this->prefix}terms", [ 'term_id' => $id, 'name' => $name, 'slug' => $slug, 'term_group' => 0 ] );
		$this->db->insert( "{$this->prefix}term_taxonomy", [ 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => $taxonomy, 'description' => $description, 'parent' => $parent, 'count' => 0 ] );
		foreach ( $meta as $key => $values ) {
			foreach ( (array) $values as $v ) {
				$this->db->insert( "{$this->prefix}termmeta", [ 'term_id' => $id, 'meta_key' => $key, 'meta_value' => (string) $v ] );
			}
		}
		return $id;
	}

	public function relate( int $objectId, int $termId ): void {
		$this->db->insert( "{$this->prefix}term_relationships", [ 'object_id' => $objectId, 'term_taxonomy_id' => $termId, 'term_order' => 0 ] );
	}

	public function series( int $eventId, int $seriesId ): void {
		$this->db->insert( "{$this->prefix}tec_series_relationships", [ 'series_post_id' => $seriesId, 'event_id' => $eventId, 'event_post_id' => $eventId ] );
	}

	/** Make a table unreadable (or readable again) to simulate a read failure. */
	public function rename_table( string $from, string $to ): void {
		$this->db->query( "RENAME TABLE `{$this->prefix}{$from}` TO `{$this->prefix}{$to}`" );
	}

	public function drop(): void {
		global $wpdb;
		$wpdb->query( "DROP DATABASE IF EXISTS `{$this->name}`" );
	}
}
