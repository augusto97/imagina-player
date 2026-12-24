<?php
/**
 * HTML5 Audio Player's widget, once that plugin is off. Elementor makes each widget from
 * the name of its class alone, so each has one.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Integrations\Elementor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Html5AudioPlayerStandIn extends StandIn {

	protected const SOURCE = 'html5-audio-player';
}
