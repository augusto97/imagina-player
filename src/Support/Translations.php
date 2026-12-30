<?php
/**
 * One Spanish for every country in Latin America.
 *
 * WordPress asks for a translation by country — `es_CO`, `es_MX`, `es_AR` —
 * and, when there is no file with that name, shows English. The plugin shipped
 * `es_ES` alone, so everywhere else in the Spanish-speaking world its panel,
 * its blocks and its buttons were in English inside a site in Spanish.
 *
 * A file per country would be the same file fourteen times. There is one,
 * under the code for Latin America (`es_419`), and it answers for any Spanish
 * that has no file of its own. A site with its own translation of the plugin
 * in `wp-content/languages/plugins` keeps it.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Translations {

	private const DOMAIN = 'imagina-player';

	public function hooks(): void {
		add_filter( 'load_textdomain_mofile', array( $this, 'catalogue' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( $this, 'script' ), 10, 3 );
	}

	/**
	 * What PHP reads.
	 *
	 * @param mixed $file   The .mo WordPress is about to open.
	 * @param mixed $domain Whose it is.
	 * @return mixed
	 */
	public function catalogue( $file, $domain ) {
		return self::DOMAIN === $domain && is_string( $file ) ? self::nearest( $file ) : $file;
	}

	/**
	 * What the editor and the panel read.
	 *
	 * WordPress looks in the plugin's folder before its own, so a translation
	 * the site keeps there is looked for here first.
	 *
	 * @param mixed $file   The .json, or false when there was none to try.
	 * @param mixed $handle The script it is for.
	 * @param mixed $domain Whose it is.
	 * @return mixed
	 */
	public function script( $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain || ! is_string( $file ) ) {
			return $file;
		}

		$own = WP_LANG_DIR . '/plugins/' . basename( $file );

		return ! is_readable( $file ) && is_readable( $own ) ? $own : self::nearest( $file );
	}

	/**
	 * The file for Latin America in place of one for a country that has none.
	 */
	private static function nearest( string $file ): string {
		if (
			! str_starts_with( wp_normalize_path( $file ), wp_normalize_path( \ImaginaPlayer\PATH . 'languages/' ) )
			|| ! preg_match( '/^(' . self::DOMAIN . '-)es(?:_[A-Za-z]+)?((?:-[a-f0-9]{32})?\.(?:mo|json))$/', basename( $file ), $m )
			|| is_readable( $file )
		) {
			return $file;
		}

		$near = dirname( $file ) . '/' . $m[1] . 'es_419' . $m[2];

		return is_readable( $near ) ? $near : $file;
	}
}
