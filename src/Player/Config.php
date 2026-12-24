<?php
/**
 * Resolves a preset plus per-instance overrides into one effective config.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Player;

use ImaginaPlayer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Config {

	/**
	 * The factory colours, by the property each one paints.
	 *
	 * A player still wearing one of these is not printed with it: the
	 * stylesheet holds the same value and changes it when the page behind the
	 * player is dark, and a value written into the element's own style would
	 * win over that every time. That is how a fresh install's dark-grey play
	 * button and near-black title ended up invisible on every dark theme.
	 */
	public const FACTORY = array(
		'--imgp-accent'        => '#1f2937',
		'--imgp-wave'          => '#c9ced6',
		'--imgp-wave-progress' => '#1f2937',
		'--imgp-text'          => '#111827',
		'--imgp-meta'          => '#6b7280',
		'--imgp-control'       => '#374151',
	);

	/**
	 * Merge a preset with instance overrides.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 * @return array<string, mixed> Effective preset-shaped settings.
	 */
	public static function resolve( array $atts ): array {
		$preset   = Settings::preset( (string) ( $atts['preset'] ?? Settings::DEFAULT_PRESET ) );
		$defaults = Settings::preset_defaults();

		foreach ( Attributes::override_map() as $preset_key => $attribute ) {
			$override = $atts[ $attribute ] ?? Attributes::INHERIT;

			if ( Attributes::INHERIT === $override || null === $override ) {
				continue;
			}

			$default = $defaults[ $preset_key ] ?? '';

			$preset[ $preset_key ] = match ( true ) {
				is_bool( $default )  => 'yes' === $override,
				is_int( $default )   => (int) $override,
				is_float( $default ) => (float) $override,
				default              => (string) $override,
			};
		}

		$resolved = Settings::sanitize_preset( $preset );

		// Zero, written on this player: see `css_variables()`.
		$resolved['square'] = 0 === (int) $resolved['border_radius']
			&& ! in_array( $atts['borderRadius'] ?? null, array( null, Attributes::INHERIT ), true );

		/**
		 * Filter the effective player settings for one instance.
		 *
		 * @param array<string, mixed> $resolved Effective settings.
		 * @param array<string, mixed> $atts     Sanitised instance attributes.
		 */
		return apply_filters( 'imagina_player_resolved_config', $resolved, $atts );
	}

	/**
	 * CSS custom properties for one instance.
	 *
	 * Colours ride on custom properties rather than generated stylesheets so a
	 * page with fifty players still ships exactly one stylesheet.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 * @return array<string, string>
	 */
	public static function css_variables( array $config ): array {
		$vars = array(
			'--imgp-accent'         => (string) $config['accent'],
			// Anything printed *on* the accent — a button label, an action bar —
			// needs a foreground that survives the accent the site actually
			// chose. White is right on a deep magenta and close to unreadable on
			// a bright cyan, so it is worked out rather than assumed.
			'--imgp-on-accent'      => self::readable_on( (string) $config['accent'] ),
			'--imgp-wave'           => (string) $config['wave_color'],
			'--imgp-wave-progress'  => (string) $config['wave_progress'],
			'--imgp-text'           => (string) $config['text_color'],
			'--imgp-meta'           => (string) $config['meta_color'],
			// The small control icons and the volume rail beside them. A fixed
			// slate grey in the stylesheet until now, which is close to
			// invisible on a player placed on a dark section of a page.
			'--imgp-control'        => (string) $config['control_color'],
			'--imgp-wave-height'    => (int) $config['height'] . 'px',
			'--imgp-reflection'     => (string) (float) $config['wave_reflection'],
			'--imgp-bar-radius'     => $config['rounded_bars'] ? '999px' : '0',
			'--imgp-radius'         => (int) $config['border_radius'] . 'px',
		);

		/*
		 * No corners chosen is not the same as square ones: what has a shape of
		 * its own — a card, a notice, the transcript — keeps it. Zero is said
		 * only where a player asked for it, over whatever its preset has.
		 */
		if ( 0 === (int) $config['border_radius'] && empty( $config['square'] ) ) {
			unset( $vars['--imgp-radius'] );
		}

		if ( 'transparent' !== $config['background'] ) {
			$vars['--imgp-bg'] = (string) $config['background'];
		}

		$factory = static fn ( string $name ): bool => isset( $vars[ $name ] )
			&& strtolower( trim( $vars[ $name ] ) ) === self::FACTORY[ $name ];

		/*
		 * The played part of the waveform follows the accent only when both
		 * are the factory's: a site that chose a yellow accent and left the
		 * progress alone keeps the dark progress it has always had.
		 */
		$plain_accent = $factory( '--imgp-accent' );

		foreach ( array_keys( self::FACTORY ) as $name ) {
			if ( '--imgp-wave-progress' === $name && ! $plain_accent ) {
				continue;
			}

			if ( $factory( $name ) ) {
				unset( $vars[ $name ] );
			}
		}

		if ( $plain_accent ) {
			unset( $vars['--imgp-on-accent'] );
		} else {
			/*
			 * A call to action sits on a near-black panel, so its button takes
			 * the accent only when the accent stands out from black; a dark
			 * one swaps with its label, and the button is the light one with
			 * the brand colour for its words.
			 */
			$light                  = self::luminance( (string) $config['accent'] ) >= 0.1;
			$vars['--imgp-cta']    = $light ? 'var(--imgp-accent)' : 'var(--imgp-on-accent)';
			$vars['--imgp-on-cta'] = $light ? 'var(--imgp-on-accent)' : 'var(--imgp-accent)';
		}

		return $vars;
	}

	/**
	 * The colours a list or a timestamp outside the player shares with it.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 * @return array<string, string>
	 */
	public static function shared_variables( array $config ): array {
		return array_intersect_key(
			self::css_variables( $config ),
			array_flip( array( '--imgp-accent', '--imgp-on-accent', '--imgp-text', '--imgp-meta' ) )
		);
	}

	/**
	 * A foreground that reads against a given background.
	 *
	 * Relative luminance by the WCAG definition, with the threshold where the
	 * contrast of black and of white against the colour are equal. Anything the
	 * function cannot parse — a named colour, `rgb()`, a gradient — gets white,
	 * which is the safer half of the guess for the dark accents most players use.
	 *
	 * @param string $color A CSS colour, ideally `#rgb` or `#rrggbb`.
	 */
	public static function readable_on( string $color ): string {
		return self::luminance( $color ) > 0.179 ? '#111111' : '#ffffff';
	}

	/**
	 * Relative luminance, 0 for black to 1 for white, by the WCAG definition.
	 * Anything that is not `#rgb` or `#rrggbb` counts as black, so it is
	 * treated as the dark colour most players use.
	 *
	 * @param string $color A CSS colour.
	 */
	public static function luminance( string $color ): float {
		$hex = ltrim( trim( $color ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return 0.0;
		}

		$channels = array();

		foreach ( str_split( $hex, 2 ) as $pair ) {
			$value = hexdec( $pair ) / 255;

			$channels[] = $value <= 0.03928
				? $value / 12.92
				: pow( ( $value + 0.055 ) / 1.055, 2.4 );
		}

		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	/**
	 * Serialise CSS variables into a `style` attribute value.
	 *
	 * @param array<string, string> $vars Custom properties.
	 */
	public static function style_attribute( array $vars ): string {
		$parts = array();

		foreach ( $vars as $name => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$parts[] = $name . ':' . $value;
		}

		return implode( ';', $parts );
	}
}
