<?php
/**
 * Asks whatever keeps copies of this site's pages to let them go.
 *
 * Every page cache has its own way of being asked. These are the ones a site
 * running this plugin is likely to have, each called only when it is there.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PageCache {

	/** Functions that empty a cache, by the plugin that brings them. */
	private const FUNCTIONS = array(
		'rocket_clean_domain',       // WP Rocket.
		'wp_cache_clear_cache',      // WP Super Cache.
		'w3tc_flush_posts',          // W3 Total Cache.
		'wpfc_clear_all_cache',      // WP Fastest Cache.
		'sg_cachepress_purge_cache', // SiteGround Speed Optimizer.
	);

	/** And actions, for the ones that listen instead. */
	private const ACTIONS = array(
		'litespeed_purge_all',              // LiteSpeed Cache.
		'cache_enabler_clear_complete_cache', // Cache Enabler.
		'breeze_clear_all_cache',           // Breeze.
		'wphb_clear_page_cache',            // Hummingbird.
	);

	public static function clear(): void {
		foreach ( self::FUNCTIONS as $clear ) {
			if ( function_exists( $clear ) ) {
				$clear();
			}
		}

		foreach ( self::ACTIONS as $action ) {
			do_action( $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- theirs, not ours.
		}

		/** Fires when pages kept in a cache should be let go, for one not listed above. */
		do_action( 'imagina_player_clear_page_cache' );
	}
}
