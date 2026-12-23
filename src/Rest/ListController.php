<?php
/**
 * What the editor asks about a list that fills itself: what it would have in
 * it now, and which categories there are to fill it with.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Playlist\Automatic;
use ImaginaPlayer\Playlist\Feed;
use ImaginaPlayer\Playlist\Posts;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ListController {

	/** Terms offered at once; the rest are found by typing. */
	private const TERMS = 50;

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$author = static fn(): bool => current_user_can( 'edit_posts' );

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/list',
			array(
				// Sent rather than asked for: an address in an address is
				// what some firewalls stop.
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'look' ),
				'permission_callback' => $author,
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/list/terms',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'terms' ),
				'permission_callback' => $author,
				'args'                => array(
					'postType' => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/** What a list like this has in it. No addresses: only what is shown. */
	public function look( WP_REST_Request $request ): WP_REST_Response {
		$ask = Automatic::sanitize( (array) $request->get_json_params() );

		if ( Automatic::FEED === $ask['source'] ) {
			Feed::refresh( $ask['feed'], $ask['order'] );
		}

		$found = Automatic::look( $ask );

		return new WP_REST_Response(
			array(
				'items'   => array_map(
					static fn( array $item ): array => array(
						'title'     => (string) ( $item['title'] ?? '' ),
						'artist'    => (string) ( $item['artist'] ?? '' ),
						'thumbnail' => (string) ( $item['thumbnail'] ?? '' ),
						'duration'  => (float) ( $item['duration'] ?? 0 ),
					),
					$found['items']
				),
				'others'  => $found['others'],
				'trouble' => Automatic::FEED === $ask['source'] ? Feed::trouble( $ask['feed'], $ask['order'] ) : '',
			)
		);
	}

	public function terms( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( self::found( (string) $request->get_param( 'postType' ), (string) $request->get_param( 'search' ) ) );
	}

	/**
	 * The categories, tags and whatever else a kind of post is sorted by.
	 *
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function found( string $type, string $search = '', int $most = self::TERMS ): array {
		$type       = sanitize_key( $type );
		$taxonomies = array();

		foreach ( isset( Posts::types()[ $type ] ) ? get_object_taxonomies( $type, 'objects' ) : array() as $taxonomy ) {
			if ( $taxonomy->public && 'post_format' !== $taxonomy->name ) {
				$taxonomies[ $taxonomy->name ] = (string) ( $taxonomy->labels->singular_name ?? $taxonomy->name );
			}
		}

		$terms = array() === $taxonomies ? array() : get_terms(
			array(
				'taxonomy'   => array_keys( $taxonomies ),
				'search'     => sanitize_text_field( $search ),
				'number'     => $most,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'hide_empty' => false,
			)
		);

		$found = array();

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$name = html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				$found[] = array(
					'id'   => (int) $term->term_id,
					// Two may be called the same: a category and a tag.
					'name' => count( $taxonomies ) > 1 ? $taxonomies[ $term->taxonomy ] . ': ' . $name : $name,
				);
			}
		}

		return $found;
	}
}
