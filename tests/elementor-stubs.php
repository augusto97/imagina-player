<?php
/**
 * Just enough of Elementor for the widgets to be built and asked questions.
 *
 * Elementor's `Widget_Base` is a large class with a manager behind it; the
 * widgets here use a handful of its methods — registering controls, reading
 * settings, rendering — and this stands in for those. It records every
 * control registered, so a test can read the panel a widget would show.
 */

namespace Elementor;

class Controls_Manager {
	const TEXT     = 'text';
	const NUMBER   = 'number';
	const TEXTAREA = 'textarea';
	const SELECT   = 'select';
	const SELECT2  = 'select2';
	const SWITCHER = 'switcher';
	const HEADING  = 'heading';
	const COLOR    = 'color';
	const MEDIA    = 'media';
	const URL      = 'url';
	const REPEATER = 'repeater';
	const HIDDEN   = 'hidden';
}

class Repeater {
	/** @var array<string, array<string, mixed>> */
	public array $controls = array();

	public function add_control( string $id, array $args ): void {
		$this->controls[ $id ] = $args;
	}

	public function get_controls(): array {
		return $this->controls;
	}
}

abstract class Widget_Base {
	/** @var array<string, array<string, mixed>> */
	public array $controls = array();

	/** @var array<string, mixed> */
	public array $settings = array();

	private string $section = '';

	abstract public function get_name();

	public function start_controls_section( string $id, array $args = array() ): void {
		$this->section         = $id;
		$this->controls[ $id ] = $args + array( 'type' => 'section' );
	}

	public function end_controls_section(): void {
		$this->section = '';
	}

	/** As Elementor's: a control takes its section's condition with it. */
	public function add_control( string $id, array $args ): void {
		$section = $this->controls[ $this->section ]['condition'] ?? array();

		if ( '' !== $this->section && array() !== $section ) {
			$args['condition'] = ( $args['condition'] ?? array() ) + $section;
		}

		$this->controls[ $id ] = $args + array( 'section' => $this->section );
	}

	public function get_controls(): array {
		$this->controls = array();
		$this->register_controls();

		return $this->controls;
	}

	protected function register_controls(): void {}

	/**
	 * As Elementor's: a setting whose control's condition is not met is null,
	 * whatever was saved for it. Conditions are `key => value` and
	 * `key! => value`, the two this plugin uses.
	 */
	public function get_settings_for_display() {
		if ( array() === $this->controls ) {
			$this->get_controls();
		}

		$out = $this->settings;

		foreach ( $this->settings as $key => $value ) {
			foreach ( (array) ( $this->controls[ $key ]['condition'] ?? array() ) as $field => $wanted ) {
				$negated = '!' === substr( (string) $field, -1 );
				$field   = rtrim( (string) $field, '!' );
				$actual  = $this->settings[ $field ] ?? ( $this->controls[ $field ]['default'] ?? '' );
				$met     = is_array( $wanted ) ? in_array( $actual, $wanted, true ) : $actual === $wanted;

				if ( $met === $negated ) {
					$out[ $key ] = null;
				}
			}
		}

		return $out;
	}

	/** Every saved setting, hidden or not, or one of them. */
	public function get_settings( $key = null ) {
		return null === $key ? $this->settings : ( $this->settings[ $key ] ?? null );
	}

	/** What was saved, as it was saved. */
	public function get_data( $key = null ) {
		return 'settings' === $key ? $this->settings : array( 'settings' => $this->settings );
	}

	/** Elementor's own id for the element, fixed when it is added to a page. */
	public function get_id() {
		return '3f9a2c1';
	}

	public function get_categories() {
		return array();
	}

	public function get_script_depends() {
		return array();
	}

	public function get_style_depends() {
		return array();
	}

	/** Elementor calls render() inside output buffering; this returns it. */
	public function render_to_string( array $settings ): string {
		$this->settings = $settings;
		ob_start();
		$this->render();

		return (string) ob_get_clean();
	}

	protected function render(): void {}
}

/** The managers the integration registers into. */
class Widgets_Manager {
	/** @var array<string, Widget_Base> */
	public array $registered = array();

	public function register( Widget_Base $widget ): void {
		$this->registered[ (string) $widget->get_name() ] = $widget;
	}

	/** All of them, or one by its name, or null. */
	public function get_widget_types( $name = null ) {
		return null === $name ? $this->registered : ( $this->registered[ $name ] ?? null );
	}
}

class Elements_Manager {
	/** @var array<string, array<string, mixed>> */
	public array $categories = array();

	public function add_category( string $name, array $properties ): void {
		$this->categories[ $name ] = $properties;
	}
}
