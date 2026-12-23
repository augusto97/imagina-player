<?php
/**
 * Says when there is a newer version, so the site can offer it.
 *
 * This plugin is not in the WordPress directory. Every version was uploaded
 * by hand, on every site, and a site nobody went to stayed where it was —
 * with whatever had been fixed since. WordPress has a way for a plugin to say
 * where its versions are (`Update URI`, 5.8); from there on it is an update
 * like any other: the notice, the button, and by itself where the owner has
 * switched that on.
 *
 * What is asked for is one small public file. The request says nothing about
 * the site: WordPress signs its own with the site's address, and these are
 * not.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Updates {

	/** Where versions are published, and the only place one is taken from. */
	private const HOME = 'https://raw.githubusercontent.com/augusto97/imagina-player/';

	private const CACHE = 'imgp_update';

	public function hooks(): void {
		// The name comes from the host in the plugin's `Update URI` header.
		add_filter( 'update_plugins_github.com', array( $this, 'offer' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
	}

	/**
	 * What WordPress asks of each plugin that says where it comes from. It
	 * compares the versions itself.
	 *
	 * @param mixed                $update Whatever another plugin answered.
	 * @param array<string, mixed> $plugin The plugin's header.
	 * @param string               $file   Its file, relative to the plugins folder.
	 * @return mixed
	 */
	public function offer( $update, $plugin, $file ) {
		if ( plugin_basename( \ImaginaPlayer\FILE ) !== $file ) {
			return $update;
		}

		$latest = self::latest();

		if ( null === $latest ) {
			return $update;
		}

		return array(
			'id'           => (string) ( $plugin['UpdateURI'] ?? '' ),
			'slug'         => \ImaginaPlayer\SLUG,
			'version'      => $latest['version'],
			'url'          => 'https://github.com/augusto97/imagina-player',
			'package'      => $latest['package'],
			'tested'       => $latest['tested'],
			'requires_php' => $latest['requires_php'],
		);
	}

	/**
	 * The window behind "View details".
	 *
	 * @param mixed  $result False until somebody answers.
	 * @param string $action What is being asked.
	 * @param object $args   About which plugin.
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || \ImaginaPlayer\SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$latest = self::latest();

		if ( null === $latest ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Imagina Player',
			'slug'          => \ImaginaPlayer\SLUG,
			'version'       => $latest['version'],
			'author'        => 'Imagina',
			'homepage'      => 'https://github.com/augusto97/imagina-player',
			'requires'      => $latest['requires'],
			'tested'        => $latest['tested'],
			'requires_php'  => $latest['requires_php'],
			'last_updated'  => $latest['date'],
			'download_link' => $latest['package'],
			'sections'      => array(
				'changelog' => wp_kses_post( $latest['changelog'] ),
			),
		);
	}

	/**
	 * The latest version there is, or null when that cannot be told.
	 *
	 * @return array{version: string, package: string, requires: string, requires_php: string, tested: string, date: string, changelog: string}|null
	 */
	private static function latest(): ?array {
		/**
		 * Where to ask for the latest version. An empty string never asks, for
		 * a site whose plugins arrive some other way.
		 *
		 * @param string $url Address of the file.
		 */
		$url = (string) apply_filters( 'imagina_player_update_url', self::HOME . 'release/update.json' );

		if ( '' === $url ) {
			return null;
		}

		$known = get_site_transient( self::CACHE );

		if ( ! is_array( $known ) ) {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'    => 5,
					'user-agent' => 'Imagina Player',
				)
			);

			$known = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
				? array()
				: (array) json_decode( (string) wp_remote_retrieve_body( $response ), true );

			// WordPress asks twice a day, and again on every look at the
			// updates screen. A failure is remembered too, for less.
			set_site_transient( self::CACHE, $known, array() === $known ? 10 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		}

		$version = $known['version'] ?? '';
		$package = $known['package'] ?? '';

		/*
		 * This is a file that ends up running on the site: it comes from where
		 * versions are published or it is not offered, whatever the answer
		 * says.
		 */
		if ( ! is_string( $version ) || ! preg_match( '/^\d+\.\d+\.\d+$/', $version )
			|| ! is_string( $package ) || ! preg_match( '#^' . preg_quote( self::HOME, '#' ) . '[a-f0-9]{40}/imagina-player-' . preg_quote( $version, '#' ) . '\.zip$#', $package ) ) {
			return null;
		}

		$text = static fn( string $key ): string => is_string( $known[ $key ] ?? null ) ? $known[ $key ] : '';

		return array(
			'version'      => $version,
			'package'      => $package,
			'requires'     => $text( 'requires' ),
			'requires_php' => $text( 'requires_php' ),
			'tested'       => $text( 'tested' ),
			'date'         => $text( 'date' ),
			'changelog'    => $text( 'changelog' ),
		);
	}
}
