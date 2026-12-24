<?php
/**
 * Radio Player, by SoftLab: `[radio_player id="3"]`.
 *
 * Its players are rows of a table of its own, each with its stations.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Takeover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RadioPlayer implements Source {

	/** The corners it gives to all, which nobody chose. */
	private const ROUND = 10;

	public function name(): string {
		return 'Radio Player';
	}

	public function active(): bool {
		return defined( 'RADIO_PLAYER_VERSION' );
	}

	public function shortcodes(): array {
		return array( 'radio_player' );
	}

	public function blocks(): array {
		return array( 'radio-player/radio-player' );
	}

	public function traces(): array {
		return array( '[radio_player ', '<!-- wp:radio-player/radio-player ' );
	}

	public function widget(): string {
		return 'radio_player';
	}

	public function read(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'radio_player_players';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- another plugin's table, by its fixed name; read once, on demand.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}

		$rows = (array) $wpdb->get_results( "SELECT id, status, title, config FROM {$table} ORDER BY id", ARRAY_A );
		// phpcs:enable

		$players = array();

		foreach ( $rows as $row ) {
			// Written by somebody else: nothing in it is made into an object.
			$config = is_serialized( (string) $row['config'] ) ? @unserialize( (string) $row['config'], array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- its own format, which may be broken.

			// One it has switched off shows nothing there either.
			if ( is_array( $config ) && ! empty( $row['status'] ) ) {
				$players[ (int) $row['id'] ] = array( 'title' => Made::line( $row['title'] ) ) + self::made( $config );
			}
		}

		return $players;
	}

	public function from_shortcode( string $tag, array $atts, array $saved ): ?array {
		return $saved[ (int) ( $atts['id'] ?? 0 ) ] ?? null;
	}

	public function from_block( string $name, array $atts, array $saved ): ?array {
		return 'radio-player/radio-player' === $name ? ( $saved[ (int) ( $atts['id'] ?? 0 ) ] ?? Made::player( array() ) ) : null;
	}

	public function from_widget( array $settings, array $saved ): ?array {
		return $saved[ (int) ( $settings['player_id'] ?? 0 ) ] ?? null;
	}

	/**
	 * @param array<string, mixed> $config Its settings for a player.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	public static function made( array $config ): array {
		$items = array();
		$live  = true;

		foreach ( (array) ( $config['stations'] ?? array() ) as $station ) {
			if ( is_array( $station ) ) {
				$picture = Made::address( $station['thumbnail'] ?? '' );
				$title   = Made::line( $station['title'] ?? '' );
				// A recording from the library is one of its "stations" too.
				$live = $live && 'local' !== ( $station['source_type'] ?? 'stream' );

				$items[] = array(
					'src'       => Made::address( $station['stream'] ?? '' ),
					'title'     => 'Station Title' === $title ? '' : $title,
					// The one it puts where there is none goes when it does.
					'thumbnail' => str_contains( $picture, '/plugins/radio-player' ) ? '' : $picture,
				);
			}
		}

		return Made::of(
			$items,
			array(
				'autoplay'     => Made::yes( $config['autoplay'] ?? false ),
				'popup'        => Made::yes( $config['popup_icon'] ?? false ),
				'showVolume'   => Made::yes( $config['volume_control'] ?? true ) ? '' : 'no',
				'borderRadius' => self::ROUND === (int) ( $config['border_radius'] ?? self::ROUND ) ? null : (int) $config['border_radius'],
			) + Made::colours( 'image' === ( $config['bg_type'] ?? '' ) ? '' : ( $config['bg_color'] ?? '' ), $config['text_color'] ?? '', '' ),
			$live
		);
	}
}
