<?php
/**
 * Radio Player's widget, once that plugin is off. Elementor makes each widget from
 * the name of its class alone, so each has one.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Integrations\Elementor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RadioPlayerStandIn extends StandIn {

	protected const SOURCE = 'radio-player';
}
