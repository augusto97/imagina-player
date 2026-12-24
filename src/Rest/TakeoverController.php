<?php
/**
 * Another plugin's players: what there is, whether they are played here, how
 * one looks, and one of them as a block for whoever is editing the page.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Takeover\Takeover;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TakeoverController {

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$can_manage = static fn(): bool => current_user_can( 'manage_options' );
		$source     = array(
			'type'     => 'string',
			'required' => true,
			'enum'     => array_keys( Takeover::sources() ),
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/takeover',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn(): WP_REST_Response => new WP_REST_Response( Takeover::report() ),
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $can_manage,
					'args'                => array(
						'source' => $source,
						'on'     => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/takeover/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => new WP_REST_Response(
					array(
						'html'  => Takeover::draw( Takeover::player( (string) $request->get_param( 'source' ), (int) $request->get_param( 'id' ) ) ),
						'peaks' => '',
					)
				),
				'permission_callback' => $can_manage,
				'args'                => array(
					'source' => $source,
					'id'     => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/takeover/convert',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => new WP_REST_Response( array( 'block' => Takeover::convert( (string) $request->get_param( 'content' ) ) ) ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'content' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	public function update( WP_REST_Request $request ): WP_REST_Response {
		$source = (string) $request->get_param( 'source' );

		if ( $request->get_param( 'on' ) ) {
			Takeover::take( $source );
		} else {
			Takeover::leave( $source );
		}

		return new WP_REST_Response( Takeover::report() );
	}
}
