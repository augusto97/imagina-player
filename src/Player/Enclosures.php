<?php
/**
 * Keeps a locked player's file out of the site's feeds.
 *
 * WordPress lists every audio and video address it finds in a post as an
 * enclosure, which is how a podcast's episodes reach the apps that play them.
 * It reads them from the stored content, where a player behind a rule carries
 * its file like any other: the page would not say where it was, and the feed
 * did.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Player;

use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Share\Clip;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Enclosures {

	/**
	 * Locked addresses by post, for the length of a request: a feed asks once
	 * for every enclosure of every post in it.
	 *
	 * @var array<int, array<string, true>>
	 */
	private array $locked = array();

	public function hooks(): void {
		// What WordPress is about to remember about a post…
		add_filter( 'enclosure_links', array( $this, 'filter_links' ), 10, 2 );
		// …and what it already remembered, on its way into a feed.
		add_filter( 'rss_enclosure', array( $this, 'filter_tag' ) );
		add_filter( 'atom_enclosure', array( $this, 'filter_tag' ) );
	}

	/**
	 * @param mixed $links   Addresses found in the post.
	 * @param mixed $post_id The post.
	 * @return mixed
	 */
	public function filter_links( $links, $post_id = 0 ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}

		$locked = $this->locked( (int) $post_id );

		return array_filter( $links, static fn( $link ): bool => ! isset( $locked[ self::plain( (string) $link ) ] ) );
	}

	/**
	 * @param mixed $tag The feed's own markup for one enclosure.
	 * @return mixed
	 */
	public function filter_tag( $tag ) {
		$locked = $this->locked( (int) get_the_ID() );

		if ( array() === $locked || 1 !== preg_match( '/(?:url|href)=["\']([^"\']+)["\']/', (string) $tag, $found ) ) {
			return $tag;
		}

		return isset( $locked[ self::plain( html_entity_decode( $found[1], ENT_QUOTES ) ) ] ) ? '' : $tag;
	}

	/**
	 * Every address the post's locked players carry.
	 *
	 * An address a player open to everyone carries as well is not one of
	 * them: its author published it.
	 *
	 * @return array<string, true>
	 */
	private function locked( int $post_id ): array {
		if ( isset( $this->locked[ $post_id ] ) ) {
			return $this->locked[ $post_id ];
		}

		$post   = $post_id > 0 ? get_post( $post_id ) : null;
		$locked = array();
		$open   = array();

		if ( $post instanceof WP_Post && preg_match( '/access_?rule/i', $post->post_content ) ) {
			foreach ( Clip::everything( parse_blocks( $post->post_content ) ) as $attributes ) {
				if ( Access::ANYONE === Access::rule( (string) ( $attributes['accessRule'] ?? '' ) ) ) {
					$open += self::addresses( $attributes );
				} else {
					$locked += self::addresses( $attributes );
				}
			}
		}

		$this->locked[ $post_id ] = array_diff_key( $locked, $open );

		return $this->locked[ $post_id ];
	}

	/**
	 * The files a player names: by their address, by their number, and in
	 * the lists it carries.
	 *
	 * @param array<string, mixed> $attributes A player's attributes, or one row of a list.
	 * @return array<string, true>
	 */
	private static function addresses( array $attributes ): array {
		$found = array();

		foreach ( array( 'src', 'downloadUrl' ) as $key ) {
			if ( is_string( $attributes[ $key ] ?? null ) && '' !== $attributes[ $key ] ) {
				$found[ self::plain( $attributes[ $key ] ) ] = true;
			}
		}

		foreach ( array( 'attachmentId', 'id' ) as $key ) {
			$url = is_numeric( $attributes[ $key ] ?? null ) ? wp_get_attachment_url( (int) $attributes[ $key ] ) : false;

			if ( is_string( $url ) && '' !== $url ) {
				$found[ self::plain( $url ) ] = true;
			}
		}

		foreach ( array( 'items', 'sources', 'audioTracks' ) as $key ) {
			foreach ( is_array( $attributes[ $key ] ?? null ) ? $attributes[ $key ] : array() as $row ) {
				$found += is_array( $row ) ? self::addresses( $row ) : array();
			}
		}

		return $found;
	}

	/**
	 * An address as two ways of writing it agree on: without its query,
	 * which a block stores escaped and WordPress reads as it is stored.
	 */
	private static function plain( string $url ): string {
		$id = ProtectedMedia::id_from_address( $url );

		return $id > 0 ? 'file:' . $id : (string) preg_replace( '/[?#].*$/s', '', trim( $url ) );
	}
}
