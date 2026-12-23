<?php
/**
 * A piece of a recording, as a file of its own.
 *
 * MP3 and WAV are cut here, by hand: an MP3 is a row of small frames that each
 * stand alone, and a WAV is a header and then the sound, so nothing has to be
 * decoded and nothing has to be installed. The rest — MP4, M4A, OGG, FLAC —
 * keep a map of the whole file that would have to be drawn again, which is
 * what ffmpeg is for; without it they are not cut.
 *
 * None of these loses quality: the sound is copied, not made again.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Media;

use ImaginaPlayer\Peaks\PeaksGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- pieces of files that may be hundreds of megabytes long.

final class Cut {

	/** What each kind of file is cut into, when ffmpeg does it. */
	private const FORMATS = array(
		'mp3'  => array( 'mp3', 'mp3' ),
		'wav'  => array( 'wav', 'wav' ),
		'm4a'  => array( 'm4a', 'mp4' ),
		'mp4'  => array( 'mp4', 'mp4' ),
		'm4v'  => array( 'mp4', 'mp4' ),
		'mov'  => array( 'mp4', 'mp4' ),
		'aac'  => array( 'aac', 'adts' ),
		'ogg'  => array( 'ogg', 'ogg' ),
		'oga'  => array( 'ogg', 'ogg' ),
		'opus' => array( 'opus', 'opus' ),
		'flac' => array( 'flac', 'flac' ),
		'webm' => array( 'webm', 'webm' ),
	);

	/** Kilobits a second an MP3 frame may say, for MPEG 1 and for 2 and 2.5. */
	private const BITRATES = array(
		1 => array( 0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320 ),
		2 => array( 0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160 ),
	);

	/** Sound samples a second, by the version bits of the frame. */
	private const RATES = array(
		3 => array( 44100, 48000, 32000 ),
		2 => array( 22050, 24000, 16000 ),
		0 => array( 11025, 12000, 8000 ),
	);

	/** The ending a piece of this file has, or empty when it is not one that is cut. */
	public static function ending( string $file ): string {
		return self::FORMATS[ strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ][0] ?? '';
	}

	/** Whether this one is cut here, with nothing to install. */
	public static function by_hand( string $file ): bool {
		return in_array( self::ending( $file ), array( 'mp3', 'wav' ), true );
	}

	/**
	 * @param int $most Bytes it may have at most, whatever the seconds come to.
	 */
	public static function make( string $from, string $to, int $start, int $seconds, int $most ): bool {
		$kind = self::ending( $from );

		if ( '' === $kind || $seconds < 1 || $most < 1024 || ! is_readable( $from ) ) {
			return false;
		}

		$done = match ( $kind ) {
			'mp3'   => self::mp3( $from, $to, $start, $seconds, $most ),
			'wav'   => self::wav( $from, $to, $start, $seconds, $most ),
			default => false,
		};

		// An MP3 by name that is something else inside, a WAV that is squeezed.
		return $done || self::ffmpeg( $from, $to, $start, $seconds, $most );
	}

	/**
	 * Copy the frames between two moments.
	 *
	 * With a frame in front of them that says how many there are: without it a
	 * browser guesses the length of a file with a changing rate from its first
	 * frame, and shows a wrong one.
	 */
	private static function mp3( string $from, string $to, int $start, int $seconds, int $most ): bool {
		$in  = @fopen( $from, 'rb' );
		$out = $in ? @fopen( $to, 'wb+' ) : false;

		if ( ! $in || ! $out ) {
			$in && fclose( $in );

			return false;
		}

		fseek( $in, self::after_tags( $in ) );

		$heard  = '';
		$at     = 0;
		$time   = 0.0;
		$lost   = 0;
		$same   = 0;
		$frames = 0;
		$bytes  = 0;
		$front  = '';

		while ( $time < $start + $seconds && $bytes < $most ) {
			// The longest frame there can be, and some.
			if ( strlen( $heard ) - $at < 4096 ) {
				$heard = substr( $heard, $at ) . (string) fread( $in, 262144 );
				$at    = 0;
			}

			$frame = self::frame( $heard, $at );

			// Not one, or not of the same recording: what is between frames is
			// skipped, and a file with none of them is given up on.
			if ( null === $frame || ( 0 !== $same && $frame['rate'] !== $same ) || strlen( $heard ) - $at < $frame['size'] ) {
				if ( strlen( $heard ) - $at < 5 || ++$lost > 131072 ) {
					break;
				}

				++$at;
				continue;
			}

			$lost  = 0;
			$sound = substr( $heard, $at, $frame['size'] );
			$at   += $frame['size'];

			// The first may be such a note, about the whole of it.
			if ( 0 === $same ) {
				$same  = $frame['rate'];
				$front = self::front( $sound, $frame );

				if ( str_contains( substr( $sound, 0, 200 ), 'Xing' ) || str_contains( substr( $sound, 0, 200 ), 'Info' ) || str_contains( substr( $sound, 0, 200 ), 'VBRI' ) ) {
					continue;
				}
			}

			if ( $time >= $start ) {
				0 === $frames && fwrite( $out, $front );
				$bytes += (int) fwrite( $out, $sound );
				++$frames;
			}

			$time += $frame['samples'] / $frame['rate'];
		}

		if ( $frames > 0 && '' !== $front ) {
			fseek( $out, (int) strpos( $front, 'Xing' ) + 8 );
			fwrite( $out, pack( 'NN', $frames, $bytes + strlen( $front ) ) );
		}

		fclose( $in );
		fclose( $out );

		return $frames > 30;
	}

	/**
	 * What a frame says of itself.
	 *
	 * @return array{size: int, rate: int, samples: int, one: bool, mono: bool, rates: int}|null
	 */
	private static function frame( string $bytes, int $at ): ?array {
		if ( strlen( $bytes ) - $at < 4 || "\xFF" !== $bytes[ $at ] ) {
			return null;
		}

		$second = ord( $bytes[ $at + 1 ] );
		$third  = ord( $bytes[ $at + 2 ] );

		// Eleven bits in a row, and the third layer.
		if ( 0xE0 !== ( $second & 0xE0 ) || 1 !== ( ( $second >> 1 ) & 3 ) ) {
			return null;
		}

		$version = ( $second >> 3 ) & 3;
		$one     = 3 === $version;
		$rate    = self::RATES[ $version ][ ( $third >> 2 ) & 3 ] ?? 0;
		$bits    = self::BITRATES[ $one ? 1 : 2 ][ $third >> 4 ] ?? 0;

		if ( 0 === $rate || 0 === $bits ) {
			return null;
		}

		return array(
			'size'    => intdiv( ( $one ? 144 : 72 ) * $bits * 1000, $rate ) + ( ( $third >> 1 ) & 1 ),
			'rate'    => $rate,
			'samples' => $one ? 1152 : 576,
			'one'     => $one,
			'mono'    => 3 === ord( $bytes[ $at + 3 ] ) >> 6,
			'rates'   => $third & 0x0C,
		);
	}

	/**
	 * A silent frame like this one with room for a count.
	 *
	 * @param array{size: int, rate: int, samples: int, one: bool, mono: bool, rates: int} $frame
	 */
	private static function front( string $sound, array $frame ): string {
		$side = $frame['one'] ? ( $frame['mono'] ? 17 : 32 ) : ( $frame['mono'] ? 9 : 17 );

		foreach ( self::BITRATES[ $frame['one'] ? 1 : 2 ] as $index => $bits ) {
			$size = intdiv( ( $frame['one'] ? 144 : 72 ) * $bits * 1000, $frame['rate'] );

			if ( $size < 4 + $side + 16 ) {
				continue;
			}

			// Its own rate, no padding, and none of the check it would not pass.
			$head = $sound[0] . chr( ord( $sound[1] ) | 1 ) . chr( ( $index << 4 ) | $frame['rates'] ) . $sound[3];

			return str_pad( $head . str_repeat( "\0", $side ) . 'Xing' . pack( 'N', 3 ) . pack( 'NN', 0, 0 ), $size, "\0" );
		}

		return '';
	}

	/**
	 * Where the sound begins, past the cover and the lyrics.
	 *
	 * @param resource $in
	 */
	private static function after_tags( $in ): int {
		$at = 0;

		while ( 0 === fseek( $in, $at ) ) {
			$head = (string) fread( $in, 10 );

			if ( 10 !== strlen( $head ) || ! str_starts_with( $head, 'ID3' ) ) {
				break;
			}

			$size = array_map( 'ord', str_split( substr( $head, 6 ) ) );
			$at  += 10 + ( ( $size[0] & 127 ) << 21 | ( $size[1] & 127 ) << 14 | ( $size[2] & 127 ) << 7 | $size[3] & 127 ) + ( ord( $head[5] ) & 16 ? 10 : 0 );
		}

		return $at;
	}

	/** Plain sound: a header that says less, and that much of it. */
	private static function wav( string $from, string $to, int $start, int $seconds, int $most ): bool {
		$in   = @fopen( $from, 'rb' );
		$head = $in ? (string) fread( $in, 12 ) : '';
		$form = '';
		$done = false;

		if ( ! $in || ! str_starts_with( $head, 'RIFF' ) || ! str_ends_with( $head, 'WAVE' ) ) {
			$in && fclose( $in );

			return false;
		}

		while ( 8 === strlen( $part = (string) fread( $in, 8 ) ) ) {
			$size = (int) unpack( 'V', $part, 4 )[1];

			if ( str_starts_with( $part, 'fmt ' ) && $size >= 16 && $size < 256 ) {
				$form = (string) fread( $in, $size );
				fseek( $in, $size % 2, SEEK_CUR );
				continue;
			}

			if ( ! str_starts_with( $part, 'data' ) ) {
				if ( 0 !== fseek( $in, $size + $size % 2, SEEK_CUR ) ) {
					break;
				}

				continue;
			}

			$says = '' === $form ? array() : (array) unpack( 'vkind/vchannels/Vrate/Vsecond/vblock', $form );
			$beat = (int) ( $says['second'] ?? 0 );
			$each = max( 1, (int) ( $says['block'] ?? 1 ) );

			// 1 is as it is, 3 with decimals, and 65534 either with more to say.
			if ( $beat < 1 || ! in_array( $says['kind'], array( 1, 3, 65534 ), true ) ) {
				break;
			}

			$whole = static fn( int $bytes ): int => intdiv( $bytes, $each ) * $each;
			$skip  = $whole( $start * $beat );
			$take  = $whole( min( $seconds * $beat, $most, max( 0, $size - $skip ) ) );
			$out   = $take > 0 && 0 === fseek( $in, $skip, SEEK_CUR ) ? @fopen( $to, 'wb' ) : false;

			if ( $out ) {
				fwrite( $out, 'RIFF' . pack( 'V', 20 + strlen( $form ) + strlen( $form ) % 2 + $take ) . 'WAVEfmt ' . pack( 'V', strlen( $form ) ) . $form . str_repeat( "\0", strlen( $form ) % 2 ) . 'data' . pack( 'V', $take ) );
				$done = stream_copy_to_stream( $in, $out, $take ) === $take;
				fclose( $out );
			}

			break;
		}

		fclose( $in );

		return $done;
	}

	private static function ffmpeg( string $from, string $to, int $start, int $seconds, int $most ): bool {
		$binary = function_exists( 'popen' ) ? PeaksGenerator::binary() : '';

		if ( '' === $binary ) {
			return false;
		}

		/*
		 * The picture and the sound, not the cover, the data tracks or what
		 * the file says about itself; and copied, which takes no time. A
		 * FLAC is written again, which loses nothing: copied, it goes on
		 * saying the length of the whole.
		 */
		$command = sprintf(
			'%s -nostdin -v error -y -ss %d -i %s -t %d -map 0:V:0? -map 0:a:0? -c copy %s -map_metadata -1 -map_chapters -1 -fs %d %s -f %s %s 2>&1',
			escapeshellarg( $binary ),
			$start,
			escapeshellarg( $from ),
			$seconds,
			'flac' === self::format( $from ) ? '-c:a flac' : '',
			$most,
			'mp4' === self::format( $from ) ? '-movflags +faststart' : '',
			self::format( $from ),
			escapeshellarg( $to )
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- ffmpeg was found and probed.
		$handle = @popen( $command, 'r' );

		if ( ! $handle ) {
			return false;
		}

		while ( ! feof( $handle ) ) {
			fread( $handle, 8192 );
		}

		$code = pclose( $handle );
		clearstatcache( true, $to );

		return 0 === $code && is_file( $to ) && filesize( $to ) > 1024;
	}

	private static function format( string $file ): string {
		return self::FORMATS[ strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ][1];
	}
}
// phpcs:enable
