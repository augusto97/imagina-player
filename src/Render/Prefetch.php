<?php
/**
 * Reading what a page's players need in one go.
 *
 * Every player asks for its file, the file's details and its waveform, and
 * WordPress answers each with a query of its own: a page of twenty episodes
 * was sixty of them. The page says which files it carries before any player
 * is drawn, so they are all read at once.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Render;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Prefetch {

	public function hooks(): void {
		add_action( 'wp', array( self::class, 'prime' ) );
	}

	public static function prime(): void {
		global $wp_query;

		if ( is_admin() || is_feed() || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();

		foreach ( (array) ( $wp_query->posts ?? array() ) as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids = array_merge( $ids, self::ids( (string) $post->post_content ) );
			}
		}

		$ids = array_values( array_unique( $ids ) );

		// One file is one file, however it is asked for.
		if ( count( $ids ) > 1 ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * The library files the players in some content name.
	 *
	 * Read off the text rather than parsed: this runs on every page, and all
	 * it decides is what is read early.
	 *
	 * @return array<int, int>
	 */
	public static function ids( string $content ): array {
		if ( ! str_contains( $content, 'imagina' ) ) {
			return array();
		}

		$ids = array();

		if ( preg_match_all( '#<!-- wp:imagina/[\w-]+ (\{.*?\}) /?-->#s', $content, $blocks ) ) {
			preg_match_all( '#"(?:attachmentId|posterId|thumbnailId|id)":(\d+)#', implode( ' ', $blocks[1] ), $named );

			$ids = $named[1];
		}

		if ( preg_match_all( '#\[imagina_player\b[^\]]*?attachment_id=["\']?(\d+)#', $content, $shortcodes ) ) {
			$ids = array_merge( $ids, $shortcodes[1] );
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}
}
