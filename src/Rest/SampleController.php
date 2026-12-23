<?php
/**
 * What the editor asks about the preview of something closed: whether these
 * files can be cut, and how it sounds.
 *
 * It cuts them, too, there and then: whoever edits always sees the player
 * open, so without this they would find out from a visitor.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Media\Cut;
use ImaginaPlayer\Peaks\PeaksGenerator;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Protection\Sample;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SampleController {

	/** Files cut in one go; the rest when their page is first seen. */
	private const AT_ONCE = 50;

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/sample',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'make' ),
				// Who may put a file in a post may give a piece of it away.
				'permission_callback' => static fn(): bool => current_user_can( 'upload_files' ),
			)
		);
	}

	public function make( WP_REST_Request $request ): WP_REST_Response {
		$ask  = (array) $request->get_json_params();
		$ids  = array_slice( array_map( 'intval', (array) ( $ask['ids'] ?? array() ) ), 0, self::AT_ONCE );
		$out  = array(
			'made'   => 0,
			'of'     => count( $ids ),
			'src'    => '',
			'length' => 0.0,
			'why'    => '',
		);
		$hand = true;

		foreach ( $ids as $id ) {
			$piece = Sample::of( $id, (int) ( $ask['seconds'] ?? 0 ), (int) Attributes::to_seconds( $ask['start'] ?? 0 ), true );

			if ( null === $piece ) {
				$hand = $hand && ( $id <= 0 || Cut::by_hand( (string) get_attached_file( $id ) ) );
				continue;
			}

			if ( 0 === $out['made']++ ) {
				$out['src']    = $piece['src'];
				$out['length'] = $piece['duration'];
			}
		}

		if ( $out['made'] < $out['of'] ) {
			$out['why'] = match ( true ) {
				in_array( 0, $ids, true )                     => __( 'Only a file of the media library can be cut. For one that is elsewhere, give a file of its own as the preview.', 'imagina-player' ),
				! $hand && '' === PeaksGenerator::binary()    => __( 'MP3 and WAV are cut by the plugin itself. The other formats need ffmpeg, which this server does not have: give a file of its own as the preview, or upload an MP3.', 'imagina-player' ),
				default                                       => __( 'It could not be cut: it is too short, or the file is not what its name says.', 'imagina-player' ),
			};
		}

		return new WP_REST_Response( $out );
	}
}
