<?php
/**
 * What the other plugins' players have in common, once they are this one's.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Takeover;

use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Player\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Made {

	public const AUDIO = 'imagina/audio-player';
	public const LIST  = 'imagina/playlist';

	/** How wide it was: not the block's to say, but of what goes around it. */
	public const WIDTH = 'takeoverWidth';

	/** Files that only their own plugin can bring. */
	public const CLOSED = 'closed';

	/**
	 * A player. Nothing is said of what was not chosen there, which is then
	 * this site's preset to say.
	 *
	 * @param array<string, mixed> $atts Attributes of the block.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	public static function player( array $atts ): array {
		$src = self::address( $atts['src'] ?? '' );
		$id  = '' !== $src && empty( $atts['station'] ) && function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( $src ) : 0;

		$atts['src'] = $src;

		// A file of the library, by its number: its length, its cover and its
		// waveform come with it.
		if ( $id > 0 ) {
			$atts['attachmentId'] = $id;
		}

		return self::made( self::AUDIO, $atts, '' !== $src && self::is_closed( $src ) ? self::CLOSED : '' );
	}

	/**
	 * A list, or a player when there is only one in it.
	 *
	 * @param array<int, array<string, mixed>> $items    `src`, `title`, `artist`, `thumbnail`.
	 * @param array<string, mixed>             $atts     Attributes of the block.
	 * @param bool                             $stations Whether all of them are radio stations.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	public static function of( array $items, array $atts, bool $stations ): array {
		$items = array_values( array_filter( $items, static fn( array $item ): bool => '' !== self::address( $item['src'] ?? '' ) ) );
		$open  = array_values( array_filter( $items, static fn( array $item ): bool => ! self::is_closed( (string) $item['src'] ) ) );

		if ( count( $items ) <= 1 ) {
			return self::player( ( $items[0] ?? array( 'src' => '' ) ) + $atts + ( $stations ? array( 'station' => true ) : array() ) );
		}

		foreach ( $open as $key => $item ) {
			$open[ $key ]['src'] = self::address( $item['src'] );
			$open[ $key ]['id']  = ! $stations && function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( $open[ $key ]['src'] ) : 0;
		}

		return self::made(
			self::LIST,
			array( 'items' => $open ) + $atts + ( $stations ? array( 'stations' => true ) : array() ),
			count( $open ) < count( $items ) ? self::CLOSED : ''
		);
	}

	/**
	 * @param array<string, mixed> $atts Attributes of the block.
	 * @return array{block: string, attributes: array<string, mixed>, note: string}
	 */
	public static function made( string $block, array $atts, string $note = '' ): array {
		return array(
			'block'      => $block,
			'attributes' => array_filter( $atts, static fn( $value ): bool => ! in_array( $value, array( '', false, null, array() ), true ) ),
			'note'       => $note,
		);
	}

	/**
	 * Of SoundCloud or Google Drive. The address is a page of theirs, and the
	 * other plugin fetches the sound from behind it through this server.
	 */
	public static function is_closed( string $src ): bool {
		$host = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );

		return 1 === preg_match( '/(^|\.)(soundcloud\.com|drive\.google\.com|docs\.google\.com)$/', $host );
	}

	/** @param mixed $src An address, from somebody else's settings. */
	public static function address( $src ): string {
		return is_string( $src ) ? Attributes::sanitize_media_url( $src ) : '';
	}

	/** @param mixed $text A line, from somebody else's settings. */
	public static function line( $text ): string {
		return is_scalar( $text ) ? sanitize_text_field( (string) $text ) : '';
	}

	/**
	 * A colour that is one, and not a gradient.
	 *
	 * @param mixed $colour From somebody else's settings.
	 */
	public static function colour( $colour ): string {
		$colour = is_string( $colour ) ? trim( $colour ) : '';

		return 1 === preg_match( '/^(#[0-9a-f]{3,8}|rgba?\([0-9.,%\s\/]+\))$/i', $colour ) ? $colour : '';
	}

	/**
	 * Its colours, when they can be read here too.
	 *
	 * A player of theirs has a background of its own, a dark one as often as
	 * not. Its white text on this plugin's, which has none, would be nothing
	 * on nothing: a colour comes with what it was chosen for, or not at all.
	 *
	 * @param mixed $background Behind everything.
	 * @param mixed $text       The title and the time.
	 * @param mixed $accent     The button and the bar.
	 * @return array{background: string, textColor: string, accent: string}
	 */
	public static function colours( $background, $text, $accent ): array {
		$background = self::solid( self::colour( $background ) );
		$text       = self::solid( self::colour( $text ) );
		$accent     = self::solid( self::colour( $accent ) );

		// None, a gradient or a see-through one: this plugin's own, then.
		if ( '' === $background ) {
			$text = '';
		} elseif ( '' === $text || ! self::apart( $text, $background, 3.0 ) ) {
			$text = Config::readable_on( $background );
		}

		return array(
			'background' => $background,
			'textColor'  => $text,
			'accent'     => '' !== $accent && self::apart( $accent, '' === $background ? '#ffffff' : $background, 1.5 ) ? $accent : '',
		);
	}

	/** Whether one can be told from the other, as WCAG measures it. */
	private static function apart( string $one, string $other, float $least ): bool {
		$lights = array( Config::luminance( $one ), Config::luminance( $other ) );

		return ( max( $lights ) + 0.05 ) / ( min( $lights ) + 0.05 ) >= $least;
	}

	/** A colour as `#rrggbb`, or nothing when it lets see through. */
	private static function solid( string $colour ): string {
		if ( 1 === preg_match( '/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)\s*(?:[,\/]\s*1(?:\.0+)?\s*)?\)$/i', $colour, $parts ) ) {
			return sprintf( '#%02x%02x%02x', min( 255, (int) $parts[1] ), min( 255, (int) $parts[2] ), min( 255, (int) $parts[3] ) );
		}

		return 1 === preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $colour ) ? $colour : '';
	}

	/** @param mixed $value Yes, in any of the ways they write it. */
	public static function yes( $value ): bool {
		return in_array( is_string( $value ) ? strtolower( trim( $value ) ) : $value, array( true, 1, '1', 'yes', 'true', 'on' ), true );
	}
}
