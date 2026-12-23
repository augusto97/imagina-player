<?php
/**
 * A feed's covers, kept here and at the size they are shown.
 *
 * A podcast's cover is three thousand pixels across, because that is what the
 * stores ask for, and each episode may have its own: ten of them in a list of
 * small squares were ten megabytes, asked of somebody else's server by every
 * visitor. Fetched once, by a scheduled event, and made small. Until then the
 * list shows the ones it was given.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Playlist;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Covers {

	/** The cron hook they are fetched on. */
	public const FETCH_HOOK = 'imagina_player_fetch_covers';

	/** The longest side: a card in the grid, on a screen with twice the dots. */
	private const SIZE = 480;

	/** Fetched in one go, and how large one may be. */
	private const AT_ONCE = 10;

	private const HEAVIEST = 15 * MB_IN_BYTES;

	/** Days one that no list has asked for is kept. */
	private const KEPT = 60;

	/**
	 * These tracks with the covers kept here, where there is one; the rest
	 * are sent for.
	 *
	 * @param array<int, array<string, mixed>> $items The ones a list shows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function on( array $items ): array {
		$folder  = set_url_scheme( (string) wp_get_upload_dir()['baseurl'] ) . '/imagina-player/covers/';
		$home    = wp_parse_url( home_url(), PHP_URL_HOST );
		$missing = array();

		foreach ( $items as $index => $item ) {
			$url  = (string) $item['thumbnail'];
			$file = self::file( $url );

			if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) === $home ) {
				continue;
			}

			if ( ! is_readable( $file ) ) {
				$missing[ $url ] = true;
				continue;
			}

			$items[ $index ]['thumbnail'] = $folder . self::name( $url );

			// Still wanted: `purge()` goes by when it last was.
			if ( filemtime( $file ) < time() - WEEK_IN_SECONDS ) {
				touch( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}

		$missing = array_filter( array_keys( $missing ), static fn( string $url ): bool => false === get_transient( 'imgp_cover_' . md5( $url ) ) );

		if ( array() !== $missing ) {
			wp_schedule_single_event( time(), self::FETCH_HOOK, array( array_values( $missing ) ) );
		}

		return $items;
	}

	/** @param mixed $urls */
	public static function fetch( $urls = array() ): void {
		$urls = array_values( array_filter( (array) $urls, static fn( $url ): bool => is_string( $url ) && ! is_readable( self::file( $url ) ) ) );
		$some = false;

		foreach ( array_slice( $urls, 0, self::AT_ONCE ) as $url ) {
			$some = self::keep( $url ) || $some;
		}

		if ( count( $urls ) > self::AT_ONCE ) {
			wp_schedule_single_event( time() + 5, self::FETCH_HOOK, array( array_slice( $urls, self::AT_ONCE ) ) );
		}

		if ( $some ) {
			// Which feed asked is not said, and it is once per cover.
			Automatic::changed( 'feed:' );
		}
	}

	private static function keep( string $url ): bool {
		// Asked for once a week at most when it cannot be had.
		set_transient( 'imgp_cover_' . md5( $url ), 1, WEEK_IN_SECONDS );

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$draft = wp_tempnam( 'imagina-cover' );
		$reply = wp_safe_remote_get( $url, array( 'timeout' => 15, 'stream' => true, 'filename' => $draft, 'limit_response_size' => self::HEAVIEST ) );
		$file  = self::file( $url );
		$kept  = false;

		if ( ! is_wp_error( $reply ) && 200 === (int) wp_remote_retrieve_response_code( $reply ) && filesize( $draft ) < self::HEAVIEST && wp_mkdir_p( dirname( $file ) ) ) {
			// Read as a picture and written as one, whatever it said it was.
			$picture = wp_get_image_editor( $draft );

			if ( ! is_wp_error( $picture ) ) {
				$picture->resize( self::SIZE, self::SIZE, false );
				$picture->set_quality( 82 );

				$kept = ! is_wp_error( $picture->save( $file, 'image/jpeg' ) ) && is_readable( $file );
			}
		}

		wp_delete_file( $draft );

		if ( $kept ) {
			delete_transient( 'imgp_cover_' . md5( $url ) );
		}

		return $kept;
	}

	private static function name( string $url ): string {
		return md5( $url ) . '.jpg';
	}

	private static function file( string $url ): string {
		return wp_get_upload_dir()['basedir'] . '/imagina-player/covers/' . self::name( $url );
	}

	/** Those no list has asked for in a long time. */
	public static function purge(): void {
		foreach ( glob( wp_get_upload_dir()['basedir'] . '/imagina-player/covers/*.jpg' ) ?: array() as $file ) {
			if ( filemtime( $file ) < time() - self::KEPT * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Every one of them, for uninstalling. */
	public static function forget_all(): void {
		$folder = wp_get_upload_dir()['basedir'] . '/imagina-player/covers';

		foreach ( glob( $folder . '/*.jpg' ) ?: array() as $file ) {
			wp_delete_file( $file );
		}

		if ( is_dir( $folder ) ) {
			@rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- empty, or not ours.
		}
	}
}
