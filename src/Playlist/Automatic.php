<?php
/**
 * A list that fills itself.
 *
 * With the players in the site's own posts, or with a feed: a podcast's, or a
 * YouTube channel's. What is saved in the block is where to look, and each new
 * episode is in the list without anybody opening the page to add it.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Playlist;

use ImaginaPlayer\Media\DynamicSource;
use ImaginaPlayer\Media\Track;
use ImaginaPlayer\Support\PageCache;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Automatic {

	public const POSTS = 'posts';

	public const FEED = 'feed';

	/** Tracks a list can ask for. */
	public const MOST = 50;

	/** The orders on offer. */
	public const ORDERS = array( 'new', 'old', 'title', 'menu' );

	/**
	 * The pages that carry one, each with what fills it, to let go of when
	 * there is something new: `123 posts:episode`, or `0 …` for a list on
	 * pages that are not one post's.
	 */
	private const PAGES = 'imagina_player_list_pages';

	private const MOST_PAGES = 200;

	/** Beyond these, emptying the whole cache is less work. */
	private const ONE_BY_ONE = 20;

	/**
	 * What has changed in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $changed = array();

	public function hooks(): void {
		add_action( 'transition_post_status', array( $this, 'post_changed' ), 10, 3 );
		add_action( Feed::READ_HOOK, array( Feed::class, 'read_later' ), 10, 2 );
		add_action( Covers::FETCH_HOOK, array( Covers::class, 'fetch' ) );
		add_action( \ImaginaPlayer\Stats\Stats::PURGE_HOOK, array( Covers::class, 'purge' ) );
	}

	/**
	 * What the block, the widget and the shortcode ask for, made safe.
	 *
	 * @param array<string, mixed> $atts Raw attributes.
	 * @return array{source: string, postType: string, terms: array<int, int>, number: int, order: string, field: string, feed: string}
	 */
	public static function sanitize( array $atts ): array {
		$source = (string) ( $atts['source'] ?? '' );
		$order  = (string) ( $atts['order'] ?? '' );
		$number = (int) ( $atts['number'] ?? 0 );
		$terms  = array();

		// Kept in the block with their names, so the editor can show them
		// without asking; only the number is used.
		foreach ( (array) ( $atts['terms'] ?? array() ) as $term ) {
			$terms[] = (int) ( is_array( $term ) ? ( $term['id'] ?? 0 ) : $term );
		}

		$terms = array_values( array_unique( array_filter( $terms, static fn( int $id ): bool => $id > 0 ) ) );

		sort( $terms );

		return array(
			'source'   => in_array( $source, array( self::POSTS, self::FEED ), true ) ? $source : '',
			'postType' => sanitize_key( (string) ( $atts['postType'] ?? '' ) ) ?: 'post',
			'terms'    => $terms,
			'number'   => $number > 0 ? min( self::MOST, $number ) : 10,
			'order'    => in_array( $order, self::ORDERS, true ) ? $order : 'new',
			'field'    => DynamicSource::sanitize_key( (string) ( $atts['field'] ?? '' ) ),
			'feed'     => esc_url_raw( trim( (string) ( $atts['feed'] ?? '' ) ), array( 'http', 'https' ) ),
		);
	}

	/** Whether these attributes are of a list that fills itself. */
	public static function is( array $atts ): bool {
		return '' !== self::sanitize( $atts )['source'];
	}

	/**
	 * The tracks, as the list's own items.
	 *
	 * @param array<string, mixed> $atts Raw attributes.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( array $atts ): array {
		return self::look( $atts )['items'];
	}

	/**
	 * The tracks, and how many were left out for being of another kind.
	 *
	 * @param array<string, mixed> $atts Raw attributes.
	 * @return array{items: array<int, array<string, mixed>>, others: int}
	 */
	public static function look( array $atts ): array {
		$ask = self::sanitize( $atts );

		if ( '' === $ask['source'] ) {
			return array(
				'items'  => array(),
				'others' => 0,
			);
		}

		self::note_page( self::FEED === $ask['source'] ? Feed::name( $ask['feed'] ) : 'posts:' . $ask['postType'] );

		// Twice as many, for those that turn out to be of another kind.
		$found = self::FEED === $ask['source']
			? Feed::items( $ask['feed'], $ask['order'] )
			: Posts::items( $ask, 2 * $ask['number'] );
		$alike = self::of_a_kind( $found );
		$items = array_slice( $alike, 0, $ask['number'] );

		if ( self::FEED === $ask['source'] ) {
			$items = Covers::on( $items );
		}

		/**
		 * The tracks of a list that fills itself.
		 *
		 * @param array<int, array<string, mixed>> $items Each with `id` or `src`, `title`, `artist`, `thumbnail`, `duration`.
		 * @param array<string, mixed>             $ask   What was asked for.
		 */
		$items = array_values( array_filter( (array) apply_filters( 'imagina_player_automatic_items', $items, $ask ), 'is_array' ) );

		return array(
			'items'  => $items,
			// Only when they are missed: the list is shorter than was asked.
			'others' => count( $alike ) < $ask['number'] ? count( $found ) - count( $alike ) : 0,
		);
	}

	/** Which player plays it: a sound's, a video's, or a provider's. */
	public static function kind( int $id, string $src ): string {
		$track = Track::from_attributes(
			array(
				'attachmentId' => $id,
				'src'          => $src,
			)
		);

		return match ( true ) {
			null !== $track->provider => $track->provider->name,
			$track->is_video()        => 'video',
			default                   => 'audio',
		};
	}

	/**
	 * Those the same player can play.
	 *
	 * One list is one player, and a YouTube video does not go into the player
	 * of a sound. Somebody who fills a list by hand picks files that go
	 * together; here it is whichever kind there is most of.
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	public static function of_a_kind( array $items ): array {
		$kinds = array();

		foreach ( $items as $item ) {
			$kinds[ (string) ( $item['kind'] ?? '' ) ][] = $item;
		}

		$most = array();

		foreach ( $kinds as $those ) {
			if ( count( $those ) > count( $most ) ) {
				$most = $those;
			}
		}

		return $most;
	}

	/**
	 * Remember that this page carries one.
	 *
	 * A page kept in a cache is emptied by its plugin when the page itself is
	 * edited, and nothing tells it that a post somewhere else is now part of
	 * it.
	 *
	 * @param string $filled What fills it.
	 */
	private static function note_page( string $filled ): void {
		// Not one page: the editor's preview, a request of a script.
		if ( ! did_action( 'template_redirect' ) || is_preview() || is_404() || is_search() ) {
			return;
		}

		$page  = ( is_singular() ? (int) get_queried_object_id() : 0 ) . ' ' . $filled;
		$pages = (array) get_option( self::PAGES, array() );

		if ( ! in_array( $page, $pages, true ) ) {
			$pages[] = $page;
			update_option( self::PAGES, array_slice( $pages, -self::MOST_PAGES ), true );
		}
	}

	/**
	 * Something was published, changed or taken down.
	 *
	 * @param mixed $new  Status now.
	 * @param mixed $old  Status before.
	 * @param mixed $post The post.
	 */
	public function post_changed( $new, $old, $post ): void {
		if (
			$post instanceof WP_Post
			&& ( 'publish' === $new || 'publish' === $old )
		) {
			self::changed( 'posts:' . $post->post_type );
		}
	}

	/**
	 * Let go of the pages filled with this, once, when the request is done.
	 *
	 * @param string $what What fills them, or how it begins.
	 */
	public static function changed( string $what ): void {
		if ( array() === self::$changed ) {
			add_action( 'shutdown', array( self::class, 'forget_pages' ), 5 );
		}

		self::$changed[ $what ] = true;
	}

	/** On its way out: by then what the change brings with it is saved too. */
	public static function forget_pages(): void {
		$pages = array();

		foreach ( (array) get_option( self::PAGES, array() ) as $line ) {
			[ $page, $filled ] = explode( ' ', (string) $line, 2 ) + array( '', '' );

			foreach ( array_keys( self::$changed ) as $what ) {
				if ( $filled === $what || ( str_ends_with( $what, ':' ) && str_starts_with( $filled, $what ) ) ) {
					$pages[ (int) $page ] = true;
				}
			}
		}

		self::$changed = array();

		if ( isset( $pages[0] ) || count( $pages ) > self::ONE_BY_ONE ) {
			PageCache::clear();
			return;
		}

		array_map( array( PageCache::class, 'forget' ), array_keys( $pages ) );
	}
}
