<?php
/**
 * How many times something may happen in a while.
 *
 * In windows of a fixed length. Each of the counters this replaces was a
 * transient written again, for its whole length, on every hit — so it only
 * ran out after a silence as long as the window. A site busy enough to be
 * asked something every nine minutes never saw one, and its counters went up
 * for days until they reached the limit and stayed there: the form of a site
 * with a lot of sign-ups ended up closed.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RateLimit {

	private const GROUP = 'imagina-player';

	/**
	 * Count one more, and say whether it is still within the limit.
	 *
	 * @param string $what   What is counted: a short name, letters and underscores.
	 * @param string $who    By whom. Kept as a hash, never as it is.
	 * @param int    $limit  How many are allowed in each window.
	 * @param int    $window Its length, in seconds.
	 */
	public static function allows( string $what, string $who, int $limit, int $window = 600 ): bool {
		$key = 'imgp_' . $what . '_' . md5( $who . '|' . intdiv( time(), max( 1, $window ) ) );

		/*
		 * Counted by the cache itself where there is one: two requests at
		 * once are two, where reading, adding and writing back counts one.
		 */
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, $window );

			$count = wp_cache_incr( $key, 1, self::GROUP );

			// A cache that is down does not close the door.
			return false === $count || $count <= $limit;
		}

		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, $window );

		return true;
	}
}
