<?php
/**
 * A feed's episodes, as a list's tracks.
 *
 * A podcast's feed is the same one every app reads, wherever it is hosted; a
 * YouTube channel and a YouTube playlist have one too. Read away from the
 * visitors: what was read last is what a page is drawn with, and when that is
 * old a scheduled event reads it again. Only the very first time does somebody
 * wait for it, and that is the author, in the editor.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Playlist;

use ImaginaPlayer\Media\Provider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Feed {

	/** The cron hook one is read again on. */
	public const READ_HOOK = 'imagina_player_read_feed';

	/** For how long what was read is new, and after a failure. */
	private const FRESH = HOUR_IN_SECONDS;

	private const AGAIN = 15 * MINUTE_IN_SECONDS;

	/** Nobody's schedule has run in this long: read it now. */
	private const STALE = DAY_IN_SECONDS;

	private const ITUNES = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

	/** Seconds its server has to answer. */
	private const PATIENCE = 6;

	/**
	 * @param string $order One of `Automatic::ORDERS`; `menu` is as the feed
	 *                      has them.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( string $url, string $order = 'new' ): array {
		$url = self::address( $url );

		if ( '' === $url ) {
			return array();
		}

		$known = self::known( $url, $order );

		if ( null === $known || $known['until'] < time() - self::STALE ) {
			$known = self::read( $url, $order );
		} elseif ( $known['until'] < time() ) {
			wp_schedule_single_event( time(), self::READ_HOOK, array( $url, $order ) );
		}

		return $known['items'];
	}

	/**
	 * What was read last, or null.
	 *
	 * @return array{items: array<int, array<string, mixed>>, until: int, why: string}|null
	 */
	private static function known( string $url, string $order ): ?array {
		$known = get_transient( self::key( $url, $order ) );

		return is_array( $known ) && is_array( $known['items'] ?? null ) ? $known : null;
	}

	/** Why there is nothing, for the author. Empty when there is. */
	public static function trouble( string $url, string $order = 'new' ): string {
		$url = self::address( $url );

		if ( '' === $url ) {
			return __( 'Paste the address of a podcast’s feed, or of a YouTube channel or playlist.', 'imagina-player' );
		}

		$known = self::known( $url, $order );

		return null !== $known && array() === $known['items']
			? ( '' === $known['why']
				? __( 'That feed was read, and it has nothing to play.', 'imagina-player' )
				/* translators: %s: what the server answered. */
				: sprintf( __( 'That address could not be read as a feed: %s', 'imagina-player' ), $known['why'] ) )
			: '';
	}

	/** Read it again even if what is known is new: the author is looking. */
	public static function refresh( string $url, string $order = 'new' ): void {
		$url   = self::address( $url );
		$known = '' === $url ? null : self::known( $url, $order );

		if ( '' !== $url && ( null === $known || array() === $known['items'] || $known['until'] - self::FRESH < time() - 5 * MINUTE_IN_SECONDS ) ) {
			self::read( $url, $order );
		}
	}

	/**
	 * On its schedule. What pages show changes only if this did.
	 *
	 * @param mixed $url   The feed's address.
	 * @param mixed $order In which order.
	 */
	public static function read_later( $url = '', $order = 'new' ): void {
		$url    = self::address( (string) $url );
		$order  = (string) $order;
		$before = '' === $url ? null : self::known( $url, $order );

		if ( '' === $url || ( null !== $before && $before['until'] > time() ) ) {
			return;
		}

		if ( ( $before['items'] ?? array() ) !== self::read( $url, $order )['items'] ) {
			Automatic::changed( self::name( $url ) );
		}
	}

	private static function key( string $url, string $order ): string {
		return 'imgp_feed_' . md5( \ImaginaPlayer\VERSION . '|' . $order . '|' . $url );
	}

	/** What a page with this feed is remembered by. */
	public static function name( string $url ): string {
		return 'feed:' . substr( md5( self::address( $url ) ), 0, 12 );
	}

	/**
	 * Where the feed is, for an address that is not it.
	 *
	 * What people have at hand is the channel's page. A playlist's and a
	 * channel's by its number say their feed; a channel by its name does not,
	 * and there the page itself is read, which names it.
	 */
	public static function address( string $url ): string {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );

		if ( ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || '' === $host ) {
			return '';
		}

		if ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com' ), true ) ) {
			parse_str( (string) ( $parts['query'] ?? '' ), $query );

			if ( is_string( $query['list'] ?? null ) && 1 === preg_match( '/^[\w-]{10,64}$/', $query['list'] ) ) {
				return 'https://www.youtube.com/feeds/videos.xml?playlist_id=' . $query['list'];
			}

			if ( 1 === preg_match( '#^/channel/(UC[\w-]{20,30})#', (string) ( $parts['path'] ?? '' ), $channel ) ) {
				return 'https://www.youtube.com/feeds/videos.xml?channel_id=' . $channel[1];
			}
		}

		return $url;
	}

	/**
	 * @return array{items: array<int, array<string, mixed>>, until: int, why: string}
	 */
	private static function read( string $url, string $order ): array {
		$key  = self::key( $url, $order );
		$last = self::known( $url, $order )['items'] ?? array();

		// Set before reading, so that two visitors do not both wait.
		set_transient( $key, array( 'items' => $last, 'until' => time() + MINUTE_IN_SECONDS, 'why' => '' ), MONTH_IN_SECONDS );

		if ( ! function_exists( 'fetch_feed' ) ) {
			require_once ABSPATH . WPINC . '/feed.php';
		}

		// WordPress keeps a feed for twelve hours; this has its own clock.
		$briefly = static fn(): int => MINUTE_IN_SECONDS;
		// And ten seconds of patience, which a visitor does not have.
		$hurry = static function ( $feed ): void {
			$feed->set_timeout( self::PATIENCE );
			// In the order it has them: the order asked for is ours to give.
			$feed->enable_order_by_date( false );
		};

		add_filter( 'wp_feed_cache_transient_lifetime', $briefly, 99 );
		add_action( 'wp_feed_options', $hurry, 99 );
		$feed = fetch_feed( $url );
		remove_action( 'wp_feed_options', $hurry, 99 );
		remove_filter( 'wp_feed_cache_transient_lifetime', $briefly, 99 );

		$why   = is_wp_error( $feed ) ? (string) $feed->get_error_message() : '';
		$items = is_wp_error( $feed ) ? array() : self::episodes( $feed, $order );
		$now   = array(
			// One that is off for a while keeps what it had.
			'items' => array() === $items && '' !== $why ? $last : $items,
			'until' => time() + ( array() === $items ? self::AGAIN : self::FRESH ),
			'why'   => $why,
		);

		set_transient( $key, $now, MONTH_IN_SECONDS );

		return $now;
	}

	/**
	 * @param object $feed A SimplePie feed.
	 * @return array<int, array<string, mixed>>
	 */
	private static function episodes( object $feed, string $order ): array {
		$show  = self::plain( $feed->get_title() );
		$cover = self::href( $feed->get_channel_tags( self::ITUNES, 'image' ) );
		$cover = '' !== $cover ? $cover : (string) $feed->get_image_url();
		$items = array();

		foreach ( self::in_order( (array) $feed->get_items(), $order ) as $entry ) {
			$item = self::episode( $entry );

			if ( null !== $item ) {
				$item['artist'] = $show;

				if ( '' === $item['thumbnail'] ) {
					$item['thumbnail'] = esc_url_raw( $cover, array( 'http', 'https' ) );
				}

				$items[] = $item;
			}

			// Twice as many, for those that turn out to be of another kind.
			if ( count( $items ) >= 2 * Automatic::MOST ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * All of it before choosing: the first episode of a podcast with three
	 * hundred is the last thing in its feed.
	 *
	 * @param array<int, object> $entries
	 * @return array<int, object>
	 */
	private static function in_order( array $entries, string $order ): array {
		if ( 'title' === $order ) {
			usort( $entries, static fn( object $a, object $b ): int => strnatcasecmp( self::plain( $a->get_title() ), self::plain( $b->get_title() ) ) );
		} elseif ( 'menu' !== $order ) {
			$way = 'old' === $order ? 1 : -1;

			usort( $entries, static fn( object $a, object $b ): int => $way * ( (int) $a->get_date( 'U' ) <=> (int) $b->get_date( 'U' ) ) );
		}

		return $entries;
	}

	/**
	 * @param object $entry One of its items.
	 * @return array<string, mixed>|null
	 */
	private static function episode( object $entry ): ?array {
		$page     = Provider::detect( html_entity_decode( (string) $entry->get_permalink(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$src      = '';
		$cover    = self::href( $entry->get_item_tags( self::ITUNES, 'image' ) );
		$duration = 0.0;

		foreach ( (array) $entry->get_enclosures() as $file ) {
			if ( ! is_object( $file ) ) {
				continue;
			}

			$link = html_entity_decode( (string) $file->get_link(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$type = strtolower( (string) $file->get_type() );

			$cover    = '' !== $cover ? $cover : (string) $file->get_thumbnail();
			$duration = $duration > 0 ? $duration : (float) $file->get_duration();

			if ( '' === $src && ( 1 === preg_match( '#^(?:audio|video)/#', $type ) || 1 === preg_match( '/\.(?:mp3|m4a|ogg|oga|opus|wav|aac|mp4|m4v|webm)(?:[?#]|$)/i', $link ) ) ) {
				$src = $link;
			}
		}

		// A video of a channel's has no file, and its page is what plays.
		$src = '' === $src ? $page->watch_url() : esc_url_raw( $src, array( 'http', 'https' ) );

		return '' === $src ? null : array(
			'id'        => 0,
			'src'       => $src,
			'title'     => self::plain( $entry->get_title() ),
			'artist'    => '',
			'thumbnail' => esc_url_raw( html_entity_decode( $cover, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array( 'http', 'https' ) ),
			'duration'  => $duration,
			'kind'      => Automatic::kind( 0, $src ),
		);
	}

	/**
	 * `<itunes:image href="…">`, which is not where an address usually is.
	 *
	 * @param mixed $tags
	 */
	private static function href( $tags ): string {
		return is_array( $tags ) ? (string) ( $tags[0]['attribs']['']['href'] ?? '' ) : '';
	}

	/** @param mixed $text */
	private static function plain( $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
