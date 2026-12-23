<?php
/**
 * Policy for protected media: who may stream what, and how a URL is signed.
 *
 * The token says *which* file is being asked for, and under which rule and on
 * which post it was offered; it is not the authorisation. Login, user binding,
 * the player's own rule and any other membership rule are evaluated fresh on
 * every request, so a signed URL that leaks still runs into the same checks
 * the original visitor did.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Protection;

use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Support\Signature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProtectedMedia {

	public const CONTEXT = 'stream';

	public const QUERY_VAR = 'imagina_media';

	public const TOKEN_VAR = 'imgpt';

	/**
	 * How long after it expires a link may still be traded for a new one.
	 *
	 * A page held in a full-page cache outlives the links inside it; a week
	 * or two covers every cache anyone keeps. Past that, the page is reloaded
	 * and the link in it is fresh anyway.
	 */
	public const REFRESH_GRACE = 14 * DAY_IN_SECONDS;

	/** What marks a link as one that carries what it was given for. */
	private const FORMAT = 2;

	/**
	 * What a renewed link keeps from the one it replaces: whose it is, the
	 * rule and the post it was given under, and when it was first given.
	 */
	private const CARRIED = array( 'u', 'r', 'i', 'p', 'o' );

	/**
	 * The players being drawn right now, the innermost last.
	 *
	 * @var array<int, array{allowed: bool, claims: array<string, scalar>}>
	 */
	private static array $drawing = array();

	/**
	 * A player begins to be drawn: until `finish()`, the address of a
	 * protected file is a link that plays, if this visitor may play it.
	 *
	 * @param bool                  $allowed Whether the visitor may play it.
	 * @param array<string, scalar> $claims  What its links say they are for.
	 */
	public static function draw( bool $allowed, array $claims = array() ): void {
		self::$drawing[] = array(
			'allowed' => $allowed,
			'claims'  => $claims,
		);
	}

	public static function finish(): void {
		array_pop( self::$drawing );
	}

	/**
	 * What a player's links should say, so that serving the file can ask the
	 * same question drawing the player did: which rule it is behind, and
	 * which post it is on.
	 *
	 * @param array<string, mixed> $atts    Sanitised attributes.
	 * @param int                  $post_id The post the player is on, or 0.
	 * @return array<string, scalar>
	 */
	public static function claims( array $atts, int $post_id ): array {
		$claims = Access::claims( $atts, $post_id );

		// Only what is true now: a post that is closed to this visitor and
		// shows a player anyway is not what decides who may play it.
		if ( $post_id > 0 && self::post_open( $post_id ) ) {
			$claims['p'] = $post_id;
		}

		return $claims;
	}

	/**
	 * A protected file's address, for whoever is asking for it.
	 *
	 * Inside a player that opens for this visitor, a link that plays. Outside
	 * one, only somebody who may edit the file gets such a link — the media
	 * library has to play it for them — and it is theirs alone. Everybody
	 * else gets the address without a token, which says which file it is and
	 * opens nothing.
	 *
	 * It used to be a working link for anybody, wherever WordPress was asked
	 * for the address; and WordPress prints it on its own, on the media
	 * endpoint and on the attachment's page. A file behind a rule could be
	 * downloaded by a stranger who never saw the player.
	 */
	public static function address( int $attachment_id ): string {
		$player = end( self::$drawing );

		if ( is_array( $player ) ) {
			return $player['allowed']
				? self::signed_url( $attachment_id, $player['claims'] )
				: self::bare_url( $attachment_id );
		}

		if ( current_user_can( 'edit_post', $attachment_id ) ) {
			return self::signed_url( $attachment_id, array( 'u' => get_current_user_id() ) );
		}

		/**
		 * Filter whether a protected file's address plays outside a player.
		 *
		 * Off, because WordPress publishes addresses in places nobody looks
		 * at. For a theme or a plugin that plays the file itself, after it
		 * has decided the visitor may have it.
		 *
		 * @param bool $sign          Whether to hand out a working link.
		 * @param int  $attachment_id The file.
		 */
		return apply_filters( 'imagina_player_sign_outside_player', false, $attachment_id )
			? self::signed_url( $attachment_id )
			: self::bare_url( $attachment_id );
	}

	/** Which file it is, and no way in. */
	public static function bare_url( int $attachment_id ): string {
		return add_query_arg( array( self::QUERY_VAR => $attachment_id ), home_url( '/' ) );
	}

	/**
	 * The file one of this site's own media addresses names, or 0.
	 *
	 * The library's "Copy URL" hands out such an address, and it runs out;
	 * pasted into a player it stands for the file rather than for the link.
	 */
	public static function id_from_address( string $url ): int {
		if ( ! str_contains( $url, self::QUERY_VAR . '=' ) ) {
			return 0;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' !== $host && strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) !== $host ) {
			return 0;
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$id = $query[ self::QUERY_VAR ] ?? '';

		return is_string( $id ) && ctype_digit( $id ) ? (int) $id : 0;
	}

	/**
	 * The subtitle file in the library that an address stands for, when that
	 * address is not where it is: one of this site's own media addresses, or
	 * the one it had before the file it goes with was protected, which is the
	 * one the post still has.
	 *
	 * @param string $src      As written in the post.
	 * @param int    $media_id The file being played.
	 * @return int 0 when the address is to be used as it is.
	 */
	public static function subtitle( string $src, int $media_id ): int {
		$id = self::id_from_address( $src );

		if ( $id > 0 ) {
			return 'text/vtt' === get_post_mime_type( $id ) ? $id : 0;
		}

		if ( ! Vault::is_protected( $media_id ) ) {
			return 0;
		}

		$path = rawurldecode( (string) wp_parse_url( $src, PHP_URL_PATH ) );

		foreach ( Vault::subtitles( $media_id ) as $subtitle ) {
			$file = (string) preg_replace( '#^imagina-protected-[a-f0-9]{12}/#', '', (string) get_post_meta( $subtitle, '_wp_attached_file', true ) );

			if ( '' !== $file && Vault::is_protected( $subtitle ) && str_ends_with( $path, '/' . $file ) ) {
				return $subtitle;
			}
		}

		return 0;
	}

	/**
	 * Build a signed streaming URL for an attachment.
	 *
	 * Tokens are issued from the start of a fixed window rather than "now", so
	 * every visitor served the same cached page gets the same URL. The window
	 * is a quarter of a link's life: it was the whole of it, so a link given
	 * out at the end of one had minutes left of the hours it was set to last.
	 *
	 * @param array<string, scalar> $claims What the link is for: see `claims()`.
	 */
	public static function signed_url( int $attachment_id, array $claims = array() ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}

		$settings = Settings::protection();
		$ttl      = (int) $settings['ttl'];

		$claims = array(
			'id' => $attachment_id,
			'v'  => self::FORMAT,
		) + $claims;

		if ( ! empty( $settings['bind_to_user'] ) ) {
			$claims['u'] = get_current_user_id();
		}

		if ( ! empty( $settings['bind_to_ip'] ) ) {
			$claims['ip'] = self::client_fingerprint();
		}

		// A user- or IP-bound token is unique per visitor anyway, so aligning it
		// to a window would only shorten its life for no benefit.
		$issued = ( isset( $claims['u'] ) || isset( $claims['ip'] ) )
			? time()
			: Signature::window_start( intdiv( $ttl, 4 ) );

		$claims += array( 'o' => $issued );

		$token = Signature::create( $claims, $ttl, self::CONTEXT, $issued );

		return add_query_arg( array( self::TOKEN_VAR => $token ), self::bare_url( $attachment_id ) );
	}

	/**
	 * Decide whether the current request may stream this attachment.
	 *
	 * @return true|string True, or a machine-readable denial reason.
	 */
	public static function authorize( int $attachment_id, string $token ) {
		$claims = Signature::verify( $token, self::CONTEXT );

		if ( null === $claims ) {
			return 'invalid_token';
		}

		if ( (int) ( $claims['id'] ?? 0 ) !== $attachment_id ) {
			return 'token_mismatch';
		}

		if ( isset( $claims['ip'] ) && ! hash_equals( (string) $claims['ip'], self::client_fingerprint() ) ) {
			return 'wrong_network';
		}

		$refusal = self::refusal( $attachment_id, $claims );

		return '' === $refusal ? true : $refusal;
	}

	/**
	 * Why this visitor may not have the file, whatever their link says, or
	 * nothing when they may.
	 *
	 * Asked every time the file is served and every time a link is renewed:
	 * the link carries the rule and the post it was given under, and both
	 * are looked at again. Somebody whose membership has ended, or who was
	 * handed another person's link, stops here.
	 *
	 * @param array<string, scalar> $claims What the link says.
	 */
	private static function refusal( int $attachment_id, array $claims ): string {
		if ( isset( $claims['u'] ) && (int) $claims['u'] !== get_current_user_id() ) {
			return 'wrong_user';
		}

		$settings = Settings::protection();

		if ( ! empty( $settings['require_login'] ) && ! is_user_logged_in() ) {
			return 'login_required';
		}

		// A link to a file of a post that has since been made private, or
		// unpublished, stops working with the post rather than with the link.
		if ( ! self::visible( $attachment_id ) ) {
			return 'not_visible';
		}

		$post_id = (int) ( $claims['p'] ?? 0 );

		if ( $post_id > 0 && ! self::post_open( $post_id ) ) {
			return 'not_visible';
		}

		if ( isset( $claims['r'] ) ) {
			$allowed = Access::allows(
				array(
					'accessRule'   => (string) $claims['r'],
					'accessIds'    => (string) ( $claims['i'] ?? '' ),
					'attachmentId' => $attachment_id,
				),
				$post_id
			);

			if ( ! $allowed ) {
				return 'not_allowed';
			}
		}

		/**
		 * Final say on whether the current visitor may stream this file.
		 *
		 * This is the hook for membership, LMS and e-commerce plugins: return
		 * false to deny regardless of the token.
		 *
		 * @param bool $allowed       Whether streaming is allowed.
		 * @param int  $attachment_id Attachment being requested.
		 * @param int  $post_id       The post the player is on, or 0 when the
		 *                            link does not say.
		 */
		if ( ! apply_filters( 'imagina_player_can_stream', true, $attachment_id, $post_id ) ) {
			return 'denied_by_filter';
		}

		return '';
	}

	/**
	 * A fresh link for one that ran out, or nothing.
	 *
	 * The old link is the proof: it can only have come from a page this site
	 * served with the player on it. Asking by attachment number alone — what
	 * the refresh used to need — handed a working link to anyone who counted
	 * upwards from one, for files attached to drafts and private posts too.
	 *
	 * The new link is for what the old one was for, and everything the file
	 * itself would be refused for is asked first. And it does not go on for
	 * ever: the first link's date travels with every one that follows it, so
	 * a link kept from before a lesson was locked stops being renewed.
	 *
	 * @param int    $attachment_id The file.
	 * @param string $old_token     The token from the link that expired.
	 */
	public static function renew( int $attachment_id, string $old_token ): string {
		$claims = Signature::verify( $old_token, self::CONTEXT, self::REFRESH_GRACE );

		if ( null === $claims || (int) ( $claims['id'] ?? 0 ) !== $attachment_id ) {
			return '';
		}

		/*
		 * A link from before links said what they were for. It may have been
		 * given by the media endpoint to somebody who never saw the player,
		 * and nothing in it tells. It plays until it runs out, and that is
		 * all.
		 */
		if ( self::FORMAT !== (int) ( $claims['v'] ?? 0 ) ) {
			return '';
		}

		if ( (int) ( $claims['o'] ?? 0 ) + self::REFRESH_GRACE < time() ) {
			return '';
		}

		if ( '' !== self::refusal( $attachment_id, $claims ) ) {
			return '';
		}

		return self::signed_url( $attachment_id, array_intersect_key( $claims, array_flip( self::CARRIED ) ) );
	}

	/** Whether an expired link may be traded for a fresh one: see `renew()`. */
	public static function can_refresh( int $attachment_id, string $old_token ): bool {
		return '' !== self::renew( $attachment_id, $old_token );
	}

	/**
	 * Whether a post is open to this visitor: published and past its
	 * password if it has one, or theirs to read anyway.
	 */
	public static function post_open( int $post_id ): bool {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return current_user_can( 'read_post', $post_id );
		}

		return ! post_password_required( $post_id );
	}

	/**
	 * Whether this visitor may see the post the file belongs to.
	 *
	 * The rule core applies to media: a file attached to a published post is
	 * public; one attached to a draft or a private post is not, unless the
	 * visitor may read that post. A file attached to nothing is the library's.
	 */
	public static function visible( int $attachment_id ): bool {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		$parent = (int) get_post_field( 'post_parent', $attachment_id );

		if ( $parent <= 0 ) {
			return true;
		}

		return 'publish' === get_post_status( $parent ) || current_user_can( 'read_post', $parent );
	}

	/**
	 * The visitor's address, as this site sees it.
	 *
	 * `REMOTE_ADDR`, unless the site says otherwise: behind a CDN or a proxy
	 * that is the proxy's address, shared by every visitor, so a site there
	 * can hand the real one over with the `imagina_player_client_ip` filter
	 * (reading whichever header its proxy is trusted to set).
	 */
	public static function client_ip(): string {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below, never output.
		$ip = (string) apply_filters( 'imagina_player_client_ip', $ip );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** Whether protection is switched on at all. */
	public static function is_enabled(): bool {
		$settings = Settings::protection();

		return ! empty( $settings['enabled'] );
	}

	/**
	 * A coarse network fingerprint. Deliberately coarse: pinning to the exact
	 * address breaks playback for anyone whose phone changes cell or whose ISP
	 * rotates addresses mid-track, so the last octet of IPv4 and the interface
	 * half of IPv6 are dropped.
	 */
	public static function client_fingerprint(): string {
		$ip = self::client_ip();

		if ( '' === $ip ) {
			return '';
		}

		if ( str_contains( $ip, ':' ) ) {
			/*
			 * A /48, the block a single subscriber is usually given. It was a
			 * /64, and one household with a /56 has 256 of those — so one
			 * person counted as hundreds of networks against every limit.
			 * Expanded first, so `2001:db8::1` and `2001:0db8:0:0::1` agree.
			 */
			$packed = inet_pton( $ip );
			$hex    = false === $packed ? '' : bin2hex( $packed );
			$ip     = implode( ':', str_split( substr( $hex, 0, 12 ), 4 ) );
		} else {
			$parts = explode( '.', $ip );
			array_pop( $parts );
			$ip = implode( '.', $parts );
		}

		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'imagina_player_stream' ) ), 0, 16 );
	}
}
