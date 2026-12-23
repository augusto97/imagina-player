<?php
/**
 * The players in the site's posts, as a list's tracks.
 *
 * Only what anybody can see. A list is on one page and what is in it comes
 * from others, each with its own ideas about who reads it: a member's lesson
 * whose content a plugin takes away must not turn up, address and all, in a
 * list on the front page. So each post is drawn the way a visitor who has not
 * signed in would see it, and what its players leave there is what counts —
 * which also finds them wherever they were put: a block, a shortcode, a
 * builder's widget, a pattern used in every episode.
 *
 * Drawing a post costs what it costs, so what was found is kept, and only the
 * post that changes is drawn again.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Playlist;

use ImaginaPlayer\Media\DynamicSource;
use ImaginaPlayer\Media\Provider;
use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Share\Sighting;
use WP_Post;
use WP_Query;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Posts {

	/**
	 * For how long what was found in a post holds without the post changing.
	 *
	 * An hour: a plugin that closes content does it from its own settings,
	 * and the post never knows.
	 */
	private const HOLDS = HOUR_IN_SECONDS;

	/** And for how long it does when there is no time to look again now. */
	private const AT_MOST = DAY_IN_SECONDS;

	/** Seconds a page may spend looking into posts. The next one goes on. */
	private const PATIENCE = 2.0;

	/** Posts looked through for the ones that have a player. */
	private const LOOKED = 250;

	/** What the content of a post with something to play in it mentions. */
	private const HINTS = '#imagina|wp:(?:audio|video|embed|block|pattern|core-embed)|\[(?:audio|video|embed|playlist|elementor)|<(?:audio|video|iframe)|youtu\.?be|vimeo\.com|\.(?:mp3|m4a|ogg|wav|mp4|webm|m3u8)\b#i';

	/**
	 * The lessons of the courses plugins: made for whoever is enrolled, and
	 * some of those plugins send everybody else to another page instead of
	 * closing the content, which cannot be told by drawing it.
	 */
	private const LESSONS = array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'sfwd-assignment', 'lesson', 'tutor_quiz', 'lp_lesson', 'lp_quiz', 'llms_quiz', 'stm-lessons', 'stm-quizzes', 'mpcs-lesson', 'mpcs-quiz', 'course_unit' );

	/**
	 * The kinds of post a list can be made of.
	 *
	 * @return array<string, string> Name and label.
	 */
	public static function types(): array {
		$types = array();

		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( self::is_type( $type->name ) ) {
				$types[ $type->name ] = (string) ( $type->labels->name ?? $type->name );
			}
		}

		return $types;
	}

	private static function is_type( string $type ): bool {
		return 'attachment' !== $type && is_post_type_viewable( $type ) && ! in_array( $type, self::LESSONS, true );
	}

	/**
	 * @param array{postType: string, terms: array<int, int>, order: string, field: string} $ask  From `Automatic::sanitize()`.
	 * @param int                                                                          $most How many are enough.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( array $ask, int $most ): array {
		if ( ! self::is_type( $ask['postType'] ) ) {
			return array();
		}

		$key   = 'imgp_list_' . md5( \ImaginaPlayer\VERSION . '|' . (string) wp_json_encode( array( $ask['postType'], $ask['terms'], $ask['order'], $ask['field'] ) ) );
		$known = get_transient( $key );
		$known = is_array( $known ) ? $known : array();
		$kept  = $known;
		$items = array();
		$now   = time();
		$until = microtime( true ) + self::PATIENCE;
		$short = false;
		$here  = is_singular() ? (int) get_queried_object_id() : 0;
		$batch = max( 20, $most );

		for ( $page = 1; ( $page - 1 ) * $batch < self::LOOKED; $page++ ) {
			$posts = self::query( $ask, $batch, $page );

			foreach ( $posts as $post ) {
				// The page this list is on, if it is one of them.
				if ( $post->ID === $here ) {
					continue;
				}

				$last = $known[ $post->ID ] ?? null;
				$last = is_array( $last ) && $last['m'] === $post->post_modified_gmt && $last['u'] > $now - self::AT_MOST ? $last : null;

				/*
				 * Old, but the post has not changed: looked at again by a
				 * visitor who is not signed in, when there is time. Some of
				 * the plugins that close content remember for the rest of the
				 * page whom they closed it to, and it was not to a member.
				 */
				$again = null === $last || ( $last['u'] < $now && ! is_user_logged_in() );

				if ( $again && microtime( true ) < $until ) {
					$last = array(
						'm' => $post->post_modified_gmt,
						// Not all at the same minute, an hour from now.
						'u' => $now + self::HOLDS + wp_rand( 0, 600 ),
						'i' => self::found( $post, $ask['field'] ),
					);

					$kept[ $post->ID ] = $last;
				}

				if ( null === $last ) {
					$short = true;
					continue;
				}

				if ( is_array( $last['i'] ) ) {
					$items[] = $last['i'];
				}

				if ( count( $items ) >= $most ) {
					break 2;
				}
			}

			if ( count( $posts ) < $batch ) {
				break;
			}
		}

		/*
		 * Kept only when it was seen on a page of the site. Plugins that close
		 * content close it there: asked from the editor or from a scheduled
		 * event, some of them are not even listening.
		 */
		if ( $kept !== $known && self::is_a_page() ) {
			$kept = array_filter( $kept, static fn( array $one ): bool => $one['u'] > $now - self::AT_MOST );
			set_transient( $key, array_slice( $kept, -2 * self::LOOKED, null, true ), 2 * DAY_IN_SECONDS );
		}

		// The next visit looks at the rest; this one is not to be kept.
		if ( $short ) {
			Access::do_not_cache();
		}

		return $items;
	}

	private static function is_a_page(): bool {
		return ! is_admin() && ! wp_doing_cron() && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * @param array{postType: string, terms: array<int, int>, order: string} $ask
	 * @return array<int, WP_Post>
	 */
	private static function query( array $ask, int $batch, int $page ): array {
		$orders = array(
			'new'   => array( 'date' => 'DESC', 'ID' => 'DESC' ),
			'old'   => array( 'date' => 'ASC', 'ID' => 'ASC' ),
			'title' => array( 'title' => 'ASC', 'ID' => 'ASC' ),
			'menu'  => array( 'menu_order' => 'ASC', 'date' => 'ASC', 'ID' => 'ASC' ),
		);
		$query  = array(
			'post_type'              => $ask['postType'],
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => $batch,
			'paged'                  => $page,
			'orderby'                => $orders[ $ask['order'] ] ?? $orders['new'],
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		);
		$terms  = array();

		// In any of the terms chosen, whichever taxonomy each one is of.
		foreach ( $ask['terms'] as $id ) {
			$term = get_term( $id );

			if ( $term instanceof WP_Term ) {
				$terms[ $term->taxonomy ][] = $id;
			}
		}

		// Chosen and gone: nothing, rather than everything.
		if ( array() !== $ask['terms'] && array() === $terms ) {
			return array();
		}

		foreach ( $terms as $taxonomy => $ids ) {
			$query['tax_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery -- what was asked for.
				'taxonomy' => $taxonomy,
				'terms'    => $ids,
			);
		}

		if ( count( $terms ) > 1 ) {
			$query['tax_query']['relation'] = 'OR';
		}

		$found = new WP_Query( $query );

		return array_values( array_filter( $found->posts, static fn( $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * What a post puts in the list, or null when it has nothing for everybody.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function found( WP_Post $post, string $field ): ?array {
		$file = '' === $field ? null : DynamicSource::read( $field, $post->ID );
		$feed = '' === $field ? self::enclosures( $post ) : array();

		// Nothing in it that plays, by any of the names it has.
		if ( null === $file && array() === $feed && ( '' !== $field || ! self::might( $post ) ) ) {
			return null;
		}

		$reader = get_current_user_id();

		wp_set_current_user( 0 );

		try {
			if ( self::is_closed( $post ) ) {
				return null;
			}

			[ 'html' => $html, 'players' => $players ] = Sighting::players( $post );

			if ( null !== $file ) {
				return self::shows( $post, $html ) ? self::item( $post, $file ) : null;
			}

			foreach ( $players as $atts ) {
				$atts = PlayerRenderer::resolve( $atts, $post->ID );

				if ( ! $atts['station'] && ( '' !== $atts['src'] || $atts['attachmentId'] > 0 ) && Access::ANYONE === (string) $atts['accessRule'] && Access::allows( $atts, $post->ID ) ) {
					return self::item( $post, $atts );
				}
			}

			foreach ( $feed as $src ) {
				if ( str_contains( $html, wp_basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) ) || self::shows( $post, $html ) ) {
					return self::item( $post, array( 'src' => $src ) );
				}
			}
		} finally {
			wp_set_current_user( $reader );
		}

		return null;
	}

	/** Whether it is worth drawing it to look. */
	private static function might( WP_Post $post ): bool {
		return 1 === preg_match( self::HINTS, $post->post_content ) || 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true );
	}

	/**
	 * Whether a membership plugin says this post is not for everybody.
	 *
	 * Asked for by name because some of them do not close the content: they
	 * send the visitor to another page, before there is any content to look
	 * at. Asked as the visitor who has not signed in.
	 */
	private static function is_closed( WP_Post $post ): bool {
		global $pms_is_post_restricted_arr;

		$id    = $post->ID;
		$asked = $pms_is_post_restricted_arr;

		$closed = ( function_exists( 'members_can_user_view_post' ) && ! members_can_user_view_post( 0, $id ) )
			|| ( function_exists( 'pmpro_has_membership_access' ) && ! pmpro_has_membership_access( $id, 0 ) )
			|| ( function_exists( 'rcp_user_can_access' ) && ! rcp_user_can_access( 0, $id ) )
			|| ( function_exists( 'wc_memberships_is_post_content_restricted' ) && wc_memberships_is_post_content_restricted( $id ) )
			|| ( function_exists( 'sfwd_lms_has_access' ) && ! sfwd_lms_has_access( $id, 0 ) )
			|| ( function_exists( 'pms_is_post_restricted' ) && pms_is_post_restricted( $id ) )
			|| ( class_exists( 'MeprRule' ) && method_exists( 'MeprRule', 'is_locked' ) && \MeprRule::is_locked( $post ) )
			|| ( function_exists( 'UM' ) && method_exists( UM(), 'access' ) && method_exists( UM()->access(), 'is_restricted' ) && UM()->access()->is_restricted( $id, false, true ) );

		// Not remembered as the answer for whoever is reading the page.
		$pms_is_post_restricted_arr = $asked; // phpcs:ignore WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals -- theirs, put back.

		/**
		 * Whether a post may put its player in a list anybody sees.
		 *
		 * @param bool    $open Whether it is for everybody, as far as is known.
		 * @param WP_Post $post The post.
		 */
		return ! apply_filters( 'imagina_player_list_post', ! $closed, $post );
	}

	/**
	 * Whether what is drawn is the post, and not a note about joining.
	 *
	 * For a file that is not in the content itself, so that seeing the
	 * content does not say it: looks for the end of what was written, since a
	 * closed post may still show how it begins.
	 */
	private static function shows( WP_Post $post, string $html ): bool {
		$plain   = static fn( string $text ): string => (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', html_entity_decode( wp_strip_all_tags( strip_shortcodes( $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$written = $plain( $post->post_content );
		$drawn   = $plain( $html );

		return '' === $written ? '' === $drawn : str_contains( $drawn, mb_substr( $written, -60 ) );
	}

	/**
	 * The files a podcast plugin puts in the site's own feed with this post.
	 *
	 * Not the ones WordPress noted down itself from the content, for every
	 * post there is: if the content shows them, they are found there.
	 *
	 * @return array<int, string>
	 */
	private static function enclosures( WP_Post $post ): array {
		$found = array();

		foreach ( (array) get_post_meta( $post->ID, 'enclosure' ) as $line ) {
			$parts = array_map( 'trim', explode( "\n", is_string( $line ) ? $line : '' ) );
			$type  = $parts[2] ?? (string) wp_check_filetype( (string) wp_parse_url( $parts[0], PHP_URL_PATH ) )['type'];

			if ( '' !== $parts[0] && 1 === preg_match( '#^(?:audio|video)/#', $type ) && ! str_contains( $post->post_content, $parts[0] ) ) {
				/** This filter is documented in wp-includes/feed.php */
				$tag = (string) apply_filters( 'rss_enclosure', '<enclosure url="' . esc_url( $parts[0] ) . '" length="0" type="' . esc_attr( $type ) . '" />' . "\n" );

				if ( '' !== trim( $tag ) ) {
					$found[] = $parts[0];
				}
			}
		}

		return $found;
	}

	/**
	 * @param array<string, mixed> $atts What plays.
	 * @return array<string, mixed>|null
	 */
	private static function item( WP_Post $post, array $atts ): ?array {
		$id  = (int) ( $atts['attachmentId'] ?? 0 );
		$src = Attributes::sanitize_media_url( (string) ( $atts['src'] ?? '' ) );
		$id  = $id > 0 ? $id : ProtectedMedia::id_from_address( $src );

		if ( 0 === $id && '' === $src ) {
			return null;
		}

		$cover = (string) ( $atts['thumbnail'] ?? '' );
		$cover = '' !== $cover ? $cover : (string) get_the_post_thumbnail_url( $post, 'medium' );
		$still = (string) ( $atts['poster'] ?? '' );
		$still = '' !== $still ? $still : (string) get_the_post_thumbnail_url( $post, 'large' );

		return array(
			'id'        => $id,
			// A library file's address is asked for when it is drawn: a
			// protected one is good for minutes, and this is kept.
			'src'       => $id > 0 ? '' : $src,
			'title'     => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'artist'    => (string) ( $atts['artist'] ?? '' ),
			'thumbnail' => $cover,
			'poster'    => $still,
			'duration'  => 0.0,
			'tracks'    => (array) ( $atts['tracks'] ?? array() ),
			'chapters'  => (array) ( $atts['chapters'] ?? array() ),
			'kind'      => Automatic::kind( $id, $src ),
		);
	}

	/**
	 * What WordPress's own player, a theme's or a video's frame plays, in a
	 * piece of page, as our own player would be told of it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function strangers( string $html ): array {
		preg_match_all( '#<(audio|video|source|iframe)\b[^>]*?\s(?:data-(?:lazy-)?src|src)=(["\'])(.*?)\2#is', $html, $tags, PREG_SET_ORDER );

		$found = array();

		foreach ( $tags as $tag ) {
			$src      = html_entity_decode( $tag[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$src      = str_starts_with( $src, '//' ) ? 'https:' . $src : $src;
			$provider = Provider::detect( $src );

			if ( $provider->exists() ) {
				$src = $provider->watch_url();
			} elseif ( 'iframe' === strtolower( $tag[1] ) || 1 !== preg_match( '#^https?://#i', $src ) ) {
				continue;
			}

			// WordPress adds it to its own, to tell its players apart.
			$found[] = array( 'src' => remove_query_arg( '_', $src ) );
		}

		return $found;
	}
}
