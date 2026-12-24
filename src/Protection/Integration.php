<?php
/**
 * Ties protection into WordPress: URLs, the media library UI, and cleanup.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Protection;

use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Integration {

	public function hooks(): void {
		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 10, 2 );
		// Keep the vault's location out of what core publishes on its own
		// media endpoint. See Vault::strip_metadata().
		add_filter( 'wp_get_attachment_metadata', array( Vault::class, 'strip_metadata' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'save_field' ), 10, 2 );

		add_action( 'rest_api_init', array( $this, 'register_field' ) );

		// A file's subtitles go in and out with it.
		add_action( 'add_attachment', array( $this, 'keep_subtitles' ) );
		add_action( 'rest_after_insert_attachment', array( $this, 'attach_subtitles' ), 10, 2 );
		add_action( 'imagina_player_media_protected', static fn( $id ) => array_map( array( Vault::class, 'protect' ), Vault::subtitles( (int) $id ) ) );
		add_action( 'imagina_player_media_unprotected', static fn( $id ) => array_map( array( Vault::class, 'unprotect' ), Vault::subtitles( (int) $id ) ) );
	}

	/**
	 * Whether a file is protected, for the editor to say it and to change it.
	 *
	 * Only in the `edit` context: which files a site protects is nobody
	 * else's business.
	 */
	public function register_field(): void {
		register_rest_field(
			'attachment',
			'imagina_protected',
			array(
				'get_callback'    => static function ( $media ): ?bool {
					$id = (int) ( $media['id'] ?? 0 );

					return Vault::is_eligible( $id ) && current_user_can( 'edit_post', $id ) ? Vault::is_protected( $id ) : null;
				},
				'update_callback' => static function ( $wanted, $post ) {
					if ( ! current_user_can( 'edit_post', (int) $post->ID ) ) {
						return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'imagina-player' ), array( 'status' => 403 ) );
					}

					$done = $wanted ? Vault::protect( (int) $post->ID ) : Vault::unprotect( (int) $post->ID );

					if ( is_wp_error( $done ) ) {
						$done->add_data( array( 'status' => 409 ) );
					}

					return $done;
				},
				'schema'          => array(
					'description' => __( 'Whether the file is protected by Imagina Player.', 'imagina-player' ),
					'type'        => array( 'boolean', 'null' ),
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/** Subtitles just written for a protected file are protected with it. */
	public function keep_subtitles( $attachment_id ): void {
		if ( Vault::goes_with_a_protected_file( (int) $attachment_id ) ) {
			Vault::protect( (int) $attachment_id );
		}
	}

	/**
	 * Subtitles the editor made say which file they are for.
	 *
	 * In a field of this plugin's own: the media endpoint does not take an
	 * attachment for a parent.
	 *
	 * @param WP_Post          $post    What was uploaded.
	 * @param \WP_REST_Request $request How.
	 */
	public function attach_subtitles( $post, $request ): void {
		$media = (int) $request->get_param( 'imagina_for' );

		if ( $media <= 0 || 'text/vtt' !== $post->post_mime_type || ! Vault::is_eligible( $media ) || ! current_user_can( 'edit_post', $media ) ) {
			return;
		}

		wp_update_post(
			array(
				'ID'          => (int) $post->ID,
				'post_parent' => $media,
			)
		);
		$this->keep_subtitles( (int) $post->ID );
	}

	/**
	 * Put the site's own address in place of the vault's, for anything in it.
	 *
	 * Filtering here rather than only inside the player means a protected file
	 * stays protected wherever its URL is used — a theme template, another
	 * plugin, a feed. Whether that address plays depends on who is asking and
	 * from where: see `ProtectedMedia::address()`.
	 *
	 * @param string $url           Attachment URL.
	 * @param int    $attachment_id Attachment ID.
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( ! Vault::is_protected( $attachment_id ) ) {
			return $url;
		}

		return ProtectedMedia::address( $attachment_id );
	}

	/**
	 * Add the protection toggle to the attachment edit panel.
	 *
	 * @param array<string, mixed> $fields Attachment fields.
	 * @param WP_Post              $post   Attachment post.
	 * @return array<string, mixed>
	 */
	public function add_field( $fields, $post ) {
		if ( ! Vault::is_eligible( (int) $post->ID ) ) {
			return $fields;
		}

		if ( ! current_user_can( 'edit_post', (int) $post->ID ) ) {
			return $fields;
		}

		$protected = Vault::is_protected( (int) $post->ID );

		$help = $protected
			? __( 'This file is stored outside the public uploads folder and is served through a signed, expiring link.', 'imagina-player' )
			: __( 'Moves the file out of the public uploads folder and serves it through a signed, expiring link.', 'imagina-player' );

		if ( ! ProtectedMedia::is_enabled() ) {
			$help .= ' ' . __( 'Protection is currently switched off in Settings → Imagina Player.', 'imagina-player' );
		}

		$fields['imagina_protected'] = array(
			'label' => __( 'Protect this file', 'imagina-player' ),
			'input' => 'html',
			'html'  => sprintf(
				'<label><input type="checkbox" name="attachments[%1$d][imagina_protected]" value="1" %2$s /> %3$s</label>',
				(int) $post->ID,
				checked( $protected, true, false ),
				esc_html__( 'Serve through a signed link', 'imagina-player' )
			),
			'helps' => esc_html( $help ),
		);

		return $fields;
	}

	/**
	 * Move the file in or out of the vault when the toggle changes.
	 *
	 * @param array<string, mixed> $post       Attachment post data.
	 * @param array<string, mixed> $attachment Submitted fields.
	 * @return array<string, mixed>
	 */
	public function save_field( $post, $attachment ) {
		$attachment_id = (int) ( $post['ID'] ?? 0 );

		if ( $attachment_id <= 0 || ! current_user_can( 'edit_post', $attachment_id ) ) {
			return $post;
		}

		if ( ! Vault::is_eligible( $attachment_id ) ) {
			return $post;
		}

		$wanted = ! empty( $attachment['imagina_protected'] );
		$actual = Vault::is_protected( $attachment_id );

		if ( $wanted === $actual ) {
			return $post;
		}

		$result = $wanted ? Vault::protect( $attachment_id ) : Vault::unprotect( $attachment_id );

		if ( is_wp_error( $result ) ) {
			$post['errors']['imagina_protected']['errors'][] = $result->get_error_message();
		}

		return $post;
	}
}
