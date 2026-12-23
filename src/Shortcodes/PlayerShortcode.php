<?php
/**
 * `[imagina_player]` — for page builders and themes that cannot use blocks.
 *
 * Shortcode attributes use snake_case; the block uses camelCase. Both map onto
 * the same schema so neither is the "real" API.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Shortcodes;

use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Render\PlayerRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PlayerShortcode {

	public const TAG = 'imagina_player';

	/**
	 * Alternative spellings accepted for the `src` attribute.
	 */
	private const SRC_ALIASES = array( 'source', 'mp3', 'url' );

	/** `field="video_url"` reads more naturally than `source_field`. */
	private const FIELD_ALIAS = 'field';

	/** `class="…"` is what every other shortcode takes; `class_name` nobody guesses. */
	private const CLASS_ALIAS = 'class';

	/** `id="12"`, the file's number in the library, as every other one says it. */
	private const ID_ALIAS = 'id';

	/** `sample="30"`, the seconds anybody may play of a player with a rule. */
	private const SAMPLE_ALIAS = 'sample';

	/** The files of subtitles, which are `tracks` only to a browser. */
	private const SUBTITLES_ALIAS = 'subtitles';

	public function hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function render( $atts = array() ): string {
		$renderer = new PlayerRenderer();

		return $renderer->render( self::attributes( is_array( $atts ) ? $atts : array() ) );
	}

	/**
	 * What a shortcode's attributes are as a block's: `show_volume` is
	 * `showVolume`, `mp3` is `src`. Also read by whatever needs a player a
	 * post carries — the card a shared clip shows — without drawing it.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return array<string, mixed>
	 */
	public static function attributes( array $atts ): array {

		$defaults = array();

		foreach ( array_keys( Attributes::schema() ) as $name ) {
			$defaults[ self::to_snake( $name ) ] = null;
		}

		foreach ( self::SRC_ALIASES as $alias ) {
			$defaults[ $alias ] = null;
		}

		$defaults[ self::FIELD_ALIAS ] = null;
		$defaults[ self::CLASS_ALIAS ] = null;

		$defaults[ self::ID_ALIAS ]     = null;
		$defaults[ self::SAMPLE_ALIAS ] = null;

		$defaults[ self::SUBTITLES_ALIAS ] = null;

		$atts = shortcode_atts( $defaults, array_change_key_case( $atts, CASE_LOWER ), self::TAG );

		$mapped = array();

		foreach ( Attributes::schema() as $name => $definition ) {
			$value = $atts[ self::to_snake( $name ) ] ?? null;

			if ( null !== $value ) {
				$mapped[ $name ] = $value;
			}
		}

		// `src` is the documented name, but `source` and `mp3` read naturally in a
		// shortcode and cost nothing to accept.
		foreach ( self::SRC_ALIASES as $alias ) {
			if ( empty( $mapped['src'] ) && ! empty( $atts[ $alias ] ) ) {
				$mapped['src'] = $atts[ $alias ];
			}
		}

		// Lists, which a shortcode writes as text.
		$mapped['tracks'] = Attributes::tracks_from_text( (string) ( $atts[ self::SUBTITLES_ALIAS ] ?? '' ) );

		if ( isset( $mapped['chapters'] ) ) {
			$mapped['chapters'] = Attributes::chapters_from_text( (string) $mapped['chapters'] );
		}

		if ( empty( $mapped['sourceField'] ) && ! empty( $atts[ self::FIELD_ALIAS ] ) ) {
			$mapped['sourceField'] = $atts[ self::FIELD_ALIAS ];
		}

		if ( empty( $mapped['attachmentId'] ) && ! empty( $atts[ self::ID_ALIAS ] ) ) {
			$mapped['attachmentId'] = $atts[ self::ID_ALIAS ];
		}

		if ( empty( $mapped['sampleSeconds'] ) && ! empty( $atts[ self::SAMPLE_ALIAS ] ) ) {
			$mapped['sampleSeconds'] = $atts[ self::SAMPLE_ALIAS ];
		}

		if ( empty( $mapped['className'] ) && ! empty( $atts[ self::CLASS_ALIAS ] ) ) {
			$mapped['className'] = $atts[ self::CLASS_ALIAS ];
		}

		return $mapped;
	}

	/**
	 * `showVolume` => `show_volume`.
	 */
	private static function to_snake( string $value ): string {
		return strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $value ) );
	}
}
