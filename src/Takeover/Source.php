<?php
/**
 * Another plugin whose players can go on playing here.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Takeover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Source {

	/** What it is called, as on the Plugins screen. */
	public function name(): string;

	/** Whether it is running now, and draws its own players. */
	public function active(): bool;

	/** @return array<int, string> Its shortcodes. */
	public function shortcodes(): array;

	/** @return array<int, string> Its blocks. */
	public function blocks(): array;

	/** @return array<int, string> Text that only a page using it has. */
	public function traces(): array;

	/**
	 * The players it has saved, by its own number for each.
	 *
	 * @return array<int, array<string, mixed>> Each as `block()` returns it, with a `title`.
	 */
	public function read(): array;

	/**
	 * One of its shortcodes, as a block of this plugin's.
	 *
	 * @param string                           $tag   The shortcode.
	 * @param array<string, mixed>             $atts  What was written in it.
	 * @param array<int, array<string, mixed>> $saved What was read from it.
	 * @return array<string, mixed>|null
	 */
	public function from_shortcode( string $tag, array $atts, array $saved ): ?array;

	/**
	 * One of its blocks, as a block of this plugin's, or null when it is not one.
	 *
	 * @param string                           $name  The block's name.
	 * @param array<string, mixed>             $atts  Its attributes.
	 * @param array<int, array<string, mixed>> $saved What was read from it.
	 * @return array<string, mixed>|null
	 */
	public function from_block( string $name, array $atts, array $saved ): ?array;

	/**
	 * One of its Elementor widgets, the same way.
	 *
	 * @param array<string, mixed>             $settings What was chosen in it.
	 * @param array<int, array<string, mixed>> $saved    What was read from it.
	 * @return array<string, mixed>|null
	 */
	public function from_widget( array $settings, array $saved ): ?array;

	/** What Elementor calls that widget. */
	public function widget(): string;
}
