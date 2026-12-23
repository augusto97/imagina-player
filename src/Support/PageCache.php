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

	/** One page's functions, called with its number. */
	private const PAGE_FUNCTIONS = array(
		'rocket_clean_post',           // WP Rocket.
		'wpsc_delete_post_cache',      // WP Super Cache.
		'w3tc_flush_post',             // W3 Total Cache.
		'wpfc_clear_post_cache_by_id', // WP Fastest Cache.
	);

	private const PAGE_ACTIONS = array(
		'litespeed_purge_post',                   // LiteSpeed Cache.
		'cache_enabler_clear_page_cache_by_post', // Cache Enabler.
		'wphb_clear_page_cache',                  // Hummingbird.
	);

	/**
	 * Let go of one page, because something it shows has changed elsewhere.
	 *
	 * @param int $post_id The page.
	 */
	public static function forget( int $post_id ): void {
		$url = (string) get_permalink( $post_id );

		if ( '' === $url ) {
			return;
		}

		foreach ( self::PAGE_FUNCTIONS as $clear ) {
			if ( function_exists( $clear ) ) {
				$clear( $post_id );
			}
		}

		// SiteGround asks for the address instead.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
		}

		foreach ( self::PAGE_ACTIONS as $action ) {
			do_action( $action, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- theirs, not ours.
		}

		// Breeze has no way to let go of only one.
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- theirs, not ours.
		}

		/** Fires when one page kept in a cache should be let go, for a cache not listed above. */
		do_action( 'imagina_player_forget_page', $post_id, $url );
	}
}
