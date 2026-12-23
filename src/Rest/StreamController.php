<?php
/**
 * Hands the player a fresh streaming URL.
 *
 * Signed URLs expire, and a full-page cache will happily serve the same HTML
 * long after the URL inside it has. Rather than shortening the cache or
 * lengthening the token, the player asks for a new URL when playback fails and
 * retries once.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Protection\Vault;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StreamController {

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/stream-url',
			array(
				'methods'  => WP_REST_Server::READABLE,
				// The URL is not the authorisation: every check runs again when the
				// stream itself is requested.
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'get_url' ),
				'args'                => array(
					'id'    => array(
						'type'     => 'integer',
						'required' => true,
					),
					// The link that expired: the proof this visitor was shown
					// the player. See `ProtectedMedia::renew()`.
					'token' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	public function get_url( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$attachment_id = (int) $request->get_param( 'id' );
		$token         = (string) $request->get_param( 'token' );

		/*
		 * One answer for every refusal. "No such file", "not protected" and
		 * "not yours" used to be three different answers — a way to learn,
		 * one number at a time, which attachments exist and which are kept
		 * in the vault.
		 */
		$refused = new WP_Error(
			'imagina_player_unavailable',
			__( 'That file is not available.', 'imagina-player' ),
			array( 'status' => 404 )
		);

		// Asked from another site's page: WordPress would answer it with the
		// caller's own cookies, and the fresh link would be handed to them.
		if ( ! self::same_site( (string) $request->get_header( 'origin' ) ) ) {
			return $refused;
		}

		if ( ! self::within_limit() ) {
			return new WP_Error(
				'imagina_player_too_many',
				__( 'Too many attempts. Try again in a few minutes.', 'imagina-player' ),
				array( 'status' => 429 )
			);
		}

		self::recognise();

		$url = $attachment_id > 0 && Vault::is_protected( $attachment_id )
			? ProtectedMedia::renew( $attachment_id, $token )
			: '';

		if ( '' === $url ) {
			return $refused;
		}

		$response = new WP_REST_Response( array( 'url' => $url ), 200 );

		// A cached copy of this response would defeat the point of asking.
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Vary', 'Cookie, Origin' );

		return $response;
	}

	/**
	 * Who is asking, from their sign-in cookie, when the request does not say.
	 *
	 * WordPress takes a REST request for a stranger's unless it carries a
	 * nonce, and a nonce lasts a day: a member who left the page open longer
	 * was told the file was not theirs. This answers with what the page
	 * itself would show them, only to this site's own pages, and changes
	 * nothing — which is what the nonce is there to guard.
	 */
	private static function recognise(): void {
		if ( get_current_user_id() > 0 || ! function_exists( 'wp_validate_auth_cookie' ) ) {
			return;
		}

		$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );

		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Whether a request came from this site's own pages.
	 *
	 * A request with no `Origin` is a same-site navigation or a server; one
	 * whose `Origin` names this site's host is ours.
	 */
	private static function same_site( string $origin ): bool {
		if ( '' === $origin ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );

		return strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) === $host;
	}

	/**
	 * A ceiling per network: a player asks once per expired link, so dozens
	 * of asks a minute from one place are not a player.
	 */
	private static function within_limit(): bool {
		$network = ProtectedMedia::client_fingerprint();

		if ( '' === $network ) {
			return true;
		}

		$key   = 'imgp_stream_net_' . md5( $network );
		$count = (int) get_transient( $key );

		if ( $count >= (int) apply_filters( 'imagina_player_stream_refresh_limit', 120 ) ) {
			return false;
		}

		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		return true;
	}
}
