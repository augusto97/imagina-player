<?php
/**
 * Sending a captured address on: Mailchimp, Brevo, MailerLite, FluentCRM, or
 * any address that takes a POST — Zapier, Make, n8n.
 *
 * Never while the visitor waits. The address is in this site's own table
 * before anything here runs, and the sending happens on the next cron run, so
 * a service that is slow or down costs the visitor nothing and loses nobody's
 * address: what fails is tried again later, three times.
 *
 * What has been sent where, and what is left to do, is written beside each
 * address. One cron event, with nothing in it, goes through whatever is due;
 * the last result of each service is kept as well, for the settings screen.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Leads;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Delivery {

	public const HOOK = 'imagina_player_deliver_leads';

	/** Before 1.59.0: one event for each address, with the address in it. */
	public const OLD_HOOK = 'imagina_player_deliver_lead';

	public const LOG = 'imagina_player_integration_log';

	public const SERVICES = array( 'mailchimp', 'brevo', 'mailerlite', 'fluentcrm', 'webhook' );

	/** Seconds before each new try of what failed. */
	private const RETRY_AFTER = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS );

	private const TIMEOUT = 10;

	/** Seconds one run may go on for before leaving the rest to the next. */
	private const BUDGET = 25;

	/** How long a run holds an address. Past that it died, and it is anybody's. */
	private const HELD = 10 * MINUTE_IN_SECONDS;

	/**
	 * Services that did not answer at all in this run. They are not asked
	 * again in it: at ten seconds each, one that is down would take the whole
	 * run away from those that are not.
	 *
	 * @var array<string, string>
	 */
	private static array $silent = array();

	public function hooks(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
		add_action( self::OLD_HOOK, array( self::class, 'queue' ) );

		// Once a day, in case the event was lost on the way.
		add_action( \ImaginaPlayer\Rest\LeadController::PURGE_HOOK, array( self::class, 'nudge' ), 10, 0 );
	}

	/**
	 * Put an address in line for every service that is switched on.
	 *
	 * @param array<string, mixed> $lead email and list, as they were stored.
	 */
	public static function queue( array $lead ): void {
		if ( array() === self::enabled() ) {
			return;
		}

		( new LeadRepository() )->line_up( (string) ( $lead['email'] ?? '' ), (string) ( $lead['list'] ?? '' ) );
		self::wake( time() );
	}

	/** Make sure somebody comes for what is waiting. */
	public static function nudge( ?LeadRepository $leads = null ): void {
		$next = ( $leads ?? new LeadRepository() )->next_due();

		if ( $next > 0 ) {
			self::wake( max( $next, time() ) );
		}
	}

	/** One event, at the earliest moment anybody asked for. */
	private static function wake( int $at ): void {
		$set = wp_next_scheduled( self::HOOK );

		if ( false !== $set && $set <= $at ) {
			return;
		}

		if ( false !== $set ) {
			wp_unschedule_event( $set, self::HOOK );
		}

		wp_schedule_single_event( $at, self::HOOK );
	}

	/** @return array<int, string> */
	private static function enabled(): array {
		$all = Integrations::get();

		return array_values( array_filter( self::SERVICES, static fn( string $service ): bool => ! empty( $all[ $service ]['enabled'] ) ) );
	}

	/**
	 * Go through what is due, for as long as one run may take.
	 */
	public static function run( ?LeadRepository $leads = null ): void {
		$leads      ??= new LeadRepository();
		$until        = time() + self::BUDGET;
		self::$silent = array();

		while ( time() < $until ) {
			$rows = $leads->due( 20 );

			if ( array() === $rows ) {
				break;
			}

			foreach ( $rows as $row ) {
				if ( time() >= $until ) {
					break;
				}

				$held = time() + self::HELD;

				// Another run may be on it already.
				if ( $leads->claim( (int) $row['id'], (int) $row['deliver_after'], $held ) ) {
					[ $delivery, $next ] = self::deliver( $row );
					$leads->settle( (int) $row['id'], $held, $delivery, $next );
				}
			}
		}

		self::nudge( $leads );
	}

	/**
	 * Send one address to every service that is due it.
	 *
	 * @param array<string, mixed> $row From the table.
	 * @return array{0: array<string, array<string, mixed>>, 1: int} How it stands with each service, and when to come back, 0 for never.
	 */
	public static function deliver( array $row ): array {
		$all      = Integrations::get();
		$delivery = LeadRepository::delivery( $row['delivery'] ?? '' );
		$afresh   = (int) ( $row['deliver_after'] ?? 0 ) <= LeadRepository::AGAIN;
		$next     = 0;
		$lead     = array(
			'email'       => (string) ( $row['email'] ?? '' ),
			'list'        => (string) ( $row['list'] ?? '' ),
			'source_id'   => (int) ( $row['source_id'] ?? 0 ),
			'source_url'  => (string) ( $row['source_url'] ?? '' ),
			'position'    => (float) ( $row['position'] ?? 0 ),
			'captured_at' => gmdate( 'c', (int) strtotime( (string) ( $row['created_at'] ?? 'now' ) . ' UTC' ) ),
		);

		foreach ( self::SERVICES as $service ) {
			$entry = $delivery[ $service ] ?? null;
			$state = (string) ( $entry['state'] ?? '' );

			if ( empty( $all[ $service ]['enabled'] ) ) {
				// Switched off since: nobody is waiting for it any more.
				if ( 'waiting' === $state ) {
					unset( $delivery[ $service ] );
				}

				continue;
			}

			if ( 'sent' === $state || ( ! $afresh && 'waiting' !== $state ) ) {
				continue;
			}

			$tries = $afresh ? 0 : (int) $entry['tries'];

			if ( $afresh || (int) $entry['at'] <= time() ) {
				$delivery[ $service ] = self::attempt( $service, $all[ $service ], $lead, $tries );
			}

			if ( 'waiting' === $delivery[ $service ]['state'] ) {
				$next = 0 === $next ? (int) $delivery[ $service ]['at'] : min( $next, (int) $delivery[ $service ]['at'] );
			}
		}

		return array( $delivery, $next );
	}

	/**
	 * @param array<string, mixed> $config
	 * @param array<string, mixed> $lead
	 * @param int                  $tries How many have been made already.
	 * @return array{state: string, tries: int, at: int, message: string}
	 */
	private static function attempt( string $service, array $config, array $lead, int $tries ): array {
		$entry = static fn( string $state, int $tries, int $at, string $message ): array => array(
			// First: it is how the table is asked for them.
			'state'   => $state,
			'tries'   => $tries,
			'at'      => $at,
			'message' => mb_substr( $message, 0, 200 ),
		);

		// It is not this address's turn that failed, so it does not count.
		if ( isset( self::$silent[ $service ] ) ) {
			return $entry( 'waiting', $tries, time() + self::RETRY_AFTER[0], self::$silent[ $service ] );
		}

		$result = self::send( $service, $config, $lead );
		$tries++;

		self::log( $service, $result, $lead['email'], $tries );

		if ( $result['ok'] ) {
			return $entry( 'sent', $tries, time(), '' );
		}

		return isset( self::RETRY_AFTER[ $tries - 1 ] )
			? $entry( 'waiting', $tries, time() + self::RETRY_AFTER[ $tries - 1 ], $result['message'] )
			: $entry( 'failed', $tries, time(), $result['message'] );
	}

	/**
	 * @param array<string, mixed> $config
	 * @param array<string, mixed> $lead
	 * @return array{ok: bool, message: string}
	 */
	public static function send( string $service, array $config, array $lead ): array {
		$email = sanitize_email( (string) ( $lead['email'] ?? '' ) );

		if ( '' === $email ) {
			return self::result( false, 'No address to send.' );
		}

		return match ( $service ) {
			'mailchimp'  => self::mailchimp( $config, $email, (string) ( $lead['list'] ?? '' ) ),
			'brevo'      => self::brevo( $config, $email ),
			'mailerlite' => self::mailerlite( $config, $email ),
			'fluentcrm'  => self::fluentcrm( $config, $email ),
			'webhook'    => self::webhook( $config, $lead + array( 'email' => $email ) ),
			default      => self::result( false, 'Unknown service.' ),
		};
	}

	/**
	 * Whether a service's settings work, without sending anybody's address
	 * — except the webhook, which is sent a test event it can tell apart.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function test( string $service ): array {
		$config = Integrations::get()[ $service ] ?? null;

		if ( null === $config ) {
			return self::result( false, __( 'There is no such service.', 'imagina-player' ) );
		}

		switch ( $service ) {
			case 'mailchimp':
				$base = self::mailchimp_base( (string) $config['api_key'] );

				if ( '' === $base || '' === (string) $config['list_id'] ) {
					return self::result( false, __( 'Enter an API key and an audience ID first.', 'imagina-player' ) );
				}

				$response = self::request( 'mailchimp', 'GET', $base . '/lists/' . rawurlencode( (string) $config['list_id'] ) . '?fields=name', self::mailchimp_auth( (string) $config['api_key'] ) );

				if ( $response['ok'] ) {
					/* translators: %s: the name of a Mailchimp audience. */
					return self::result( true, sprintf( __( 'Connected to the audience “%s”.', 'imagina-player' ), (string) ( $response['data']['name'] ?? '' ) ) );
				}

				return $response;

			case 'brevo':
				if ( '' === (string) $config['api_key'] ) {
					return self::result( false, __( 'Enter an API key first.', 'imagina-player' ) );
				}

				$response = self::request( 'brevo', 'GET', 'https://api.brevo.com/v3/account', array( 'api-key' => (string) $config['api_key'] ) );

				/* translators: %s: the account's email address or company name. */
				return $response['ok'] ? self::result( true, sprintf( __( 'Connected to the account %s.', 'imagina-player' ), (string) ( $response['data']['email'] ?? $response['data']['companyName'] ?? '' ) ) ) : $response;

			case 'mailerlite':
				if ( '' === (string) $config['api_key'] ) {
					return self::result( false, __( 'Enter an API key first.', 'imagina-player' ) );
				}

				$response = self::request( 'mailerlite', 'GET', 'https://connect.mailerlite.com/api/groups?limit=1', array( 'Authorization' => 'Bearer ' . $config['api_key'] ) );

				return $response['ok'] ? self::result( true, __( 'Connected.', 'imagina-player' ) ) : $response;

			case 'fluentcrm':
				return self::fluentcrm_available()
					? self::result( true, __( 'FluentCRM is active on this site.', 'imagina-player' ) )
					: self::result( false, __( 'FluentCRM is not active on this site.', 'imagina-player' ) );

			case 'webhook':
				return self::webhook(
					$config,
					array(
						'event'       => 'test',
						'email'       => 'test@example.com',
						'list'        => '',
						'captured_at' => gmdate( 'c' ),
					)
				);
		}

		return self::result( false, __( 'There is no such service.', 'imagina-player' ) );
	}

	/**
	 * Added or updated in one call, by the address's own hash: someone who
	 * signs up twice is one member, not an error.
	 *
	 * @param array<string, mixed> $config
	 * @return array{ok: bool, message: string}
	 */
	private static function mailchimp( array $config, string $email, string $list ): array {
		$base = self::mailchimp_base( (string) $config['api_key'] );

		if ( '' === $base || '' === (string) $config['list_id'] ) {
			return self::result( false, 'The API key or the audience ID is missing.' );
		}

		$member = $base . '/lists/' . rawurlencode( (string) $config['list_id'] ) . '/members/' . md5( strtolower( $email ) );
		$auth   = self::mailchimp_auth( (string) $config['api_key'] );
		$put    = self::request(
			'mailchimp',
			'PUT',
			$member,
			$auth,
			array(
				'email_address' => $email,
				'status_if_new' => ! empty( $config['double_optin'] ) ? 'pending' : 'subscribed',
			)
		);

		if ( ! $put['ok'] || empty( $config['tag_with_list'] ) || '' === $list ) {
			return self::result( $put['ok'], $put['message'] );
		}

		$tag = self::request( 'mailchimp', 'POST', $member . '/tags', $auth, array( 'tags' => array( array( 'name' => $list, 'status' => 'active' ) ) ) );

		return self::result( $tag['ok'], $tag['message'] );
	}

	/** `abc123-us21` is at `https://us21.api.mailchimp.com/3.0`. */
	public static function mailchimp_base( string $key ): string {
		if ( ! preg_match( '/-([a-z]{2,4}\d{1,3})$/', $key, $m ) ) {
			return '';
		}

		return 'https://' . $m[1] . '.api.mailchimp.com/3.0';
	}

	/** @return array<string, string> */
	private static function mailchimp_auth( string $key ): array {
		return array( 'Authorization' => 'Basic ' . base64_encode( 'imagina-player:' . $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- HTTP basic authentication.
	}

	/**
	 * @param array<string, mixed> $config
	 * @return array{ok: bool, message: string}
	 */
	private static function brevo( array $config, string $email ): array {
		if ( '' === (string) $config['api_key'] ) {
			return self::result( false, 'The API key is missing.' );
		}

		$lists = array_map( 'intval', array_filter( explode( ',', (string) $config['list_ids'] ) ) );
		$body  = array(
			'email'         => $email,
			'updateEnabled' => true,
		);

		if ( array() !== $lists ) {
			$body['listIds'] = $lists;
		}

		$response = self::request( 'brevo', 'POST', 'https://api.brevo.com/v3/contacts', array( 'api-key' => (string) $config['api_key'] ), $body );

		return self::result( $response['ok'], $response['message'] );
	}

	/**
	 * @param array<string, mixed> $config
	 * @return array{ok: bool, message: string}
	 */
	private static function mailerlite( array $config, string $email ): array {
		if ( '' === (string) $config['api_key'] ) {
			return self::result( false, 'The API key is missing.' );
		}

		$groups = array_values( array_filter( explode( ',', (string) $config['group_ids'] ) ) );
		$body   = array( 'email' => $email );

		if ( array() !== $groups ) {
			$body['groups'] = $groups;
		}

		$response = self::request( 'mailerlite', 'POST', 'https://connect.mailerlite.com/api/subscribers', array( 'Authorization' => 'Bearer ' . $config['api_key'] ), $body );

		return self::result( $response['ok'], $response['message'] );
	}

	public static function fluentcrm_available(): bool {
		return function_exists( 'FluentCrmApi' );
	}

	/**
	 * FluentCRM lives on this site, so this is a call rather than a request.
	 *
	 * @param array<string, mixed> $config
	 * @return array{ok: bool, message: string}
	 */
	private static function fluentcrm( array $config, string $email ): array {
		if ( ! self::fluentcrm_available() ) {
			return self::result( false, 'FluentCRM is not active.' );
		}

		$double = ! empty( $config['double_optin'] );

		try {
			$contact = \FluentCrmApi( 'contacts' )->createOrUpdate(
				array(
					'email'  => $email,
					'status' => $double ? 'pending' : 'subscribed',
					'lists'  => array_map( 'intval', array_filter( explode( ',', (string) $config['list_ids'] ) ) ),
					'tags'   => array_map( 'intval', array_filter( explode( ',', (string) $config['tag_ids'] ) ) ),
				)
			);
		} catch ( \Throwable $error ) {
			return self::result( false, $error->getMessage() );
		}

		if ( ! $contact ) {
			return self::result( false, 'FluentCRM did not save the contact.' );
		}

		if ( $double && 'pending' === ( $contact->status ?? '' ) && method_exists( $contact, 'sendDoubleOptinEmail' ) ) {
			$contact->sendDoubleOptinEmail();
		}

		return self::result( true, 'Saved.' );
	}

	/**
	 * A POST of JSON, signed with the shared secret when there is one: the
	 * receiver recomputes `sha256=` + HMAC of the body and compares.
	 *
	 * @param array<string, mixed> $config
	 * @param array<string, mixed> $lead
	 * @return array{ok: bool, message: string}
	 */
	private static function webhook( array $config, array $lead ): array {
		$url = (string) $config['url'];

		if ( '' === $url ) {
			return self::result( false, __( 'Enter the address to send to first.', 'imagina-player' ) );
		}

		$body = (string) wp_json_encode(
			array(
				'event'       => (string) ( $lead['event'] ?? 'lead.captured' ),
				'email'       => (string) ( $lead['email'] ?? '' ),
				'list'        => (string) ( $lead['list'] ?? '' ),
				'source_id'   => (int) ( $lead['source_id'] ?? 0 ),
				'source_url'  => (string) ( $lead['source_url'] ?? '' ),
				'position'    => (float) ( $lead['position'] ?? 0 ),
				'captured_at' => (string) ( $lead['captured_at'] ?? gmdate( 'c' ) ),
				'site'        => home_url( '/' ),
			)
		);

		$headers = array( 'X-Imagina-Event' => (string) ( $lead['event'] ?? 'lead.captured' ) );

		if ( '' !== (string) $config['secret'] ) {
			$headers['X-Imagina-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, (string) $config['secret'] );
		}

		$response = self::request( 'webhook', 'POST', $url, $headers, $body );

		return self::result( $response['ok'], $response['ok'] ? __( 'Sent.', 'imagina-player' ) : $response['message'] );
	}

	/**
	 * One request. Never to a private address: the webhook's is the admin's
	 * to choose, and "an address inside the server's own network" is not one
	 * a settings field should be able to reach.
	 *
	 * @param array<string, string>     $headers
	 * @param array<string, mixed>|string|null $body
	 * @return array{ok: bool, message: string, status: int, data: array<string, mixed>}
	 */
	private static function request( string $service, string $method, string $url, array $headers, $body = null ): array {
		/**
		 * Filter the address a service is reached at — for a proxy, or a
		 * service's regional host.
		 *
		 * @param string $url     The address.
		 * @param string $service mailchimp, brevo, mailerlite or webhook.
		 */
		$url  = (string) apply_filters( 'imagina_player_integration_url', $url, $service );
		$args = array(
			'method'     => $method,
			'timeout'    => self::TIMEOUT,
			'user-agent' => 'Imagina Player/' . \ImaginaPlayer\VERSION . '; ' . home_url( '/' ),
			'headers'    => $headers + array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = is_string( $body ) ? $body : (string) wp_json_encode( $body );
		}

		$response = wp_safe_remote_request( $url, $args );

		if ( $response instanceof WP_Error ) {
			self::$silent[ $service ] = $response->get_error_message();

			return array(
				'ok'      => false,
				'message' => $response->get_error_message(),
				'status'  => 0,
				'data'    => array(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data   = is_array( $data ) ? $data : array();
		$ok     = $status >= 200 && $status < 300;

		// The service's own words when it has some: "Invalid API key",
		// "Member in compliance state", "Contact already in list".
		$message = $ok ? 'OK' : trim( (string) ( $data['detail'] ?? $data['message'] ?? $data['title'] ?? '' ) );

		if ( ! $ok && '' === $message ) {
			/* translators: %d: an HTTP status code. */
			$message = sprintf( __( 'The service answered with status %d.', 'imagina-player' ), $status );
		}

		return array(
			'ok'      => $ok,
			'message' => $message,
			'status'  => $status,
			'data'    => $data,
		);
	}

	/** @return array{ok: bool, message: string} */
	private static function result( bool $ok, string $message ): array {
		return array(
			'ok'      => $ok,
			'message' => $message,
		);
	}

	/**
	 * The last result of each service, for the settings screen, with the
	 * address shortened: the log is about whether sending works, not a second
	 * copy of the list.
	 *
	 * @param array{ok: bool, message: string} $result
	 */
	private static function log( string $service, array $result, string $email, int $attempt ): void {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();

		$at = strpos( $email, '@' );

		$log[ $service ] = array(
			'ok'      => $result['ok'],
			'message' => substr( $result['message'], 0, 300 ),
			'email'   => false === $at ? '' : substr( $email, 0, 1 ) . '…' . substr( $email, $at ),
			'attempt' => $attempt,
			'time'    => time(),
		);

		update_option( self::LOG, $log, false );
	}
}
