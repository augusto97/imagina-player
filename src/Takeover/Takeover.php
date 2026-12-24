<?php
/**
 * The players another plugin left in this site's pages, played by this one.
 *
 * Nobody changes plugin with two hundred pages to go through by hand. So the
 * pages are left as they are: the players the other plugin had saved are
 * copied, and once it is switched off its shortcodes, its blocks and its
 * Elementor widgets — which would be words between brackets, and holes — are
 * answered here. Switched on again it answers for itself, and nothing has
 * been lost on the way.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Takeover;

use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Support\PageCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Takeover {

	/** Which plugins' players are played here, and since when. Read on every page. */
	public const OPTION = 'imagina_player_takeover';

	/** Those players. Read when one is drawn. */
	public const PLAYERS = 'imagina_player_takeover_players';

	/** Pages shown of those that have one. */
	private const PAGES = 50;

	/** @return array<string, Source> By the name of their folder. */
	public static function sources(): array {
		return array(
			'radio-player'       => new RadioPlayer(),
			'html5-audio-player' => new Html5AudioPlayer(),
		);
	}

	public function hooks(): void {
		if ( array() === self::taken() ) {
			return;
		}

		// After everybody: whatever is registered by then is somebody's.
		add_action( 'init', array( $this, 'stand_in' ), PHP_INT_MAX );
		add_action( 'elementor/widgets/register', array( $this, 'stand_in_widgets' ), PHP_INT_MAX );

		// The last moment they can have changed.
		add_action( 'deactivated_plugin', array( self::class, 'copy_again' ) );
	}

	/** @return array<string, int> Since when, by source. */
	public static function taken(): array {
		$taken = get_option( self::OPTION, array() );

		return is_array( $taken ) && array() !== $taken ? array_map( 'intval', array_intersect_key( $taken, self::sources() ) ) : array();
	}

	/** Copy a plugin's players and play them from now on when it does not. */
	public static function take( string $source ): void {
		$from = self::sources()[ $source ] ?? null;

		if ( null === $from ) {
			return;
		}

		$players = self::players();
		$found   = $from->read();

		// Nothing there any more is no reason to forget what there was.
		if ( array() !== $found || ! isset( $players[ $source ] ) ) {
			$players[ $source ] = $found;

			update_option( self::PLAYERS, $players, false );
		}

		update_option( self::OPTION, array( $source => time() ) + self::taken(), true );
		PageCache::clear();
	}

	/** Leave them alone again. */
	public static function leave( string $source ): void {
		$players = self::players();
		$taken   = self::taken();

		unset( $players[ $source ], $taken[ $source ] );

		if ( array() === $taken ) {
			delete_option( self::OPTION );
			delete_option( self::PLAYERS );
		} else {
			update_option( self::PLAYERS, $players, false );
			update_option( self::OPTION, $taken, true );
		}

		PageCache::clear();
	}

	/** One of them has just been switched off. */
	public static function copy_again(): void {
		foreach ( array_keys( self::taken() ) as $source ) {
			if ( self::sources()[ $source ]->active() ) {
				self::take( $source );
			}
		}
	}

	/** Answer for the plugins that are not here to do it. */
	public function stand_in(): void {
		foreach ( self::away() as $source => $from ) {
			foreach ( $from->shortcodes() as $tag ) {
				if ( ! shortcode_exists( $tag ) ) {
					add_shortcode(
						$tag,
						static fn( $atts ): string => self::draw( $from->from_shortcode( $tag, is_array( $atts ) ? $atts : array(), self::saved( $source ) ) )
					);
				}
			}

			foreach ( $from->blocks() as $name ) {
				if ( function_exists( 'register_block_type' ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
					register_block_type(
						$name,
						array(
							'render_callback' => static fn( array $atts ): string => self::draw( $from->from_block( $name, $atts, self::saved( $source ) ), (string) ( $atts['align'] ?? '' ) ),
						)
					);
				}
			}
		}
	}

	/** @param object $widgets Elementor's widgets manager. */
	public function stand_in_widgets( $widgets ): void {
		if ( ! \ImaginaPlayer\Integrations\Elementor\Integration::supported() ) {
			return;
		}

		foreach ( self::away() as $source => $from ) {
			if ( null === $widgets->get_widget_types( $from->widget() ) ) {
				$widgets->register( 'radio-player' === $source ? new \ImaginaPlayer\Integrations\Elementor\RadioPlayerStandIn() : new \ImaginaPlayer\Integrations\Elementor\Html5AudioPlayerStandIn() );
			}
		}
	}

	/**
	 * What is answered for here, for the block editor, which can then offer
	 * to put a block of ours in its place.
	 *
	 * @return array{blocks: array<int, string>, shortcodes: array<int, string>}|null
	 */
	public static function answered(): ?array {
		$away = self::away();

		return array() === $away ? null : array(
			'blocks'     => array_merge( ...array_values( array_map( static fn( Source $from ): array => $from->blocks(), $away ) ) ),
			'shortcodes' => array_merge( ...array_values( array_map( static fn( Source $from ): array => $from->shortcodes(), $away ) ) ),
		);
	}

	/** @return array<string, Source> Those taken over that are switched off. */
	public static function away(): array {
		return array_filter(
			array_intersect_key( self::sources(), self::taken() ),
			static fn( Source $from ): bool => ! $from->active()
		);
	}

	/**
	 * One of theirs, drawn as one of ours.
	 *
	 * @param array<string, mixed>|null $made  As `Made` returns it.
	 * @param string                    $align Where the block was put.
	 */
	public static function draw( ?array $made, string $align = '' ): string {
		if ( null === $made ) {
			return '';
		}

		$atts  = $made['attributes'];
		$width = (string) ( $atts[ Made::WIDTH ] ?? '' );

		// Only its own plugin can play what is behind the address.
		if ( Made::CLOSED === $made['note'] && empty( $atts['items'] ) ) {
			return ! current_user_can( 'edit_posts' ) ? '' : '<div class="imgp imgp--empty"><p>'
				. esc_html__( 'Imagina Player: this one was on SoundCloud or Google Drive, which only the other plugin could play. Upload the file to the media library and put a player here.', 'imagina-player' )
				. '</p></div>';
		}

		$html = Made::LIST === $made['block'] ? ( new PlaylistRenderer() )->render( $atts ) : ( new PlayerRenderer() )->render( $atts );

		if ( '' === $html ) {
			return '';
		}

		return sprintf(
			'<div class="imgp-block%s">%s</div>',
			in_array( $align, array( 'left', 'center', 'right', 'wide', 'full' ), true ) ? ' align' . $align : '',
			'' === $width ? $html : '<div style="max-width:' . esc_attr( $width ) . '">' . $html . '</div>'
		);
	}

	/**
	 * One of theirs as a block of ours, to paste or to put in its place.
	 *
	 * @param array<string, mixed> $made As `Made` returns it.
	 */
	public static function markup( array $made ): string {
		$atts = $made['attributes'];

		unset( $atts[ Made::WIDTH ] );

		return serialize_block(
			array(
				'blockName'    => $made['block'],
				'attrs'        => $atts,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * What a post has of theirs, block or shortcode, as a block of ours.
	 *
	 * @param string $content One block of a post, as it is saved.
	 */
	public static function convert( string $content ): string {
		foreach ( self::away() as $source => $from ) {
			$made  = null;
			$block = parse_blocks( $content )[0] ?? array();

			if ( null !== ( $block['blockName'] ?? null ) ) {
				$made = $from->from_block( (string) $block['blockName'], (array) $block['attrs'], self::saved( $source ) );
			}

			if ( null === $made && 1 === preg_match( '/^\s*' . get_shortcode_regex( $from->shortcodes() ) . '\s*$/s', $content, $found ) ) {
				$atts = shortcode_parse_atts( $found[3] );
				$made = $from->from_shortcode( $found[2], is_array( $atts ) ? $atts : array(), self::saved( $source ) );
			}

			if ( null !== $made && Made::CLOSED !== $made['note'] && ! empty( $made['attributes'] ) ) {
				return self::markup( $made );
			}
		}

		return '';
	}

	/**
	 * What there is on this site of each, for the settings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function report(): array {
		$taken  = self::taken();
		$report = array();

		foreach ( self::sources() as $id => $from ) {
			$there   = $from->read();
			$players = isset( $taken[ $id ] ) ? self::saved( $id ) : $there;
			$pages   = self::pages( $from );

			if ( array() === $players && array() === $there && array() === $pages && ! isset( $taken[ $id ] ) ) {
				continue;
			}

			$rows = array();

			foreach ( $players as $number => $made ) {
				$rows[] = array(
					'id'     => $number,
					'title'  => (string) $made['title'],
					'kind'   => self::kind( $made ),
					'closed' => Made::CLOSED === $made['note'],
					'empty'  => empty( $made['attributes']['src'] ) && empty( $made['attributes']['items'] ),
					'block'  => self::markup( $made ),
				);
			}

			$report[] = array(
				'id'      => $id,
				'name'    => $from->name(),
				'active'  => $from->active(),
				'since'   => $taken[ $id ] ?? 0,
				'there'   => count( $there ),
				'players' => $rows,
				'pages'   => array_slice( $pages, 0, self::PAGES ),
				'more'    => count( $pages ) > self::PAGES,
			);
		}

		return $report;
	}

	/** @return array<string, mixed>|null One of them, copied or still there. */
	public static function player( string $source, int $id ): ?array {
		$from = self::sources()[ $source ] ?? null;

		if ( null === $from ) {
			return null;
		}

		return ( isset( self::taken()[ $source ] ) ? self::saved( $source ) : $from->read() )[ $id ] ?? null;
	}

	/** @param array<string, mixed> $made As `Made` returns it. */
	private static function kind( array $made ): string {
		$atts = $made['attributes'];

		if ( Made::LIST === $made['block'] ) {
			return empty( $atts['stations'] ) ? 'list' : 'stations';
		}

		return empty( $atts['station'] ) ? 'audio' : 'station';
	}

	/**
	 * Where they are used: posts, pages, templates and widgets.
	 *
	 * @return array<int, array{title: string, url: string}>
	 */
	private static function pages( Source $from ): array {
		global $wpdb;

		$where = array();
		$with  = array();

		foreach ( $from->traces() as $trace ) {
			$where[] = 'p.post_content LIKE %s';
			$with[]  = '%' . $wpdb->esc_like( $trace ) . '%';
		}

		$with[] = '%' . $wpdb->esc_like( '"widgetType":"' . $from->widget() . '"' ) . '%';
		$with[] = self::PAGES + 1;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- asked for by the settings screen, and only there.
		$posts = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_title FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data'
				WHERE p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND p.post_type NOT IN ( 'revision', 'audioplayer', 'radioplayer' )
				AND ( " . implode( ' OR ', $where ) . ' OR m.meta_value LIKE %s )
				ORDER BY p.ID DESC LIMIT %d',
				$with
			),
			ARRAY_A
		);
		// phpcs:enable

		$pages = array();

		foreach ( $posts as $post ) {
			$pages[] = array(
				'title' => '' !== (string) $post['post_title'] ? (string) $post['post_title'] : '#' . $post['ID'],
				'url'   => (string) ( get_permalink( (int) $post['ID'] ) ?: '' ),
			);
		}

		foreach ( array( 'widget_block', 'widget_text', 'widget_custom_html' ) as $option ) {
			$widgets = (string) wp_json_encode( get_option( $option, array() ), JSON_UNESCAPED_SLASHES );

			foreach ( $from->traces() as $trace ) {
				if ( str_contains( $widgets, $trace ) ) {
					$pages[] = array(
						'title' => __( 'A widget', 'imagina-player' ),
						'url'   => admin_url( 'widgets.php' ),
					);

					return $pages;
				}
			}
		}

		return $pages;
	}

	/** @return array<string, array<int, array<string, mixed>>> */
	private static function players(): array {
		$players = get_option( self::PLAYERS, array() );

		return is_array( $players ) ? $players : array();
	}

	/** @return array<int, array<string, mixed>> */
	public static function saved( string $source ): array {
		return (array) ( self::players()[ $source ] ?? array() );
	}
}
