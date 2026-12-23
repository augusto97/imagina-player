<?php
/**
 * What a search engine is told about a page's videos.
 *
 * With it a page can be shown with its video's picture and length, and with
 * its chapters as moments to go straight to. Only for a page about something,
 * only what anybody can watch, and never the address of a protected file.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Render;

use ImaginaPlayer\Media\Track;
use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Protection\Vault;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Share\Clip;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VideoData {

	/**
	 * What the page says, by video: a page may be drawn twice before it is
	 * sent, by whatever writes its description.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $videos = array();

	/** A second no video has, to put a name in its place in a link. */
	private const ANY = 98765432;

	public function hooks(): void {
		add_action( 'wp_footer', array( $this, 'print' ), 5 );
	}

	/**
	 * A video has been drawn for this visitor.
	 *
	 * @param array<string, mixed> $atts     Sanitised attributes.
	 * @param float                $duration In seconds, or zero.
	 * @param string               $player   The name its links are told apart by.
	 */
	public static function note( Track $track, array $atts, float $duration, string $player = '' ): void {
		if ( ! $track->is_video() || $track->is_station() || empty( Settings::video()['schema'] ) || ! is_singular() || is_preview() || is_feed() ) {
			return;
		}

		$post = get_queried_object();

		// Behind a rule, a password or a "loop, no sound": not what the page
		// is found for.
		if (
			! $post instanceof WP_Post
			|| '' !== (string) $post->post_password
			|| 'publish' !== $post->post_status
			|| Access::ANYONE !== (string) $atts['accessRule']
			|| ( $atts['autoplay'] && $atts['muted'] && $atts['loop'] )
		) {
			return;
		}

		$key = $track->stable_key();

		if ( isset( self::$videos[ $key ] ) ) {
			return;
		}

		$data = self::describe( $track, $atts, $duration, $post, array() === self::$videos ? $player : ( '' === $player ? null : $player ) );

		/**
		 * What search engines are told about a video. Return an empty array
		 * to tell them nothing.
		 *
		 * @param array<string, mixed> $data  A schema.org VideoObject.
		 * @param array<string, mixed> $atts  The player's attributes.
		 * @param Track                $track The video.
		 * @param WP_Post              $post  The page it is on.
		 */
		$data = apply_filters( 'imagina_player_video_data', $data, $atts, $track, $post );

		if ( is_array( $data ) && array() !== $data ) {
			self::$videos[ $key ] = $data;
		}
	}

	/**
	 * @param array<string, mixed> $atts
	 * @param string|null          $player Null when a link could not say which
	 *                                     of the page's players it is for.
	 * @return array<string, mixed> Empty when what is required is not known.
	 */
	private static function describe( Track $track, array $atts, float $duration, WP_Post $post, ?string $player ): array {
		$title = '' !== $track->title ? $track->title : self::plain( get_the_title( $post ) );
		$image = Clip::image( $track, $post );

		if ( '' === $title || 1 !== preg_match( '#^https?://#i', $image ) ) {
			return array();
		}

		$data = array(
			'@type'        => 'VideoObject',
			'name'         => $title,
			'thumbnailUrl' => $image,
			'uploadDate'   => (string) get_post_time( DATE_ATOM, false, $post ),
		);

		if ( '' !== $post->post_excerpt ) {
			$data['description'] = self::plain( $post->post_excerpt );
		}

		if ( $duration >= 1 ) {
			$data['duration'] = self::length( $duration );
		}

		if ( null !== $track->provider ) {
			$data['embedUrl'] = $track->provider->embed_url( false );
		} elseif ( Vault::is_protected( $track->attachment_id ) || $track->is_stream() ) {
			// Its address is a link good for a while and for one visitor.
			$data['embedUrl'] = Clip::url( $post, self::moment( 0, 0, (string) $player ), true );
		} else {
			$data['contentUrl'] = $track->src;
		}

		if ( null !== $player ) {
			$data += self::moments( (array) $atts['chapters'], $duration, $post, $player );
		}

		return $data;
	}

	/**
	 * Its chapters, each with a link that opens the page there; without any,
	 * how such a link is made, for the search engine to find them itself.
	 *
	 * @param array<int, array<string, mixed>> $chapters
	 * @return array<string, mixed>
	 */
	private static function moments( array $chapters, float $duration, WP_Post $post, string $player ): array {
		$chapters = array_values( $chapters );

		if ( array() === $chapters ) {
			return $duration < 30 ? array() : array(
				'potentialAction' => array(
					'@type'             => 'SeekToAction',
					'target'            => str_replace( 't=' . self::ANY, 't={seek_to_second_number}', Clip::url( $post, self::moment( self::ANY, 0, $player ) ) ),
					'startOffset-input' => 'required name=seek_to_second_number',
				),
			);
		}

		$parts = array();

		foreach ( $chapters as $index => $chapter ) {
			$start = (float) ( $chapter['start'] ?? 0 );
			$end   = (float) ( $chapters[ $index + 1 ]['start'] ?? $duration );
			$name  = (string) ( $chapter['title'] ?? '' );

			if ( '' === $name ) {
				continue;
			}

			$part = array(
				'@type'       => 'Clip',
				'name'        => $name,
				'startOffset' => (int) floor( $start ),
				'url'         => Clip::url( $post, self::moment( $start, 0, $player ) ),
			);

			// The last one's is the video's, which may not be known yet.
			if ( $end > $start ) {
				$part['endOffset'] = (int) floor( $end );
			}

			$parts[] = $part;
		}

		return array() === $parts ? array() : array( 'hasPart' => $parts );
	}

	/** @return array{start: float, end: float, player: string} */
	private static function moment( float $start, float $end, string $player ): array {
		return array(
			'start'  => $start,
			'end'    => $end,
			'player' => $player,
		);
	}

	/** `95` as `PT1M35S`. */
	public static function length( float $seconds ): string {
		$whole   = (int) round( $seconds );
		$hours   = intdiv( $whole, 3600 );
		$minutes = intdiv( $whole % 3600, 60 );
		$rest    = $whole % 60;

		return 'PT' . ( $hours > 0 ? $hours . 'H' : '' ) . ( $minutes > 0 ? $minutes . 'M' : '' ) . ( $rest > 0 || $whole < 1 ? $rest . 'S' : '' );
	}

	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	public function print(): void {
		if ( array() === self::$videos ) {
			return;
		}

		$videos = array_values( self::$videos );
		$data   = array( '@context' => 'https://schema.org' ) + ( 1 === count( $videos ) ? $videos[0] : array( '@graph' => $videos ) );

		self::$videos = array();

		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON, with nothing in it that could close the tag.
	}
}
