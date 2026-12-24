<?php
/**
 * HTML5 Audio Player, by bPlugins: `[player id="12"]`, `[audio_player file="…"]`.
 *
 * Its players are posts with their settings beside them, its stations are
 * posts with a block in them, and it has blocks for a player, a list and a
 * station that keep everything themselves.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Takeover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Html5AudioPlayer implements Source {

	/** What it writes where nothing has been. */
	private const UNSAID = array( 'audio title', 'audio title will go here', 'title', 'station title 514.001fm', 'author name', 'artist' );

	/** The corners it gives to all, which nobody chose. */
	private const ROUND = 10;

	/** What is behind every one of its designs but the first. */
	private const DARK = '#161616';

	public function name(): string {
		return 'HTML5 Audio Player';
	}

	public function active(): bool {
		return defined( 'H5AP_VERSION' );
	}

	public function shortcodes(): array {
		return array( 'player', 'h5ap_player', 'audio_player', 'h5ap_audio_player', 'bypass_audio_player', 'h5ap_radio_player' );
	}

	public function blocks(): array {
		return array( 'h5ap/existing', 'h5ap/audioplayer', 'h5ap/audioplaylist', 'h5ap/radio-player' );
	}

	public function traces(): array {
		return array( '[player id=', '[h5ap_', '[audio_player ', '[bypass_audio_player ', '<!-- wp:h5ap/' );
	}

	public function widget(): string {
		return 'SimpleAudioPlayer';
	}

	public function read(): array {
		global $wpdb;

		// By hand: once that plugin is off, these types are nobody's.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read once, on demand.
		$posts   = (array) $wpdb->get_results( "SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_type IN ( 'audioplayer', 'radioplayer' ) AND post_status = 'publish' AND post_password = '' ORDER BY ID", ARRAY_A );
		$players = array();

		foreach ( $posts as $post ) {
			$id   = (int) $post['ID'];
			$meta = 'audioplayer' === $post['post_type'] ? get_post_meta( $id, '_h5ap_plyr', true ) : null;
			$made = is_array( $meta ) ? self::made( $meta ) : null;

			// Its stations are a post with a block in it.
			foreach ( null === $made ? parse_blocks( (string) $post['post_content'] ) : array() as $block ) {
				$made ??= $this->from_block( (string) ( $block['blockName'] ?? '' ), (array) ( $block['attrs'] ?? array() ), array() );
			}

			if ( null !== $made ) {
				$players[ $id ] = array( 'title' => Made::line( $post['post_title'] ) ) + $made;
			}
		}

		return $players;
	}

	public function from_shortcode( string $tag, array $atts, array $saved ): ?array {
		$id = (int) ( $atts['id'] ?? 0 );

		if ( ! str_ends_with( $tag, 'audio_player' ) ) {
			return $saved[ $id ] ?? null;
		}

		$src = (string) ( $atts['file'] ?? '' );

		// The one it keeps beside a post, of a post everybody may read.
		if ( '' === $src && $id > 0 && 'publish' === get_post_status( $id ) && ! post_password_required( $id ) ) {
			$src = (string) get_post_meta( $id, '_ahp_quick-audio-file', true );
		}

		return self::block(
			array(
				'source'    => '' !== $src ? $src : (string) ( $atts['src'] ?? '' ),
				'repeat'    => Made::yes( $atts['repeat'] ?? '' ),
				'preload'   => (string) ( $atts['preload'] ?? '' ),
				'startTime' => (int) ( $atts['start_time'] ?? 0 ),
				'width'     => (string) ( $atts['width'] ?? '' ),
				'controls'  => '' === (string) ( $atts['controls'] ?? '' ) ? null : array_fill_keys( array_map( 'trim', explode( ',', (string) $atts['controls'] ) ), true ),
			)
		);
	}

	public function from_block( string $name, array $atts, array $saved ): ?array {
		return match ( $name ) {
			'h5ap/existing'      => $saved[ (int) ( $atts['selectedPlayer'] ?? 0 ) ] ?? Made::player( array() ),
			'h5ap/audioplayer'   => self::block( $atts ),
			'h5ap/radio-player'  => self::station( $atts ),
			'h5ap/audioplaylist' => self::playlist( $atts ),
			default              => null,
		};
	}

	public function from_widget( array $settings, array $saved ): ?array {
		$file = $settings['baudio_url'] ?? '';

		return self::block(
			array(
				'source'       => is_array( $file ) ? ( $file['url'] ?? '' ) : $file,
				'title'        => $settings['baudio_audio_title'] ?? '',
				'repeat'       => Made::yes( $settings['baudio_repeat'] ?? '' ),
				'muted'        => Made::yes( $settings['baudio_muted'] ?? '' ),
				'autoplay'     => Made::yes( $settings['baudio_autoplay'] ?? '' ),
				'primaryColor' => $settings['primary'] ?? '',
				'bgColor'      => $settings['background'] ?? '',
			)
		);
	}

	/**
	 * A player of its Players screen.
	 *
	 * @param array<string, mixed> $meta Its settings.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	public static function made( array $meta ): array {
		$bar   = 'opt-3' === ( $meta['h5ap_player_type'] ?? '' );
		$width = (array) ( $meta['width'] ?? array() );
		$had   = $meta['controls'] ?? null;

		return self::block(
			array(
				'source'        => $meta['h5vp_default_audio'] ?? '',
				'title'         => $meta[ $bar ? 'title_sticky' : 'title' ] ?? '',
				'skin'          => $meta['standard_skin'] ?? '',
				'artist'        => $bar ? '' : ( $meta['author'] ?? '' ),
				'poster'        => $meta[ $bar ? 'poster_sticky' : 'sticky_poster' ] ?? '',
				'hideThumbnail' => Made::yes( $meta['hide_poster'] ?? false ),
				'repeat'        => Made::yes( $meta['repeat'] ?? false ),
				'autoplay'      => Made::yes( $meta['autoplay'] ?? false ),
				'muted'         => Made::yes( $meta['muted'] ?? false ),
				'preload'       => $meta['preload'] ?? '',
				'primaryColor'  => $meta['primary_color'] ?? '',
				'textColor'     => $meta['color'] ?? '',
				'bgColor'       => $meta[ $bar ? 'sticky_simple_background' : 'background' ] ?? '',
				'isSticky'      => $bar || Made::yes( $meta['enable_sticky'] ?? false ),
				'controls'      => is_array( $had ) ? array_fill_keys( array_filter( $had, 'is_string' ), true ) : null,
				'width'         => is_numeric( $width['width'] ?? null ) ? $width['width'] . ( $width['unit'] ?? 'px' ) : '',
				'radius'        => self::ROUND === (int) ( $meta['radius'] ?? self::ROUND ) ? '' : $meta['radius'],
			)
		);
	}

	/**
	 * Its block of one audio, whose attributes everything above is put into.
	 *
	 * @param array<string, mixed> $atts Its attributes.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	private static function block( array $atts ): array {
		$had  = is_array( $atts['controls'] ?? null ) ? $atts['controls'] : null;
		$dark = ! in_array( strtolower( Made::line( $atts['skin'] ?? '' ) ), array( '', 'default' ), true ) && empty( $atts['isSticky'] );
		$with = static fn( string ...$names ): bool => null === $had || array() !== array_filter( array_intersect_key( $had, array_flip( $names ) ) );

		return Made::player(
			array(
				'src'           => $atts['source'] ?? '',
				'title'         => self::said( $atts['title'] ?? '' ),
				'artist'        => self::said( $atts['artist'] ?? '' ),
				'thumbnail'     => empty( $atts['hideThumbnail'] ) ? Made::address( $atts['poster'] ?? '' ) : '',
				'showThumbnail' => empty( $atts['hideThumbnail'] ) ? '' : 'no',
				'autoplay'      => ! empty( $atts['autoplay'] ),
				'loop'          => ! empty( $atts['repeat'] ),
				'muted'         => ! empty( $atts['muted'] ),
				'startTime'     => (float) Made::line( $atts['startTime'] ?? 0 ) ?: null,
				'preload'       => in_array( $atts['preload'] ?? '', array( 'none', 'auto' ), true ) ? $atts['preload'] : '',
				'sticky'        => empty( $atts['isSticky'] ) ? '' : 'yes',
				'borderRadius'  => (int) Made::line( $atts['radius'] ?? 0 ) ?: null,
				'showVolume'    => $with( 'volume', 'mute' ) ? '' : 'no',
				'showTime'      => $with( 'current-time', 'duration' ) ? '' : 'no',
				// It is offered there only when it was asked for.
				'showDownload'  => null !== $had && $with( 'download' ) ? 'yes' : 'no',
				Made::WIDTH     => 1 === preg_match( '/^\d+(\.\d+)?(px|em|rem)$/', Made::line( $atts['width'] ?? '' ) ) ? $atts['width'] : '',
			) + Made::colours( ( $atts['bgColor'] ?? '' ) ?: ( $dark ? self::DARK : '' ), $atts['textColor'] ?? '', $atts['primaryColor'] ?? '' )
		);
	}

	/**
	 * Its block of one station.
	 *
	 * @param array<string, mixed> $atts Its attributes.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	private static function station( array $atts ): array {
		return Made::player(
			array(
				'src'       => $atts['source'] ?? '',
				'station'   => true,
				'title'     => self::said( $atts['title'] ?? '' ),
				'thumbnail' => Made::address( $atts['poster'] ?? '' ),
				'autoplay'  => ! empty( $atts['autoplay'] ),
				'sticky'    => empty( $atts['isSticky'] ) ? '' : 'yes',
			)
		);
	}

	/**
	 * Its block of several, or of a podcast.
	 *
	 * @param array<string, mixed> $atts Its attributes.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	private static function playlist( array $atts ): array {
		$feed = Made::address( $atts['podcastRssUrl'] ?? '' );

		if ( '' !== $feed && 'self-hosted' !== ( $atts['sourceType'] ?? 'self-hosted' ) ) {
			return Made::made(
				Made::LIST,
				array(
					'source' => \ImaginaPlayer\Playlist\Automatic::FEED,
					'feed'   => $feed,
				) + ( (int) ( $atts['podcastLimit'] ?? 0 ) > 0 ? array( 'number' => (int) $atts['podcastLimit'] ) : array() )
			);
		}

		$items = array();

		foreach ( (array) ( $atts['audios'] ?? array() ) as $audio ) {
			if ( is_array( $audio ) ) {
				$items[] = array(
					'src'       => Made::address( $audio['source'] ?? '' ),
					'title'     => self::said( $audio['title'] ?? '' ),
					'artist'    => self::said( $audio['artist'] ?? '' ),
					'thumbnail' => Made::address( $audio['poster'] ?? '' ),
				);
			}
		}

		return Made::of( $items, array( 'accent' => Made::colours( '', '', $atts['primaryColor'] ?? '' )['accent'] ), false );
	}

	/** @param mixed $line As somebody wrote it, or as it came. */
	private static function said( $line ): string {
		$line = Made::line( $line );

		return in_array( strtolower( $line ), self::UNSAID, true ) ? '' : $line;
	}
}
