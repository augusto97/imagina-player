<?php
/**
 * [imagina_playlist feed="…"], [imagina_playlist category="podcast"],
 * [imagina_playlist ids="12,15,18"]
 *
 * A list where there are no blocks: a classic page, a widget, a theme's file.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Shortcodes;

use ImaginaPlayer\Playlist\Automatic;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Settings;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PlaylistShortcode {

	public const TAG = 'imagina_playlist';

	public function hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function render( $atts = array() ): string {
		$mapped = self::attributes( is_array( $atts ) ? $atts : array() );
		$html   = ( new PlaylistRenderer() )->render( $mapped );

		if ( '' === $html ) {
			return '';
		}

		$classes = array_map( 'sanitize_html_class', preg_split( '/\s+/', $mapped['className'] ) ?: array() );

		return '<div class="' . esc_attr( trim( 'imgp-block ' . implode( ' ', $classes ) ) ) . '">' . $html . '</div>';
	}

	/**
	 * What a shortcode's attributes are as the block's.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return array<string, mixed>
	 */
	public static function attributes( array $atts ): array {
		$atts = shortcode_atts(
			array(
				'ids'               => '',
				'feed'              => '',
				'post_type'         => '',
				'category'          => '',
				'tag'               => '',
				'terms'             => '',
				'field'             => '',
				'number'            => '',
				'order'             => 'new',
				'layout'            => 'list',
				'heading'           => '',
				'heading_level'     => '3',
				'preset'            => Settings::DEFAULT_PRESET,
				'course'            => '',
				'course_sequential' => '',
				'course_key'        => '',
				'complete_lesson'   => '',
				'access_rule'       => '',
				'access_ids'        => '',
				'access_message'    => '',
				'access_button'     => '',
				'access_url'        => '',
				'sample'            => '',
				'sample_start'      => '',
				'class'             => '',
			),
			array_change_key_case( $atts, CASE_LOWER ),
			self::TAG
		);

		$items = array();

		foreach ( wp_parse_id_list( (string) $atts['ids'] ) as $id ) {
			$items[] = array( 'id' => $id );
		}

		$terms = array_merge(
			self::terms( (string) $atts['category'], 'category' ),
			self::terms( (string) $atts['tag'], 'post_tag' ),
			wp_parse_id_list( (string) $atts['terms'] )
		);

		// One that does not exist fills nothing, rather than with everything.
		if ( array() === $terms && '' !== $atts['category'] . $atts['tag'] . $atts['terms'] ) {
			$terms = array( PHP_INT_MAX );
		}

		$source = match ( true ) {
			'' !== $atts['feed']  => Automatic::FEED,
			array() !== $items    => '',
			default               => Automatic::POSTS,
		};

		return array(
			'source'           => $source,
			'items'            => $items,
			'feed'             => (string) $atts['feed'],
			'postType'         => (string) $atts['post_type'],
			'terms'            => $terms,
			'field'            => (string) $atts['field'],
			'number'           => (int) $atts['number'],
			'order'            => (string) $atts['order'],
			'layout'           => (string) $atts['layout'],
			'heading'          => (string) $atts['heading'],
			'headingLevel'     => (int) $atts['heading_level'],
			'preset'           => (string) $atts['preset'],
			'course'           => self::yes( $atts['course'] ),
			'courseSequential' => self::yes( $atts['course_sequential'] ),
			'courseKey'        => (string) $atts['course_key'],
			'completeLesson'   => self::yes( $atts['complete_lesson'] ),
			'accessRule'       => (string) $atts['access_rule'],
			'accessIds'        => (string) $atts['access_ids'],
			'accessMessage'    => (string) $atts['access_message'],
			'accessButton'     => (string) $atts['access_button'],
			'accessUrl'        => (string) $atts['access_url'],
			'sampleSeconds'    => (int) $atts['sample'],
			'sampleStart'      => $atts['sample_start'],
			'className'        => (string) $atts['class'],
		);
	}

	/**
	 * By the name in its address, or by its number.
	 *
	 * @return array<int, int>
	 */
	private static function terms( string $list, string $taxonomy ): array {
		$ids = array();

		foreach ( array_filter( array_map( 'trim', explode( ',', $list ) ) ) as $one ) {
			$term = get_term_by( 'slug', sanitize_title( $one ), $taxonomy );
			$term = $term instanceof WP_Term || ! ctype_digit( $one ) ? $term : get_term( (int) $one, $taxonomy );

			if ( $term instanceof WP_Term ) {
				$ids[] = (int) $term->term_id;
			}
		}

		return $ids;
	}

	private static function yes( mixed $value ): bool {
		return in_array( strtolower( (string) $value ), array( '1', 'yes', 'true', 'on' ), true );
	}
}
