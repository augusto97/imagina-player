<?php
/**
 * What a radio station is playing.
 *
 * A station says it inside its own broadcast: whoever asks with `Icy-MetaData`
 * is sent, every so many bytes of sound, a line with the song. A browser has
 * no way to ask, so the server does, listens for as long as it takes to reach
 * the first line and hangs up.
 *
 * Once for everybody. What it heard is written to a small file the browsers
 * read by themselves, and only the one that finds it old asks the site to look
 * again: a thousand listeners are a thousand requests for a file, and three a
 * minute for PHP.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Radio;

use ImaginaPlayer\Support\Signature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Station {

	/** For how long what was heard is taken as what is playing, in seconds. */
	public const FRESH = 15;

	/** And how long a station that says nothing is left alone. */
	private const QUIET = 10 * MINUTE_IN_SECONDS;

	/** Seconds one look may take, connecting included. */
	private const PATIENCE = 6;

	/** As far as a first line can be: the distance the station names, and it. */
	private const MAX_BYTES = 262144;

	private const CONTEXT = 'station';

	/**
	 * Leave to ask what this address is playing, for the page to hand back.
	 *
	 * Signed, because the site goes and asks it: only for an address somebody
	 * who can publish put in a player. Cut to months, so that the page is the
	 * same for as long as a cache may hold it.
	 */
	public static function token( string $src ): string {
		return Signature::create( array( 's' => $src ), YEAR_IN_SECONDS, self::CONTEXT, Signature::window_start( MONTH_IN_SECONDS ) );
	}

	/** The address a token is for, or nothing when it is not one of ours. */
	public static function address( string $token ): string {
		$claims = Signature::verify( $token, self::CONTEXT );

		return is_array( $claims ) ? (string) ( $claims['s'] ?? '' ) : '';
	}

	/**
	 * What it is playing, as far as anybody knows.
	 *
	 * @return array{song: array{artist: string, title: string}|null, at: int, next: int, file: string} Song is null when it does not say, `next` how many seconds from now there may be more to know, and `file` where to read it from then on.
	 */
	public static function song( string $src ): array {
		$key   = 'imgp_song_' . md5( $src );
		$known = get_transient( $key );
		$known = is_array( $known ) ? $known : null;

		if ( null !== $known && (int) $known['until'] > time() ) {
			return self::answer( $src, $known );
		}

		/*
		 * One looks, and the rest are told what was known. Set before looking,
		 * so that those who arrive meanwhile do not open a connection each.
		 */
		$waiting          = $known ?? array( 'line' => null, 'at' => 0, 'says' => false );
		$waiting['until'] = time() + self::PATIENCE + 2;
		set_transient( $key, $waiting, HOUR_IN_SECONDS );

		$line = self::listen( $src );
		$now  = array(
			'line'  => $line,
			'at'    => time(),
			'says'  => null !== $line || $waiting['says'],
			'until' => time() + self::FRESH,
		);

		// One that is off for a moment is asked again soon; one that has
		// never said anything will not start now.
		if ( null === $line ) {
			$now['until'] = time() + ( $now['says'] ? MINUTE_IN_SECONDS : self::QUIET );
		}

		set_transient( $key, $now, HOUR_IN_SECONDS );

		if ( $now['says'] ) {
			self::publish( $src, $now );
		}

		return self::answer( $src, $now );
	}

	/**
	 * @param array{line: string|null, at: int, until: int, says: bool} $known
	 * @return array{song: array{artist: string, title: string}|null, at: int, next: int, file: string}
	 */
	private static function answer( string $src, array $known ): array {
		return array(
			'song' => null === $known['line'] ? null : self::read( $known['line'] ),
			'at'   => (int) $known['at'],
			'next' => max( 1, (int) $known['until'] - time() ),
			'file' => $known['says'] ? self::file_url( $src ) : '',
		);
	}

	/**
	 * The file the browsers read, or nothing where there is none.
	 */
	public static function file_url( string $src ): string {
		$path = self::file( $src );

		return '' !== $path && is_readable( $path )
			? set_url_scheme( (string) wp_get_upload_dir()['baseurl'] ) . '/imagina-player/' . basename( $path )
			: '';
	}

	private static function file( string $src ): string {
		$uploads = wp_get_upload_dir();

		return empty( $uploads['error'] )
			? $uploads['basedir'] . '/imagina-player/station-' . substr( md5( $src ), 0, 16 ) . '.json'
			: '';
	}

	/**
	 * @param array{line: string|null, at: int, until: int, says: bool} $now
	 */
	private static function publish( string $src, array $now ): void {
		$path = self::file( $src );

		if ( '' === $path || ! wp_mkdir_p( dirname( $path ) ) ) {
			return;
		}

		// Whole or not at all: it is being read while it is written.
		$draft = $path . '.' . wp_rand( 1000, 9999 );
		$json  = (string) wp_json_encode(
			array(
				'song' => self::read( (string) $now['line'] ),
				'at'   => (int) $now['at'],
			)
		);

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- a folder that cannot be written to is an answer.
		if ( false === @file_put_contents( $draft, $json ) || ! @rename( $draft, $path ) ) {
			@unlink( $draft );
		}
		// phpcs:enable
	}

	/** Every file written, for uninstalling. */
	public static function forget_all(): void {
		$uploads = wp_get_upload_dir();

		foreach ( glob( $uploads['basedir'] . '/imagina-player/station-*' ) ?: array() as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * A station's line, as an artist and a title.
	 *
	 * "Artist - Title" is what nearly all of them send, and nothing says so
	 * anywhere: one without the dash is a title and no artist.
	 *
	 * @return array{artist: string, title: string}|null
	 */
	public static function read( string $line ): ?array {
		// What some send between songs: advertising systems' own notes.
		if ( preg_match( '/\btext="([^"]*)"/', $line, $text ) ) {
			$line = $text[1];
		}

		$line = trim( html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		if ( ! preg_match( '/[\p{L}\p{N}]/u', $line ) ) {
			return null;
		}

		$parts = preg_split( '/\s+[-–—]\s+/u', $line, 2 ) ?: array( $line );

		return array(
			'artist' => isset( $parts[1] ) ? mb_substr( trim( $parts[0] ), 0, 120 ) : '',
			'title'  => mb_substr( trim( $parts[1] ?? $parts[0] ), 0, 160 ),
		);
	}

	/**
	 * Tune in until the station says something, and hang up.
	 *
	 * By hand rather than through WordPress's HTTP functions, which are made
	 * for answers that end: asked for a broadcast, they stay until they run out
	 * of time and then say that it failed.
	 *
	 * @return string|null The line, empty between songs; null when it says none.
	 */
	public static function listen( string $src, int $hops = 3 ): ?string {
		$url    = wp_parse_url( $src );
		$secure = 'https' === ( $url['scheme'] ?? '' );
		$host   = strtolower( trim( (string) ( $url['host'] ?? '' ), '[]' ) );
		$port   = (int) ( $url['port'] ?? ( $secure ? 443 : 80 ) );
		$ip     = in_array( $url['scheme'] ?? '', array( 'http', 'https' ), true ) ? self::reachable( $host, $src ) : '';

		if ( '' === $ip ) {
			return null;
		}

		/*
		 * To the address that was checked, whatever the name says a moment
		 * later, and with the name on the certificate.
		 */
		$context = stream_context_create(
			array(
				'ssl' => array(
					'peer_name' => $host,
					'cafile'    => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				),
			)
		);
		$until   = microtime( true ) + self::PATIENCE;
		$at      = ( $secure ? 'ssl://' : 'tcp://' ) . ( str_contains( $ip, ':' ) ? "[{$ip}]" : $ip ) . ':' . $port;

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- a socket, and a station that is off is not an error.
		$wire = @stream_socket_client( $at, $code, $why, self::PATIENCE / 2, STREAM_CLIENT_CONNECT, $context );

		if ( ! is_resource( $wire ) ) {
			return null;
		}

		$path = ( $url['path'] ?? '/' ) . ( isset( $url['query'] ) ? '?' . $url['query'] : '' );
		$name = $host . ( in_array( $port, array( 80, 443 ), true ) ? '' : ':' . $port );

		fwrite( $wire, "GET {$path} HTTP/1.0\r\nHost: {$name}\r\nUser-Agent: Mozilla/5.0 (compatible; WordPress)\r\nIcy-MetaData: 1\r\nAccept: */*\r\nConnection: close\r\n\r\n" );
		stream_set_blocking( $wire, false );

		$heard = '';
		$from  = null;
		$every = 0;
		$line  = null;

		while ( strlen( $heard ) < self::MAX_BYTES && microtime( true ) < $until && ! feof( $wire ) ) {
			$read  = array( $wire );
			$write = null;
			$other = null;

			if ( ! @stream_select( $read, $write, $other, 0, 250000 ) ) {
				continue;
			}

			$heard .= (string) fread( $wire, 16384 );

			if ( null === $from ) {
				$end = strpos( $heard, "\r\n\r\n" );

				if ( false === $end ) {
					continue;
				}

				$from = $end + 4;
				$head = substr( $heard, 0, $end );

				if ( preg_match( '#^HTTP/[\d.]+ 30[12378]#', $head ) && preg_match( '/^location:\s*(\S+)/im', $head, $to ) ) {
					fclose( $wire );

					return $hops > 0 ? self::listen( \WP_Http::make_absolute_url( $to[1], $src ), $hops - 1 ) : null;
				}

				// `ICY 200 OK` is how the oldest of them answer.
				if ( ! preg_match( '#^(HTTP/[\d.]+|ICY) 200#', $head ) || ! preg_match( '/^icy-metaint:\s*(\d+)/im', $head, $gap ) ) {
					break;
				}

				$every = (int) $gap[1];

				// In pieces, the distances would not be the ones it says.
				if ( $every < 1 || preg_match( '/^transfer-encoding:\s*chunked/im', $head ) ) {
					break;
				}
			}

			$mark = $from + $every;

			// Its length first, in sixteens. None is "nothing new", and the
			// first is always sent whole.
			if ( strlen( $heard ) <= $mark ) {
				continue;
			}

			$size = ord( $heard[ $mark ] ) * 16;

			if ( strlen( $heard ) > $mark + $size ) {
				// The nought it is filled up with, spelt out: as the character
				// itself, PHP before 8.2 takes no pattern with one in it.
				$line = preg_match( "/StreamTitle='(.*?)';(?:\s*Stream|\s*\w+=|\\x00|$)/s", substr( $heard, $mark + 1, $size ), $said ) ? $said[1] : '';

				break;
			}
		}

		if ( is_resource( $wire ) ) {
			fclose( $wire );
		}
		// phpcs:enable

		// Half of the stations write in the alphabet of 1987.
		return null === $line || mb_check_encoding( $line, 'UTF-8' ) ? $line : mb_convert_encoding( $line, 'UTF-8', 'ISO-8859-1' );
	}

	/**
	 * Where a name leads, when it leads out of here.
	 *
	 * An editor can write any address in a player, and this one is asked from
	 * inside: the server's own services and the network around it are not
	 * stations. WordPress has a filter for the site that keeps its own in
	 * there, and it is asked.
	 */
	private static function reachable( string $host, string $src ): string {
		if ( '' === $host ) {
			return '';
		}

		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : ( gethostbynamel( $host ) ?: array() );

		foreach ( $ips as $ip ) {
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return $ip;
			}

			/** This filter is documented in wp-includes/http.php */
			if ( apply_filters( 'http_request_host_is_external', false, $host, $src ) ) {
				return $ip;
			}
		}

		return '';
	}
}
