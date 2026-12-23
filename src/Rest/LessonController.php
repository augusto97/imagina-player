<?php
/**
 * A student has watched the lesson.
 *
 * Only for whoever is signed in, and only for a page that has a player asked
 * to do it: the claim it sends back is signed by that page.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Integrations\Lessons;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LessonController {

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/lesson',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => new WP_REST_Response( Lessons::complete( (string) $request->get_param( 'claim' ) ) ),
				'permission_callback' => static fn(): bool => is_user_logged_in(),
				'args'                => array(
					'claim' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}
}
