<?php
/**
 * Addresses people gave, and where they go.
 *
 * A table of its own rather than a custom post type: these are rows, not
 * content. They are never edited, never shown on the front end, never queried
 * by taxonomy, and there can be a great many of them. A CPT would put every one
 * into `wp_posts` alongside the site's actual pages, and every listing query
 * would pay for it.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Leads;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LeadRepository {

	private const DB_VERSION_OPTION = 'imagina_player_leads_db';

	/** 2 added where each address has been sent, and when to try again. */
	public const DB_VERSION = 2;

	/*
	 * `deliver_after` is a time, except for these two: an address just given,
	 * and one somebody asked to send again. Both are before any real time, so
	 * they come first, and the new ones before the old.
	 */
	public const JUST_IN = 1;
	public const AGAIN   = 2;

	/** Rows read at a time for the export. */
	private const CHUNK = 1000;

	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'imagina_player_leads';
	}

	public static function maybe_install(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) === self::DB_VERSION ) {
			return;
		}

		self::install_table();
	}

	public static function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		/*
		 * `email` and `list` are unique together, not `email` alone: the same
		 * person can join a course list and a newsletter, and should not have
		 * the second silently dropped because of the first.
		 */
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			list varchar(100) NOT NULL DEFAULT '',
			source_id bigint(20) unsigned NOT NULL DEFAULT 0,
			source_url varchar(255) NOT NULL DEFAULT '',
			position float NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			delivery text,
			deliver_after int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY email_list (email, list),
			KEY created_at (created_at),
			KEY list (list),
			KEY deliver_after (deliver_after)
		) {$collate};";

		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Seconds into a track that can be written to a FLOAT column.
	 *
	 * @param float $position Whatever arrived.
	 */
	public static function sane_position( float $position ): float {
		if ( ! is_finite( $position ) || $position < 0.0 ) {
			return 0.0;
		}

		return min( $position, (float) DAY_IN_SECONDS );
	}

	/**
	 * A name for a list, out of whatever arrived.
	 *
	 * A name, not a sentence: letters, digits and the usual separators, short
	 * enough to be one. Anything else is a stranger's text arriving on the
	 * admin's screen. The letters are those of any language: asking for A to Z
	 * turned “Guía de luz” into “Gua de luz”.
	 *
	 * @param string $given As the form sent it.
	 */
	public static function list_name( string $given ): string {
		return mb_substr( (string) preg_replace( '/[^\p{L}\p{M}\p{N} _-]/u', '', $given ), 0, 50 );
	}

	/**
	 * A name as the column can hold it.
	 *
	 * WordPress refuses a whole row for one letter the table has no room for,
	 * which on a database of another era would be the address lost for the
	 * name of its list.
	 */
	private static function as_kept( string $list ): string {
		global $wpdb;

		$list = mb_substr( $list, 0, 100 );

		if ( ! preg_match( '/[^\x00-\x7F]/', $list ) ) {
			return $list;
		}

		$kept = $wpdb->strip_invalid_text_for_column( self::table_name(), 'list', $list );

		return is_string( $kept ) ? $kept : '';
	}

	/**
	 * Give the lists named before 1.67.1 their letters back.
	 *
	 * They were stored without any that was not plain A to Z, and left like
	 * that every one of them would be two lists from now on: the old addresses
	 * under the broken name and the new ones under the right one. The forms on
	 * the site still say how each was meant to be written. Where two could
	 * have ended up as the same name, nobody can tell whose it is, and it is
	 * left alone.
	 *
	 * @return int How many addresses were moved.
	 */
	public function give_letters_back(): int {
		global $wpdb;

		$lists = array_filter( $this->lists(), static fn( string $list ): bool => '' !== $list );

		if ( array() === $lists ) {
			return 0;
		}

		$meant = array();

		foreach ( self::names_on_the_site() as $name ) {
			// Word for word what was done to it on the way in.
			$broken = substr( (string) preg_replace( '/[^A-Za-z0-9 _-]/', '', $name ), 0, 50 );

			$meant[ $broken ][ self::list_name( $name ) ] = true;
		}

		$moved = 0;

		foreach ( $lists as $list ) {
			$names = array_map( 'strval', array_keys( $meant[ $list ] ?? array() ) );

			if ( 1 !== count( $names ) || $names[0] === $list ) {
				continue;
			}

			// IGNORE: somebody already on the list under its right name stays
			// there once.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
			$moved += (int) $wpdb->query( $wpdb->prepare( 'UPDATE IGNORE ' . self::table_name() . ' SET list = %s WHERE list = %s', self::as_kept( $names[0] ), $list ) );
		}

		return $moved;
	}

	/**
	 * The name of every list a form on the site signs up to: in the blocks of
	 * a page and in what Elementor keeps of its own.
	 *
	 * @return array<int, string>
	 */
	private static function names_on_the_site(): array {
		global $wpdb;

		$names = array();
		$from  = array(
			"SELECT ID AS id, post_content AS text FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content LIKE %s ORDER BY ID LIMIT 20",
			"SELECT m.meta_id AS id, m.meta_value AS text FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type <> 'revision' WHERE m.meta_id > %d AND m.meta_key = '_elementor_data' AND m.meta_value LIKE %s ORDER BY m.meta_id LIMIT 20",
		);

		foreach ( $from as $query ) {
			$last = 0;

			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- the two fixed queries above, once per update.
				$rows = $wpdb->get_results( $wpdb->prepare( $query, $last, '%imagina%"list":"%' ), ARRAY_A );
				$rows = is_array( $rows ) ? $rows : array();

				foreach ( $rows as $row ) {
					$last = (int) $row['id'];

					preg_match_all( '/"list":("(?:[^"\\\\]|\\\\.)*")/', (string) $row['text'], $found );

					foreach ( $found[1] as $written ) {
						$names[] = sanitize_text_field( (string) json_decode( $written ) );
					}
				}
			} while ( 20 === count( $rows ) );
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Record an address.
	 *
	 * Submitting the same address twice is not an error and is not reported as
	 * one: the person did what was asked, and whether we already had it is our
	 * business, not theirs.
	 *
	 * @param array{email: string, list: string, source_id: int, source_url: string, position: float} $lead Lead.
	 */
	public function save( array $lead ): bool {
		global $wpdb;

		$email = sanitize_email( (string) $lead['email'] );

		if ( '' === $email || ! is_email( $email ) ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table, no core API for it.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::table_name() . ' (email, list, source_id, source_url, position, created_at)'
				. ' VALUES (%s, %s, %d, %s, %f, %s)'
				// Not INSERT IGNORE, which would swallow every error including
				// the ones worth knowing about. This swallows exactly one.
				. ' ON DUPLICATE KEY UPDATE id = id',
				$email,
				self::as_kept( (string) $lead['list'] ),
				(int) $lead['source_id'],
				substr( (string) $lead['source_url'], 0, 255 ),
				// A position of INF is a valid float in PHP and a rejected one
				// in MySQL, which turns a form submission into a 500.
				self::sane_position( (float) $lead['position'] ),
				current_time( 'mysql', true )
			)
		);
		// phpcs:enable

		if ( false === $written ) {
			return false;
		}

		/**
		 * Fires after an address has been captured.
		 *
		 * The hook a CRM integration would use. Nothing in the plugin listens to
		 * it; it exists so that sending these somewhere does not mean editing
		 * this file.
		 *
		 * @param string               $email Address.
		 * @param array<string, mixed> $lead  Full lead.
		 */
		do_action( 'imagina_player_lead_captured', $email, $lead );

		return true;
	}

	/**
	 * A page of leads, newest first.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public function page( int $per_page = 50, int $offset = 0, string $list = '' ): array {
		global $wpdb;

		$per_page = max( 1, min( 200, $per_page ) );
		$offset   = max( 0, $offset );
		$table    = self::table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		if ( '' !== $list ) {
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE list = %s ORDER BY id DESC LIMIT %d OFFSET %d", $list, $per_page, $offset ), ARRAY_A );
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE list = %s", $list ) );
		} else {
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		// phpcs:enable

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Every list name that has at least one address in it.
	 *
	 * @return array<int, string>
	 */
	public function lists(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$names = $wpdb->get_col( 'SELECT DISTINCT list FROM ' . self::table_name() . ' ORDER BY list ASC' );

		return is_array( $names ) ? array_map( 'strval', $names ) : array();
	}

	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return (bool) $wpdb->delete( self::table_name(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * What somebody has given, on every list, for them to be told.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function of( string $email, int $limit, int $offset ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE email = %s ORDER BY id LIMIT %d OFFSET %d', $email, $limit, $offset ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * And for it to be forgotten.
	 *
	 * @return int How many rows there were.
	 */
	public function forget( string $email ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return (int) $wpdb->delete( self::table_name(), array( 'email' => $email ), array( '%s' ) );
	}

	/** Every address given longer ago than that. */
	public function purge( int $days ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table_name() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Put an address in line to be sent on, from the beginning.
	 *
	 * In the row itself. Each address used to be a cron event of its own, and
	 * WordPress keeps every event of the site in one option that is read,
	 * added to and written back whole: of thirty people signing up at the same
	 * moment, five were sent on and the rest were lost without a word.
	 */
	public function line_up( string $email, string $list ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table_name() . " SET delivery = '', deliver_after = %d WHERE email = %s AND list = %s",
				self::JUST_IN,
				$email,
				self::as_kept( $list )
			)
		);
		// phpcs:enable
	}

	/**
	 * Send again what did not get there: one address, or every one that is
	 * waiting for another try or was given up on.
	 *
	 * @return int How many were put in line.
	 */
	public function line_up_again( int $id = 0 ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$update = 'UPDATE ' . self::table_name() . ' SET deliver_after = ' . self::AGAIN . ' WHERE ';

		return (int) $wpdb->query( $id > 0 ? $wpdb->prepare( $update . 'id = %d', $id ) : $update . self::undelivered() );
		// phpcs:enable
	}

	/** How many addresses some service has not taken yet. */
	public function unsent(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table_name() . ' WHERE ' . self::undelivered() );
	}

	/** As `encode()` writes them. Fixed text, nothing from outside. */
	private static function undelivered(): string {
		return "( delivery LIKE '%{\"state\":\"failed\"%' OR delivery LIKE '%{\"state\":\"waiting\"%' )";
	}

	/**
	 * What is due to be sent.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function due( int $limit ): array {
		global $wpdb;

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE deliver_after BETWEEN 1 AND %d ORDER BY deliver_after, id LIMIT %d", time(), $limit ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/** When the next one is due, or 0 when nothing is waiting. */
	public function next_due(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		return (int) $wpdb->get_var( 'SELECT MIN(deliver_after) FROM ' . self::table_name() . ' WHERE deliver_after > 0' );
	}

	/**
	 * Take a row, unless somebody else has.
	 *
	 * In one statement, which the database lets only one of two workers win.
	 * It comes back by itself at `$until` if this one dies half way.
	 */
	public function claim( int $id, int $seen, int $until ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table_name() . ' SET deliver_after = %d WHERE id = %d AND deliver_after = %d', $until, $id, $seen ) );
	}

	/**
	 * Write down how it went, and when to try again.
	 *
	 * Only on a row still held: the same person may have signed up again
	 * meanwhile, which starts it over.
	 *
	 * @param array<string, array<string, mixed>> $delivery By service.
	 */
	public function settle( int $id, int $claimed, array $delivery, int $next ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- own table.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table_name() . ' SET delivery = %s, deliver_after = %d WHERE id = %d AND deliver_after = %d',
				array() === $delivery ? '' : (string) wp_json_encode( $delivery ),
				$next,
				$id,
				$claimed
			)
		);
		// phpcs:enable
	}

	/** @return array<string, array<string, mixed>> By service: state, tries, at, message. */
	public static function delivery( mixed $stored ): array {
		$delivery = json_decode( (string) $stored, true );

		return is_array( $delivery ) ? array_filter( $delivery, 'is_array' ) : array();
	}

	/**
	 * Everything, as CSV rows, a thousand at a time.
	 *
	 * Handed over as they are read: a list of a hundred thousand addresses is
	 * not a hundred thousand rows in memory.
	 *
	 * @return \Generator<int, array<int, string>>
	 */
	public function export( string $list = '' ): \Generator {
		global $wpdb;

		// Stored in UTC, and said so: a spreadsheet has no way to know.
		yield array( 'email', 'list', 'source', 'captured (UTC)' );

		$table = self::table_name();
		$last  = PHP_INT_MAX;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
			$rows = '' !== $list
				? $wpdb->get_results( $wpdb->prepare( "SELECT id, email, list, source_url, created_at FROM {$table} WHERE id < %d AND list = %s ORDER BY id DESC LIMIT %d", $last, $list, self::CHUNK ), ARRAY_A )
				: $wpdb->get_results( $wpdb->prepare( "SELECT id, email, list, source_url, created_at FROM {$table} WHERE id < %d ORDER BY id DESC LIMIT %d", $last, self::CHUNK ), ARRAY_A );
			// phpcs:enable

			$rows = is_array( $rows ) ? $rows : array();

			foreach ( $rows as $row ) {
				$last = (int) $row['id'];

				yield array_map( array( self::class, 'csv_cell' ), array( $row['email'], $row['list'], $row['source_url'], $row['created_at'] ) );
			}
		} while ( self::CHUNK === count( $rows ) );
	}

	/**
	 * Neutralise a cell a spreadsheet would treat as a formula.
	 *
	 * An address of `=HYPERLINK(...)` is a real attack on whoever opens the
	 * export, and the person opening it is the site owner.
	 */
	public static function csv_cell( mixed $value ): string {
		$value = (string) $value;

		return '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}
}
