<?php
/**
 * What anybody may play of something that is not for everybody: its first
 * half minute, say, before the offer.
 *
 * It is a file of its own, cut by the server. The easy way is to send the
 * whole recording and stop it at the thirtieth second, and that is no way at
 * all: the address of the file is in the page, and with it the rest. Here the
 * page has an address with thirty seconds behind it and nothing more, so it
 * can sit in the public folder and be served like any other.
 *
 * Never more than half of the file, whatever was asked for: a sample longer
 * than the recording would be the recording.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Protection;

use ImaginaPlayer\Media\Cut;
use ImaginaPlayer\Media\Track;
use ImaginaPlayer\Peaks\PeaksGenerator;
use ImaginaPlayer\Peaks\PeaksRepository;
use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Stats\Stats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sample {

	/** The longest there may be, in seconds. */
	public const LONGEST = 300;

	/** Under this it is a noise, not a sample. */
	private const SHORTEST = 3;

	/** The largest file, for five minutes of a heavy video. */
	private const HEAVIEST = 209715200;

	/** Days one is kept that no page has shown. */
	private const KEPT = 60;

	private const FOLDER = '/imagina-player/samples/';

	public function hooks(): void {
		add_action( Stats::PURGE_HOOK, array( self::class, 'purge' ) );
		add_action( 'delete_attachment', array( self::class, 'forget' ) );
	}

	/**
	 * Whether something is to be offered at all.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	public static function wanted( array $atts ): bool {
		return Access::ANYONE !== (string) ( $atts['accessRule'] ?? '' ) && (
			(int) ( $atts['sampleSeconds'] ?? 0 ) > 0 || (int) ( $atts['sampleId'] ?? 0 ) > 0 || '' !== (string) ( $atts['sampleSrc'] ?? '' )
		);
	}

	/**
	 * What to play instead of a file this visitor may not play.
	 *
	 * @param array<string, mixed> $atts          Sanitised attributes.
	 * @param int                  $attachment_id The file they are locked out of.
	 * @return array{id: int, src: string, duration: float}|null
	 */
	public static function from( array $atts, int $attachment_id ): ?array {
		if ( ! self::wanted( $atts ) ) {
			return null;
		}

		$own = (int) ( $atts['sampleId'] ?? 0 );
		$src = (string) ( $atts['sampleSrc'] ?? '' );

		// A trailer the author made, which is any other file. Not the very one
		// that is locked, chosen by mistake: that would open it.
		if ( ( $own > 0 && $own !== $attachment_id ) || ( $own <= 0 && '' !== $src && ! self::same( $src, $atts, $attachment_id ) ) ) {
			return array(
				'id'       => max( 0, $own ),
				'src'      => $src,
				'duration' => 0.0,
			);
		}

		return self::of( $attachment_id, (int) ( $atts['sampleSeconds'] ?? 0 ), (int) ( $atts['sampleStart'] ?? 0 ) );
	}

	/**
	 * Whether an address is that of the closed file, however it is written.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private static function same( string $src, array $atts, int $attachment_id ): bool {
		$bare  = static fn( string $url ): string => strtolower( (string) preg_replace( '~^https?:|[?#].*$~i', '', $url ) );
		$whole = array( (string) ( $atts['src'] ?? '' ), $attachment_id > 0 ? (string) wp_get_attachment_url( $attachment_id ) : '' );

		// A YouTube address is all in what follows the question mark.
		return in_array( $src, $whole, true )
			|| ( ! str_contains( $src, 'youtube' ) && in_array( $bare( $src ), array_map( $bare, array_filter( $whole ) ), true ) );
	}

	/**
	 * A piece of a file of the library, made the first time it is asked for.
	 *
	 * @param bool $again Try even if it could not be done a moment ago.
	 * @return array{id: int, src: string, duration: float}|null
	 */
	public static function of( int $attachment_id, int $seconds, int $start = 0, bool $again = false ): ?array {
		$file = $attachment_id > 0 ? get_attached_file( $attachment_id ) : '';

		if ( ! is_string( $file ) || ! is_readable( $file ) || '' === Cut::ending( $file ) ) {
			return null;
		}

		$meta    = wp_get_attachment_metadata( $attachment_id );
		$length  = is_array( $meta ) ? (float) ( $meta['length'] ?? 0 ) : 0.0;
		$seconds = min( self::LONGEST, $seconds );
		$start   = max( 0, $start );

		if ( $length > 0 ) {
			$seconds = min( $seconds, (int) floor( $length / 2 ) );
			// So near the end that there would be nothing left of it.
			$start = min( $start, max( 0, (int) floor( $length - $seconds ) ) );
		}

		if ( $seconds < self::SHORTEST ) {
			return null;
		}

		// By the file as it is now, so that a new recording has a new sample;
		// and by a name nobody can work out for another length.
		$key    = substr( hash_hmac( 'sha256', implode( '|', array( $file, filemtime( $file ), filesize( $file ), $start, $seconds ) ), wp_salt() ), 0, 20 );
		$name   = $attachment_id . '-' . $key . '.' . Cut::ending( $file );
		$upload = wp_get_upload_dir();
		$path   = $upload['basedir'] . self::FOLDER . $name;
		$found  = array(
			'id'       => 0,
			'src'      => set_url_scheme( (string) $upload['baseurl'] ) . self::FOLDER . $name,
			'duration' => $length > 0 ? (float) $seconds : 0.0,
		);

		if ( is_file( $path ) ) {
			// Still wanted: `purge()` goes by when it last was.
			if ( filemtime( $path ) < time() - WEEK_IN_SECONDS ) {
				touch( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}

			return $found;
		}

		// Being made for somebody else, or found impossible: not once a visit.
		if ( ! $again && false !== get_transient( 'imgp_sample_' . $key ) ) {
			return null;
		}

		set_transient( 'imgp_sample_' . $key, 1, HOUR_IN_SECONDS );

		if ( ! wp_mkdir_p( dirname( $path ) ) ) {
			return null;
		}

		$draft = $path . '.' . wp_rand( 1000, 9999 );
		$made  = Cut::make( $file, $draft, $start, $seconds, (int) min( self::HEAVIEST, filesize( $file ) / 2 ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- in one go, so nobody is served half of it.
		if ( ! $made || ! @rename( $draft, $path ) ) {
			wp_delete_file( $draft );

			return null;
		}

		delete_transient( 'imgp_sample_' . $key );

		// Its own shape, now that there is no more of it than there is; where
		// this cannot be done here, the first browser to show it does it.
		if ( PeaksGenerator::is_available() && ! str_starts_with( (string) get_post_mime_type( $attachment_id ), 'video/' ) ) {
			$peaks = PeaksGenerator::generate( $path, PeaksRepository::resolution() );

			if ( null !== $peaks ) {
				( new PeaksRepository() )->save( Track::from_attributes( array( 'src' => $found['src'] ) )->peaks_key(), $peaks, (float) $seconds );
			}
		}

		return $found;
	}

	/** What it is called in the figures: a sample is not the recording. */
	public static function name( string $title ): string {
		/* translators: %s: what the recording is called. */
		return sprintf( __( '%s (excerpt)', 'imagina-player' ), $title );
	}

	/** Those no page has shown in a long time. */
	public static function purge(): void {
		foreach ( self::all() as $file ) {
			if ( filemtime( $file ) < time() - self::KEPT * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Those of a file that is being deleted. */
	public static function forget( int $attachment_id ): void {
		foreach ( self::all( $attachment_id . '-' ) as $file ) {
			wp_delete_file( $file );
		}
	}

	/** Every one of them, for uninstalling. */
	public static function forget_all(): void {
		foreach ( self::all() as $file ) {
			wp_delete_file( $file );
		}

		$folder = wp_get_upload_dir()['basedir'] . self::FOLDER;

		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- with anything else in it, it stays.
		is_dir( $folder ) && @rmdir( $folder );
	}

	/** @return array<int, string> */
	private static function all( string $of = '' ): array {
		return glob( wp_get_upload_dir()['basedir'] . self::FOLDER . $of . '*' ) ?: array();
	}
}
