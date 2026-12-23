<?php
/**
 * What the site's privacy tools need to know.
 *
 * An address given to a player is personal data, and so is how far somebody
 * has got through a course. Both were kept where only this plugin could find
 * them: a request made through Tools → Export Personal Data or Erase Personal
 * Data came back without a word about either, and addresses were kept for as
 * long as the site stood.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Leads;

use ImaginaPlayer\Player\CourseProgress;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Stats\Stats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Privacy {

	/** Rows handed over at a time. */
	private const PAGE = 100;

	public function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'admin_init', array( $this, 'policy' ) );
		// With the statistics, once a day.
		add_action( Stats::PURGE_HOOK, array( self::class, 'purge' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function exporters( $exporters ): array {
		$exporters = (array) $exporters;

		$exporters['imagina-player-leads']    = array(
			'exporter_friendly_name' => __( 'Imagina Player: emails given to players', 'imagina-player' ),
			'callback'               => array( self::class, 'export_leads' ),
		);
		$exporters['imagina-player-progress'] = array(
			'exporter_friendly_name' => __( 'Imagina Player: progress through courses', 'imagina-player' ),
			'callback'               => array( self::class, 'export_progress' ),
		);

		return $exporters;
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function erasers( $erasers ): array {
		$erasers = (array) $erasers;

		$erasers['imagina-player-leads']    = array(
			'eraser_friendly_name' => __( 'Imagina Player: emails given to players', 'imagina-player' ),
			'callback'             => array( self::class, 'erase_leads' ),
		);
		$erasers['imagina-player-progress'] = array(
			'eraser_friendly_name' => __( 'Imagina Player: progress through courses', 'imagina-player' ),
			'callback'             => array( self::class, 'erase_progress' ),
		);

		return $erasers;
	}

	/**
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_leads( string $email, int $page = 1 ): array {
		$rows = ( new LeadRepository() )->of( $email, self::PAGE, ( max( 1, $page ) - 1 ) * self::PAGE );
		$data = array();

		foreach ( $rows as $row ) {
			$sent = self::sent_to( $row );

			$data[] = array(
				'group_id'          => 'imagina-player-leads',
				'group_label'       => __( 'Emails given to players', 'imagina-player' ),
				'group_description' => __( 'Given in a form over a video or an audio on this site.', 'imagina-player' ),
				'item_id'           => 'imagina-player-lead-' . (int) $row['id'],
				'data'              => array_values(
					array_filter(
						array(
							self::line( __( 'Email', 'imagina-player' ), (string) $row['email'] ),
							self::line( __( 'List', 'imagina-player' ), (string) $row['list'] ),
							self::line( __( 'Given on', 'imagina-player' ), (string) $row['source_url'] ),
							self::line( __( 'Date (UTC)', 'imagina-player' ), (string) $row['created_at'] ),
							self::line( __( 'Sent to', 'imagina-player' ), implode( ', ', $sent ) ),
						)
					)
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase_leads( string $email, int $page = 1 ): array {
		$leads    = new LeadRepository();
		$services = array();

		foreach ( $leads->of( $email, self::PAGE, 0 ) as $row ) {
			$services = array_merge( $services, self::sent_to( $row ) );
		}

		$gone     = $leads->forget( $email );
		$messages = array();

		// What left the site is not this site's to erase, and whoever answers
		// the request has to know there is somewhere else to look.
		if ( $gone > 0 && array() !== $services ) {
			$messages[] = sprintf(
				/* translators: %s: names of mail services, separated by commas. */
				__( 'Imagina Player: this address was also sent to %s. It has to be erased there too.', 'imagina-player' ),
				implode( ', ', array_unique( $services ) )
			);
		}

		return array(
			'items_removed'  => $gone > 0,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_progress( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		$data = array();

		foreach ( $user ? (array) get_user_meta( $user->ID, CourseProgress::META, true ) : array() as $course => $state ) {
			if ( ! is_array( $state ) ) {
				continue;
			}

			$data[] = array(
				'group_id'    => 'imagina-player-progress',
				'group_label' => __( 'Progress through courses', 'imagina-player' ),
				'item_id'     => 'imagina-player-course-' . $course,
				'data'        => array(
					self::line( __( 'Course', 'imagina-player' ), (string) $course ),
					self::line( __( 'Lessons watched', 'imagina-player' ), (string) count( (array) ( $state['w'] ?? array() ) ) ),
					self::line( __( 'Last watched (UTC)', 'imagina-player' ), gmdate( 'Y-m-d H:i:s', (int) ( $state['t'] ?? 0 ) ) ),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase_progress( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );

		return array(
			'items_removed'  => $user && delete_user_meta( $user->ID, CourseProgress::META ),
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/** Forget the addresses that are older than the site keeps them. */
	public static function purge(): void {
		$days = (int) ( Settings::all()['leads']['keep_days'] ?? 0 );

		// Zero is for good, as it always was.
		if ( $days > 0 ) {
			( new LeadRepository() )->purge( max( 30, $days ) );
		}
	}

	/** Words for the site's privacy policy, offered where WordPress collects them. */
	public function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$days = (int) ( Settings::all()['leads']['keep_days'] ?? 0 );

		wp_add_privacy_policy_content(
			'Imagina Player',
			wp_kses_post(
				wpautop(
					implode(
						"\n\n",
						array_filter( array(
							__( 'When you give your email address in a form over a video or an audio, we keep the address, the page you gave it on and the date, and we send it to the mail service we use, if we use one.', 'imagina-player' ),
							$days > 0
								/* translators: %d: number of days. */
								? sprintf( __( 'We delete these addresses after %d days.', 'imagina-player' ), $days )
								: __( 'We keep these addresses until you ask us to delete them.', 'imagina-player' ),
							__( 'If you follow a course while signed in, we keep which lessons you have watched with your account, so you can carry on from another device.', 'imagina-player' ),
							Stats::enabled()
								? __( 'We count how many times each video and audio is played and how far it is watched. These counts do not identify you.', 'imagina-player' )
								: '',
							! empty( Settings::all()['stats']['analytics'] )
								? __( 'What you play on this site is also told to Google Analytics.', 'imagina-player' )
								: '',
							__( 'Your browser remembers where you stopped, your speed and your subtitles; that stays in your browser.', 'imagina-player' ),
							__( 'Videos from YouTube or Vimeo are played by those services, which may collect data about you as if you had visited them.', 'imagina-player' ),
						) )
					)
				)
			)
		);
	}

	/**
	 * The services that have a copy.
	 *
	 * @param array<string, mixed> $row A lead.
	 * @return array<int, string>
	 */
	private static function sent_to( array $row ): array {
		$sent  = array_filter( LeadRepository::delivery( $row['delivery'] ?? '' ), static fn( array $one ): bool => 'sent' === ( $one['state'] ?? '' ) );
		$names = array(
			'mailchimp'  => 'Mailchimp',
			'brevo'      => 'Brevo',
			'mailerlite' => 'MailerLite',
			'fluentcrm'  => 'FluentCRM',
			'webhook'    => 'Webhook',
		);

		return array_map( static fn( $service ): string => $names[ $service ] ?? (string) $service, array_keys( $sent ) );
	}

	/** @return array{name: string, value: string}|null Null when there is nothing to say. */
	private static function line( string $name, string $value ): ?array {
		return '' === $value ? null : array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
