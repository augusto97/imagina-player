<?php
/**
 * Where a player asks what its station is playing.
 *
 * Public, as the station is. The address asked about is signed by the page it
 * came in, so this cannot be sent to look anywhere else, and however many ask,
 * the station is listened to a few times a minute.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Radio\Station;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StationController {

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/station',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'song' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'station' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function song( WP_REST_Request $request ) {
		$src = Station::address( (string) $request->get_param( 'station' ) );

		if ( '' === $src ) {
			return new WP_Error( 'imagina_player_station', __( 'That station is not on this site.', 'imagina-player' ), array( 'status' => 403 ) );
		}

		$response = new WP_REST_Response( Station::song( $src ) );

		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
