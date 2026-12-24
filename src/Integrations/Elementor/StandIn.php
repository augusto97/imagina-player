<?php
/**
 * The widget another plugin left in an Elementor page.
 *
 * Elementor draws nothing for a widget it does not know, and says nothing
 * either. Known by the same name, with the settings it was saved with, this
 * is the player it was. It is not in the panel: to make a new one there are
 * this plugin's own.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use ImaginaPlayer\Assets;
use ImaginaPlayer\Takeover\Takeover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class StandIn extends Widget_Base {

	/** Whose it was, by the name of its folder. */
	protected const SOURCE = '';

	public function get_name(): string {
		return Takeover::sources()[ static::SOURCE ]->widget();
	}

	public function get_title(): string {
		return Takeover::sources()[ static::SOURCE ]->name();
	}

	public function get_icon(): string {
		return 'eicon-headphones';
	}

	public function show_in_panel(): bool {
		return false;
	}

	/** @return string[] */
	public function get_script_depends(): array {
		return array( Assets::FRONTEND_HANDLE );
	}

	/** @return string[] */
	public function get_style_depends(): array {
		return array( Assets::FRONTEND_HANDLE );
	}

	protected function register_controls(): void {
		$this->start_controls_section( 'about', array( 'label' => $this->get_title() ) );

		$this->add_control(
			'about_note',
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => esc_html(
					sprintf(
						/* translators: %s: the name of another plugin. */
						__( 'This player was made with %s and is played by Imagina Player, as it was saved. To change it, put an Imagina Player widget in its place.', 'imagina-player' ),
						$this->get_title()
					)
				),
				'content_classes' => 'elementor-descriptor',
			)
		);

		$this->end_controls_section();
	}

	protected function render(): void {
		// As they were saved: the controls they belonged to are gone.
		$settings = $this->get_data( 'settings' );
		$from     = Takeover::sources()[ static::SOURCE ];

		echo Takeover::draw( $from->from_widget( is_array( $settings ) ? $settings : array(), Takeover::saved( static::SOURCE ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- the renderer escapes everything it prints.
	}
}
