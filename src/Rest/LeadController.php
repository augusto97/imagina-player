<?php
/**
 * Where an address captured by a player is posted.
 *
 * Public, and deliberately without a nonce. A nonce would be the obvious
 * choice and it would be wrong here: this form sits inside a page that a
 * full-page cache serves to everyone for hours, so the nonce printed into it is
 * stale for all but the first visitor, and for a logged-out visitor it is the
 * same value for everybody anyway — which is to say, not a secret.
 *
 * What actually stands between this and abuse is cheaper and more honest: a
 * field no person can see, a limit on how often one address can post, and the
 * fact that the worst outcome is a row in a table the site owner can delete.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Rest;

use ImaginaPlayer\Leads\Delivery;
use ImaginaPlayer\Leads\Integrations;
use ImaginaPlayer\Leads\LeadRepository;
use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Support\RateLimit;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LeadController {

	/** Submissions allowed from one address in the window below. */
	private const LIMIT = 5;

	private const WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Submissions allowed from one network in the same window, whatever the
	 * addresses.
	 *
	 * The limit above is keyed on the email address, which is the right key for
	 * the abuse a person commits — but a script does not reuse an address. It
	 * generates one per request, and with nothing else counting, the table
	 * fills at whatever rate the script can post. This is the second count.
	 *
	 * Generous, because a network is shared: an office, a campus, a mobile
	 * carrier. Sixty in ten minutes is more sign-ups than a room full of people
	 * produces and a small fraction of what a script would.
	 */
	private const NETWORK_LIMIT = 60;

	/** Addresses the whole site takes in one window, from everyone at once. */
	private const SITE_LIMIT = 300;

	private LeadRepository $leads;

	public function __construct( ?LeadRepository $leads = null ) {
		$this->leads = $leads ?? new LeadRepository();
	}

	/** The cron hook the expired counters are cleared on. */
	public const PURGE_HOOK = 'imagina_player_purge_counters';

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( self::PURGE_HOOK, array( self::class, 'purge_counters' ) );

		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}

		// Activation creates the table, but a site that *updates* never runs
		// activation again — so the version check runs on every load and does
		// nothing at all once the numbers match.
	}

	public function register_routes(): void {
		$can_manage = static fn(): bool => current_user_can( 'manage_options' );

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/lead',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'capture' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'email'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'list'    => array( 'type' => 'string' ),
					'website' => array( 'type' => 'string' ),
					'source'  => array( 'type' => 'integer' ),
					'at'      => array( 'type' => 'number' ),
				),
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/leads',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'listing' ),
					'permission_callback' => $can_manage,
					'args'                => array(
						'page'    => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
						'perPage' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
						'list'    => array( 'type' => 'string', 'maxLength' => 100 ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => $can_manage,
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/leads/resend',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resend' ),
				'permission_callback' => $can_manage,
				'args'                => array(
					// None for every one that has not got there.
					'id' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
				),
			)
		);

		register_rest_route(
			PeaksController::REST_NAMESPACE,
			'/leads/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $can_manage,
				'args'                => array(
					'list' => array( 'type' => 'string', 'maxLength' => 100 ),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function capture( WP_REST_Request $request ) {
		// The honeypot. A person never sees this field, so anything that fills
		// it is a script. Answered with success rather than an error, because
		// telling a bot it was caught only teaches it what to change.
		if ( '' !== trim( (string) $request->get_param( 'website' ) ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		$email = sanitize_email( (string) $request->get_param( 'email' ) );

		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error(
				'imagina_player_bad_email',
				__( 'That does not look like an email address.', 'imagina-player' ),
				array( 'status' => 400 )
			);
		}

		/*
		 * A site can put its own check in front — a Turnstile or hCaptcha
		 * token sent with the form, say — and answer with a WP_Error to turn
		 * the address away, or false for a plain refusal.
		 */
		$allowed = apply_filters( 'imagina_player_lead_allowed', true, $request );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( true !== $allowed ) {
			return new WP_Error(
				'imagina_player_lead_refused',
				__( 'That could not be sent. Please try again.', 'imagina-player' ),
				array( 'status' => 403 )
			);
		}

		if ( ! $this->within_limit( $email ) || ! $this->network_within_limit() || ! $this->site_within_limit() ) {
			return new WP_Error(
				'imagina_player_too_many',
				__( 'Too many attempts. Try again in a few minutes.', 'imagina-player' ),
				array( 'status' => 429 )
			);
		}

		$lead = array(
			'email'      => $email,
			// A name for a list, not a sentence: letters, digits and the
			// usual separators, short enough to be one. Anything else is a
			// stranger's text arriving on the admin's screen.
			'list'       => substr( preg_replace( '/[^A-Za-z0-9 _-]/', '', (string) $request->get_param( 'list' ) ) ?? '', 0, 50 ),
			'source_id'  => (int) $request->get_param( 'source' ),
			'source_url' => esc_url_raw( (string) $request->get_header( 'referer' ) ),
			'position'   => (float) $request->get_param( 'at' ),
		);

		if ( ! $this->leads->save( $lead ) ) {
			return new WP_Error(
				'imagina_player_lead_failed',
				__( 'That could not be saved. Please try again.', 'imagina-player' ),
				array( 'status' => 500 )
			);
		}

		// Kept here first; sent on to the services switched on afterwards,
		// not while the visitor waits.
		Delivery::queue( $lead );

		return new WP_REST_Response( array( 'ok' => true ), 201 );
	}

	/**
	 * Keyed on the address rather than the IP.
	 *
	 * An IP is shared by everyone behind one office router or one mobile
	 * network, so limiting by IP would lock out a whole building because of one
	 * person. What is being limited here is repeat submissions of the same
	 * address, which is the shape the abuse actually takes.
	 */
	private function within_limit( string $email ): bool {
		return RateLimit::allows( 'lead', strtolower( $email ), self::LIMIT, self::WINDOW );
	}

	/**
	 * The second count, keyed on the network rather than the address.
	 *
	 * The same coarse fingerprint the protected-media tokens use — a /24 or
	 * the first four groups of a v6 address — so a person whose address moves
	 * within their carrier is still one person, and so nothing that identifies
	 * a visitor precisely is written anywhere.
	 */
	private function network_within_limit(): bool {
		$network = ProtectedMedia::client_fingerprint();

		// No address at all — a CLI, a misconfigured proxy. Nothing to key on,
		// so nothing to count; the address limit above still applies.
		if ( '' === $network ) {
			return true;
		}

		return RateLimit::allows( 'lead_net', $network, self::NETWORK_LIMIT, self::WINDOW );
	}

	/**
	 * A ceiling for the whole site.
	 *
	 * The two limits above are per address and per network, and a script
	 * with many of both gets past each one. A site's form fills up at a
	 * human pace; this is set well above that, and filterable for a site
	 * running a launch.
	 */
	private function site_within_limit(): bool {
		return RateLimit::allows( 'lead_site', '', (int) apply_filters( 'imagina_player_lead_site_limit', self::SITE_LIMIT ), self::WINDOW );
	}

	/**
	 * Remove the counters that have run out.
	 *
	 * WordPress clears expired transients on its own daily job — when it
	 * runs. Without a persistent object cache every new address writes two
	 * rows of its own, so this does the same for this plugin's, on a
	 * schedule of its own, rather than leaving them to accumulate.
	 */
	public static function purge_counters(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- expired rows of our own transients.
		$expired = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_imgp_' ) . '%',
				time()
			)
		);

		foreach ( (array) $expired as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_timeout_' ) ) );
		}
	}

	public function listing( WP_REST_Request $request ): WP_REST_Response {
		$page = max( 1, (int) $request->get_param( 'page' ) );
		$per  = max( 1, min( 200, (int) ( $request->get_param( 'perPage' ) ?: 50 ) ) );
		$list = sanitize_text_field( (string) $request->get_param( 'list' ) );

		$result = $this->leads->page( $per, ( $page - 1 ) * $per, $list );

		// Somebody is looking: a good moment to make sure what is waiting
		// has somebody coming for it.
		Delivery::nudge( $this->leads );

		return new WP_REST_Response(
			array(
				'rows'    => array_map(
					static function ( array $row ): array {
						$row['id']       = (int) $row['id'];
						$row['delivery'] = (object) array_map(
							static fn( array $entry ): array => array(
								'state'   => (string) ( $entry['state'] ?? '' ),
								'message' => (string) ( $entry['message'] ?? '' ),
							),
							LeadRepository::delivery( $row['delivery'] ?? '' )
						);
						// Asked for, and on its way with the next run.
						$row['queued'] = in_array( (int) ( $row['deliver_after'] ?? 0 ), array( LeadRepository::JUST_IN, LeadRepository::AGAIN ), true );

						unset( $row['deliver_after'] );

						return $row;
					},
					$result['rows']
				),
				'total'   => $result['total'],
				'lists'   => $this->leads->lists(),
				'unsent'  => $this->leads->unsent(),
				// Whether there is anywhere to send them.
				'sending' => Integrations::any_enabled(),
			),
			200
		);
	}

	/**
	 * Send again: one address, or all of those that did not get there.
	 */
	public function resend( WP_REST_Request $request ): WP_REST_Response {
		$queued = $this->leads->line_up_again( (int) $request->get_param( 'id' ) );

		Delivery::nudge( $this->leads );

		return new WP_REST_Response( array( 'queued' => $queued ), 200 );
	}

	public function remove( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			array( 'deleted' => $this->leads->delete( (int) $request->get_param( 'id' ) ) ),
			200
		);
	}

	/** A CSV, written out as it is read. */
	public function export( WP_REST_Request $request ): void {
		$list = sanitize_text_field( (string) $request->get_param( 'list' ) );

		// A long list takes longer than a page is allowed.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts forbid it, and it is not worth a warning in the file.
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="imagina-player-leads.csv"' );

		$out = fopen( 'php://output', 'w' );

		if ( false === $out ) {
			exit;
		}

		foreach ( $this->leads->export( $list ) as $number => $row ) {
			fputcsv( $out, $row, ',', '"', '\\' );

			if ( 0 === $number % 1000 ) {
				flush();
			}
		}

		fclose( $out );
		exit;
	}
}
