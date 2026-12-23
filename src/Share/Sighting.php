<?php
/**
 * Whether a post really shows a player to this visitor.
 *
 * What a post's content says and what a visitor sees are two things: a
 * membership plugin takes the content away on `the_content`, and a clip's
 * card or its frame, read straight from the post, gave it back. So the
 * content is drawn the way the page would draw it, every player leaves a
 * mark instead of itself, and only a player whose mark is still there when
 * everybody has had their say is one this visitor is shown.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Share;

use ImaginaPlayer\Media\DynamicSource;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Playlist\Posts;
use ImaginaPlayer\Protection\ProtectedMedia;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sighting {

	/**
	 * The marks left so far, each with the player that left it; null when
	 * nobody is looking.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $marks = null;

	/**
	 * The mark a player leaves instead of itself, or null when nobody is
	 * looking and it should draw itself.
	 *
	 * @param array<string, mixed> $atts The player's attributes.
	 */
	public static function mark( array $atts ): ?string {
		if ( null === self::$marks ) {
			return null;
		}

		$mark                 = '<!--imgp-' . count( self::$marks ) . '-' . wp_generate_password( 8, false, false ) . '-->';
		self::$marks[ $mark ] = $atts;

		return $mark;
	}

	/**
	 * The text of a post as this visitor would read it, when it shows them
	 * this player; null when it does not.
	 *
	 * @param array<string, mixed> $atts The player's attributes.
	 */
	public static function text( WP_Post $post, array $atts ): ?string {
		self::$marks = array();

		try {
			$html = self::content( $post );
			$seen = false;

			foreach ( self::$marks as $mark => $player ) {
				$seen = $seen || ( self::name( $atts ) === self::name( $player ) && str_contains( $html, $mark ) );
			}
		} finally {
			self::$marks = null;
		}

		if ( ! $seen ) {
			return null;
		}

		// A space where a block ends, or two paragraphs read as one word.
		$spaced = (string) preg_replace( '#</(?:p|div|h[1-6]|li|td|th|figcaption|blockquote)>|<br\b[^>]*>#i', ' $0', $html );

		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $spaced ) ) );
	}

	/**
	 * What a post shows this visitor, and what plays in it, in order: our own
	 * players with their attributes, and anybody else's with their address.
	 *
	 * @return array{html: string, players: array<int, array<string, mixed>>}
	 */
	public static function players( WP_Post $post ): array {
		self::$marks = array();

		// What the content asks for is for its own page, not for this one.
		$scripts = wp_scripts()->queue;
		$styles  = wp_styles()->queue;

		try {
			$html  = self::content( $post );
			$marks = self::$marks;
		} finally {
			self::$marks         = null;
			wp_scripts()->queue = $scripts;
			wp_styles()->queue  = $styles;
		}

		$players = array();

		foreach ( preg_split( '/(<!--imgp-\d+-\w+-->)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array() as $piece ) {
			if ( isset( $marks[ $piece ] ) ) {
				$players[] = $marks[ $piece ];
			} else {
				array_push( $players, ...Posts::strangers( $piece ) );
			}
		}

		return array(
			'html'    => $html,
			'players' => $players,
		);
	}

	/** Which file a player plays: enough to tell it from the others. */
	private static function name( array $atts ): string {
		$field = DynamicSource::sanitize_key( (string) ( $atts['sourceField'] ?? '' ) );

		if ( '' !== $field ) {
			return 'field:' . $field;
		}

		$src = Attributes::sanitize_media_url( (string) ( $atts['src'] ?? '' ) );
		$id  = (int) ( $atts['attachmentId'] ?? 0 );
		$id  = $id > 0 ? $id : ProtectedMedia::id_from_address( $src );

		return $id > 0 ? 'file:' . $id : 'address:' . $src;
	}

	/**
	 * The post's content, drawn in the page's own loop.
	 *
	 * In the loop and in the main query, because that is where a plugin that
	 * closes content looks before closing it: drawn anywhere else, some of
	 * them let it through. Whatever the loop's hooks print is thrown away.
	 */
	private static function content( WP_Post $post ): string {
		global $wp_query, $wp_the_query, $wp_filter;

		$page  = array( $wp_query, $wp_the_query, $GLOBALS['post'] ?? null );
		$hooks = $wp_filter['the_content'] ?? null;
		$html = '';

		// phpcs:disable WordPress.WP.GlobalVariablesOverride -- put back below.
		$wp_query     = new WP_Query(
			array(
				'page' === $post->post_type ? 'page_id' : 'p' => $post->ID,
				'post_type'   => $post->post_type,
				'post_status' => 'publish',
			)
		);
		$wp_the_query = $wp_query;

		/*
		 * With a copy of what is hooked to the content. WordPress takes the
		 * one that makes paragraphs off it for a page with blocks and puts it
		 * back at the end. A shortcode in that page runs just before the end:
		 * drawing this post there put it back twice, once ahead of the blocks,
		 * and the next post on the page came out full of broken paragraphs.
		 */
		if ( null !== $hooks ) {
			$wp_filter['the_content'] = clone $hooks;
		}

		ob_start();

		try {
			while ( have_posts() ) {
				the_post();
				/** This filter is documented in wp-includes/post-template.php */
				$html .= (string) apply_filters( 'the_content', str_replace( '<!--nextpage-->', '', $post->post_content ) );
			}
		} finally {
			ob_end_clean();
			[ $wp_query, $wp_the_query, $GLOBALS['post'] ] = $page;

			if ( null !== $hooks ) {
				$wp_filter['the_content'] = $hooks;
			}

			if ( $GLOBALS['post'] instanceof WP_Post ) {
				setup_postdata( $GLOBALS['post'] );
			}
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride

		return $html;
	}
}
